<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Platform\SupportViewContext;
use App\Application\Reporting\Security\ReportingGuard;
use App\Exceptions\NoActiveCompanyException;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Customer;
use App\Models\Quotation;
use App\Models\QuotationLine;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Sales\SalesDocumentRules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Records a human-reported status only. Mark sent never delivers the quotation. */
final class QuotationStatus implements DocumentRecord
{
    public const array ACTIONS = ['quotation.mark_sent', 'quotation.reopen', 'quotation.accept', 'quotation.reject'];

    public static function target(string $action): string
    {
        return match ($action) {
            'quotation.mark_sent' => Quotation::STATUS_SENT,
            'quotation.reopen' => Quotation::STATUS_DRAFT,
            'quotation.accept' => Quotation::STATUS_ACCEPTED,
            'quotation.reject' => Quotation::STATUS_REJECTED,
            default => throw new InvalidArgumentException,
        };
    }

    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (app(SupportViewContext::class)->active() || ! in_array($who->channel, ['web', 'native'], true)
            || array_diff(['customers.view', 'sales.quote.view'], $permissions)) {
            return [];
        }
        if ($viewOnly) {
            return self::ACTIONS;
        }
        if ($who->company->base_currency_code !== 'ILS' || array_diff(['ai.assistant.use', 'ai.sales.use'], $permissions)) {
            return [];
        }

        return array_values(array_filter(self::ACTIONS, static fn (string $action): bool => in_array(
            $action === 'quotation.mark_sent' ? 'sales.quote.send' : 'sales.quote.edit', $permissions, true
        )));
    }

    /** @param array<string,mixed> $form
     * @return array{quotation_number:string}
     */
    public static function normalize(array $form): array
    {
        $number = $form['quotation_number'] ?? null;
        if (count($form) !== 1 || ! is_string($number) || preg_match('/\A\s|\s\z/u', $number)) {
            throw new InvalidArgumentException;
        }

        return ['quotation_number' => SaleCandidates::label($number, 64)];
    }

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): Company
    {
        if (! DB::transactionLevel() || app(SupportViewContext::class)->active()) {
            throw new AuthorizationException;
        }
        $company = Company::whereKey($who->company->id)->where('status', 'active')->lockForUpdate()->first();
        if (! $company || (! $viewOnly && $company->base_currency_code !== 'ILS')
            || ! CompanyUser::where('company_id', $company->id)->where('user_id', $who->actor->id)
                ->where('status', 'active')->lockForUpdate()->first()
            || ! User::whereKey($who->actor->id)->lockForUpdate()->first()) {
            throw new AuthorizationException;
        }
        try {
            $permissions = app(ReportingGuard::class)->readPermissions($company, $who->actor);
        } catch (NoActiveCompanyException) {
            throw new AuthorizationException;
        }
        if (! in_array($action, $this->available($who, $permissions, $viewOnly), true)) {
            throw new AuthorizationException;
        }

        return $company;
    }

    public function prepare(AssistantIdentity $who, string $action, array $form): array
    {
        $company = $this->authorize($who, $action);
        $form = self::normalize($form);
        $matches = Quotation::where('company_id', $company->id)->where('quotation_number', $form['quotation_number'])
            ->limit(2)->lockForUpdate()->get();
        $source = $matches->first();
        $before = $action === 'quotation.mark_sent' ? Quotation::STATUS_DRAFT : Quotation::STATUS_SENT;
        if (! $source || $matches->count() !== 1 || $source->quotation_number !== $form['quotation_number']
            || ! Str::isUlid($source->public_id) || $source->status !== $before
            || $source->converted_to_invoice_id !== null || $source->converted_at !== null
            || SalesInvoice::withoutGlobalScopes()->where('quotation_id', $source->id)->lockForUpdate()->exists()
            || ! Customer::where('company_id', $company->id)->whereKey($source->customer_id)->lockForUpdate()->first()) {
            throw new InvalidArgumentException;
        }

        $issue = $source->getRawOriginal('issue_date');
        $expiry = $source->getRawOriginal('expiry_date');
        $today = today($company->timezone)->toDateString();
        $rules = app(SalesDocumentRules::class);
        $rules->date($issue);
        if ($expiry !== null) {
            $rules->date($expiry);
        }
        if ($issue > $today || ($expiry !== null && ($expiry < $issue
            || ($expiry < $today && in_array($action, ['quotation.mark_sent', 'quotation.accept'], true))))) {
            throw new InvalidArgumentException;
        }

        $locale = $source->document_locale;
        if (! in_array($locale, ['ar', 'en'], true) || ! is_array($source->company_snapshot)
            || ! is_array($source->customer_snapshot)
            || $source->currency_code !== 'ILS' || $source->currency_minor_units !== 2
            || ! QuotationConversion::isOne($source->exchange_rate, 10)
            || app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($company, 'ILS') !== 2) {
            throw new InvalidArgumentException;
        }
        $snapshot = $source->customer_snapshot;
        $label = ($snapshot['name_'.$locale] ?? null) ?: (($snapshot['name_ar'] ?? null) ?: ($snapshot['name_en'] ?? null));
        $total = QuotationConversion::exactDecimal($source->grand_total_currency, 6);
        if ($total->isNegative() || $total->strippedOfTrailingZeros()->getScale() > 2
            || ! $total->isEqualTo(QuotationConversion::exactDecimal($source->grand_total_base, 6))) {
            throw new InvalidArgumentException;
        }

        // Distinguish even a same-second reopen/resend that preserves the first sent_at.
        $transition = self::latestTransition($source);

        return [
            'action' => $action,
            'terms' => [
                'form' => $form,
                'source' => ['id' => $source->public_id, 'issue_date' => $issue, 'expiry_date' => $expiry],
                'customer' => ['label' => SaleCandidates::label(is_string($label) ? $label : null, 255)],
                'currency' => $source->currency_code,
                'total' => (string) $total->toScale(2),
                'before_status' => $before,
                'after_status' => self::target($action),
                'effect' => 'status_only_no_contact',
            ],
            'private' => [
                'quotation_id' => $source->id,
                'revision' => hash('sha256', json_encode([$source->getRawOriginal(), $transition], JSON_THROW_ON_ERROR)),
                'document' => self::document($source),
            ],
        ];
    }

    /** The quotation is already locked. A subsequent transition invalidates both edits and status decisions. */
    public static function latestTransition(Quotation $source): ?int
    {
        return AuditEvent::where('company_id', $source->company_id)->where('subject_type', Quotation::class)
            ->where('subject_id', $source->id)->where('event_key', 'sales.quote.transitioned')
            ->orderByDesc('id')->lockForUpdate()->value('id');
    }

    /** Keep all raw economics, line revisions and identities across subsequent status changes. */
    private static function document(Quotation $source): string
    {
        $header = Arr::except($source->getRawOriginal(), [
            'status', 'sent_at', 'accepted_at', 'converted_at', 'converted_to_invoice_id', 'updated_at', 'updated_by',
        ]);
        $lines = QuotationLine::withoutGlobalScopes()->where('quotation_id', $source->id)
            ->orderBy('id')->lockForUpdate()->get();
        if ($lines->isEmpty()) {
            throw new InvalidArgumentException;
        }
        $rows = [];
        foreach ($lines as $line) {
            if ((int) $line->company_id !== (int) $source->company_id) {
                throw new InvalidArgumentException;
            }
            $rows[] = $line->getRawOriginal();
        }

        return hash('sha256', json_encode([$header, $rows], JSON_THROW_ON_ERROR));
    }

    public function save(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        if (! is_string($quote['action'] ?? null) || ! is_array($quote['terms']['form'] ?? null)
            || $quote !== $this->prepare($who, $quote['action'], $quote['terms']['form'])) {
            throw new InvalidArgumentException;
        }
        $approval->consume($who, $quote, $key);
        $source = Quotation::where('company_id', $who->company->id)->whereKey($quote['private']['quotation_id'])
            ->lockForUpdate()->firstOrFail();
        $source->transition(self::target($quote['action']), $who->actor);

        return ['id' => $source->public_id, 'number' => $source->quotation_number];
    }

    public static function receiptEvidence(array $quote): array
    {
        return ['digest' => hash('sha256', json_encode([
            $quote['action'], $quote['terms'], $quote['private']['document'],
        ], JSON_THROW_ON_ERROR))];
    }

    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, array $evidence): string
    {
        $company = $this->authorize($who, $action, true);
        if (! is_string($record['id'] ?? null) || ! Str::isUlid($record['id'])) {
            throw new InvalidArgumentException;
        }
        $source = Quotation::where('company_id', $company->id)->where('public_id', $record['id'])->lockForUpdate()->first();
        if (! $source || $source->public_id !== $record['id']) {
            throw new AuthorizationException;
        }
        if (($record['number'] ?? null) !== $source->quotation_number || ($terms['source']['id'] ?? null) !== $source->public_id
            || ($terms['form']['quotation_number'] ?? null) !== $source->quotation_number
            || ! in_array($source->status, ['draft', 'sent', 'accepted', 'rejected', 'expired', 'converted'], true)) {
            return 'changed';
        }
        try {
            $current = self::receiptEvidence(['action' => $action, 'terms' => $terms, 'private' => ['document' => self::document($source)]]);
        } catch (InvalidArgumentException) {
            return 'changed';
        }

        return $current === $evidence ? $source->status : 'changed';
    }
}
