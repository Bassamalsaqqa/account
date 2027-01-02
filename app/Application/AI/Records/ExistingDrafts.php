<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Actions\Sales\UpdateQuotationAction;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Commands\SalesInvoiceCommands;
use App\Application\Platform\SupportViewContext;
use App\Application\Reporting\Security\ReportingGuard;
use App\Exceptions\NoActiveCompanyException;
use App\Models\Company;
use App\Models\Quotation;
use App\Models\SalesInvoice;
use App\Support\Mobile\Contract\CanonicalJsonSerializer as Json;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ExistingDrafts implements DocumentRecord
{
    private const ACTIONS = [
        'sale.edit' => ['draft' => 'sale.draft', 'edit' => 'sales.invoice.edit_draft'],
        'quotation.edit' => ['draft' => 'quotation.draft', 'edit' => 'sales.quote.edit'],
    ];

    private const UUID_V4 = '/\A[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/';

    private const ULID = '/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/';

    public function __construct(private readonly SalesDrafts $drafts) {}

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        $drafts = $this->drafts->available($who, $permissions, $viewOnly);
        $actions = [];
        foreach (self::ACTIONS as $action => $meta) {
            if (in_array($meta['draft'], $drafts, true)
                && ($viewOnly || in_array($meta['edit'], $permissions, true))) {
                $actions[] = $action;
            }
        }

        return $actions;
    }

    /**
     * Open an unchanged Assistant-created draft by its latest committed operation_ref.
     * Caller owns active transaction, actor locking and platform/records gates.
     *
     * @return array{
     *     action:string,
     *     source:array{id:string,number:?string,operation_ref:string},
     *     terms:array<string,mixed>
     * }
     */
    public function open(AssistantIdentity $who, string $action, string $source): array
    {
        $loaded = $this->loadSource($who, $action, $source);

        return [
            'action' => $action,
            'source' => [
                'id' => $loaded['record']['id'],
                'number' => $loaded['record']['number'],
                'operation_ref' => $loaded['operation_ref'],
            ],
            'terms' => $loaded['terms'],
        ];
    }

    /**
     * @param  array<string,mixed>  $form
     * @param  list<int>  $reselect
     * @return array<string,mixed>
     */
    public function prepare(AssistantIdentity $who, string $action, array $form, array $reselect = []): array
    {
        if (count($form) !== 2 || ! array_key_exists('source', $form) || ! array_key_exists('proposed', $form)
            || ! is_string($form['source']) || ! is_array($form['proposed'])) {
            throw new InvalidArgumentException;
        }
        $loaded = $this->loadSource($who, $action, $form['source']);
        $proposed = $this->drafts->prepare($who, self::ACTIONS[$action]['draft'], $form['proposed'], $loaded['handoff'], $reselect);
        $before = $loaded['terms'];
        $after = $proposed['terms'];
        if (Json::computeDigest($before) === Json::computeDigest($after) || $after['issue_date'] !== $before['issue_date']
            || $after['currency'] !== 'ILS'
            || $after['customer']['id'] !== $before['customer']['id']
            || ($action === 'sale.edit' && $after['form']['document_locale'] !== $before['form']['document_locale'])) {
            throw new InvalidArgumentException;
        }
        self::checkSelections($action, $before, $loaded['evidence'], $proposed);
        SalesDraftMatch::preserveConversions($before, $loaded['evidence'], $proposed);

        return [
            'action' => $action,
            'terms' => [
                'source' => [
                    'id' => $loaded['record']['id'],
                    'number' => $loaded['record']['number'],
                    'operation_ref' => $loaded['operation_ref'],
                ],
                'before' => $before,
                'after' => $after,
            ],
            'private' => [
                'target_id' => $loaded['target_id'],
                'source_operation_ref' => $loaded['operation_ref'],
                'source_revision' => $loaded['source_revision'],
                'draft_revision' => $loaded['draft_revision'],
                'source_evidence' => $loaded['evidence'],
                'source_receipt_digest' => $loaded['receipt_digest'],
                'proposed' => $proposed,
                ...($reselect ? ['reselect_lines' => $reselect] : []),
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,number:?string}
     */
    public function save(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        if (! is_string($quote['action'] ?? null)
            || ! isset(self::ACTIONS[$quote['action']])
            || ! is_string($quote['terms']['source']['operation_ref'] ?? null)
            || ! is_array($quote['terms']['after']['form'] ?? null)) {
            throw new InvalidArgumentException;
        }
        $action = $quote['action'];
        $fresh = $this->prepare($who, $action, [
            'source' => $quote['terms']['source']['operation_ref'],
            'proposed' => $quote['terms']['after']['form'],
        ], $quote['private']['reselect_lines'] ?? []);
        if ($quote !== $fresh) {
            throw new InvalidArgumentException;
        }
        $approval->consume($who, $quote, $key);
        $company = $this->lockCompany($who);
        $targetId = $fresh['private']['target_id'];
        $data = $fresh['private']['proposed']['private']['data'];
        if ($action === 'sale.edit') {
            $invoice = SalesInvoice::where('company_id', $company->id)
                ->where('created_by', $who->actor->id)
                ->whereKey($targetId)
                ->lockForUpdate()
                ->first();
            if (! $invoice || $invoice->public_id !== $fresh['terms']['source']['id']
                || $invoice->invoice_number !== null || ! $invoice->isDraft()) {
                throw new AuthorizationException;
            }
            $document = app(SalesInvoiceCommands::class)->update(
                $invoice,
                $who->actor,
                $data,
                $key,
                $fresh['private']['draft_revision'],
            );
        } else {
            $quotation = Quotation::where('company_id', $company->id)
                ->where('created_by', $who->actor->id)
                ->whereKey($targetId)
                ->lockForUpdate()
                ->first();
            if (! $quotation || $quotation->public_id !== $fresh['terms']['source']['id']
                || $quotation->quotation_number !== $fresh['terms']['source']['number']
                || ! $quotation->isDraft()) {
                throw new AuthorizationException;
            }
            $document = app(UpdateQuotationAction::class)->execute($quotation, $who->actor, $data);
        }
        $number = $document instanceof Quotation ? SaleCandidates::label($document->quotation_number, 64) : null;
        if ((int) $document->id !== $targetId
            || $document->public_id !== $fresh['terms']['source']['id']
            || $number !== $fresh['terms']['source']['number']
            || ($document instanceof SalesInvoice && $document->invoice_number !== null)) {
            throw new InvalidArgumentException;
        }

        return ['id' => $document->public_id, 'number' => $number];
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return list<array<string,mixed>>
     */
    public static function receiptEvidence(array $quote): array
    {
        return SalesDrafts::receiptEvidence($quote['private']['proposed']);
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     * @param  array<mixed>  $evidence
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, array $evidence): string
    {
        $this->authorize($who, $action, true);
        if (! is_array($terms['source'] ?? null)
            || ! is_array($terms['after'] ?? null)
            || ! is_string($record['id'] ?? null)
            || ! array_key_exists('number', $record)
            || ($terms['source']['id'] ?? null) !== $record['id']
            || ($terms['source']['number'] ?? null) !== $record['number']) {
            throw new InvalidArgumentException;
        }

        return $this->drafts->lifecycle($who, self::ACTIONS[$action]['draft'], $terms['after'], $record, $evidence);
    }

    /** @return list<string> */
    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): array
    {
        if (! isset(self::ACTIONS[$action])) {
            throw new InvalidArgumentException;
        }
        if (! DB::transactionLevel() || app(SupportViewContext::class)->active()) {
            throw new AuthorizationException;
        }
        try {
            $permissions = app(ReportingGuard::class)->readPermissions($who->company, $who->actor);
        } catch (NoActiveCompanyException) {
            throw new AuthorizationException;
        }
        if (! in_array($action, $this->available($who, $permissions, $viewOnly), true)) {
            throw new AuthorizationException;
        }

        return $permissions;
    }

    /**
     * @param  list<string>  $permissions
     * @param  array<string,mixed>  ...$forms
     */
    public static function requirePriceAccess(array $permissions, array ...$forms): void
    {
        if (! in_array('sales.invoice.change_price', $permissions, true)) {
            foreach ($forms as $form) {
                if (array_any($form['lines'], static fn (array $line): bool => $line['unit_price'] !== null)) {
                    throw new AuthorizationException;
                }
            }
        }
    }

    /** The source row is locked before looking for a committed successor. */
    public static function superseded(AssistantIdentity $who, string $source): bool
    {
        return DB::table('assistant_operations')->where($who->ids())->where('workspace', $who->workspace())
            ->where('channel', $who->channel)->where('draft_source_ref', $source)->lockForUpdate()->first(['operation_ref']) !== null;
    }

    private function lockCompany(AssistantIdentity $who): Company
    {
        $company = Company::whereKey($who->company->id)->where('status', 'active')->lockForUpdate()->first();
        if (! $company || $company->base_currency_code !== 'ILS') {
            throw new AuthorizationException;
        }

        return $company;
    }

    /**
     * @return array{
     *     operation_ref:string,
     *     receipt_digest:string,
     *     target_id:int,
     *     source_revision:string,
     *     draft_revision:?string,
     *     record:array{id:string,number:?string},
     *     terms:array<string,mixed>,
     *     handoff:array<string,array{string,string}>,
     *     evidence:list<array<string,mixed>>
     * }
     */
    private function loadSource(AssistantIdentity $who, string $action, string $source): array
    {
        $permissions = $this->authorize($who, $action);
        $company = $this->lockCompany($who);
        $receipt = $this->sourceReceipt($who, $action, $source, true);
        $draftAction = self::ACTIONS[$action]['draft'];
        $sale = $action === 'sale.edit';
        $record = $receipt['record'];
        $originalTerms = $receipt['terms'];
        $evidence = $receipt['evidence'];
        $original = $receipt['original'];
        self::requirePriceAccess($permissions, $original);
        if ($this->drafts->lifecycle($who, $draftAction, $originalTerms, $record, $evidence) !== 'draft') {
            throw new InvalidArgumentException;
        }
        $query = $sale ? SalesInvoice::query() : Quotation::query();
        $document = $query->where('company_id', $company->id)
            ->where('created_by', $who->actor->id)
            ->where('public_id', $record['id'])
            ->lockForUpdate()
            ->first();
        if (! $document || $document->public_id !== $record['id'] || ! $document->isDraft()) {
            throw new AuthorizationException;
        }
        if ($document->updated_by !== null && $document->updated_by !== $who->actor->id) {
            throw new AuthorizationException;
        }
        $today = now($company->timezone)->toDateString();
        $number = $document instanceof Quotation ? SaleCandidates::label($document->quotation_number, 64) : null;
        if ($number !== $record['number']
            || ($document instanceof SalesInvoice && $document->invoice_number !== null)
            || $document->currency_code !== 'ILS') {
            throw new InvalidArgumentException;
        }
        if ($document->getRawOriginal('issue_date') !== $today || $originalTerms['issue_date'] !== $today) {
            throw AssistantFault::stale();
        }
        $lines = $document->lines()->lockForUpdate()->get();
        $document->setRelation('lines', $lines);
        $sourceRevision = hash('sha256', json_encode([
            'document' => $document->getRawOriginal(),
            ...($document instanceof Quotation ? ['transition' => QuotationStatus::latestTransition($document)] : []),
            'lines' => $lines->map(static fn (Model $line): array => $line->getRawOriginal())->all(),
        ], JSON_THROW_ON_ERROR));
        $draftRevision = $document instanceof SalesInvoice
            ? app(SalesInvoiceCommands::class)->draftRevision($document)
            : null;

        return [
            'operation_ref' => $source,
            'receipt_digest' => $receipt['digest'],
            'target_id' => (int) $document->id,
            'source_revision' => $sourceRevision,
            'draft_revision' => $draftRevision,
            'record' => $record,
            'terms' => $originalTerms,
            'evidence' => $evidence,
            'handoff' => $receipt['handoff'],
        ];
    }

    /** @return array<string,mixed> */
    public function forPosting(AssistantIdentity $who, string $source): array
    {
        return $this->loadSource($who, 'sale.edit', $source);
    }

    /** Recovery verifies the original receipt even though its invoice is now numbered.
     *
     * @return array<string,mixed>
     */
    public function postedSource(AssistantIdentity $who, string $source): array
    {
        $this->authorize($who, 'sale.edit', true);

        return $this->sourceReceipt($who, 'sale.edit', $source, false);
    }

    /**
     * @return array{record:array{id:string,number:?string},terms:array<string,mixed>,original:array<string,mixed>,digest:string,handoff:array<string,array{string,string}>,evidence:list<array<string,mixed>>}
     */
    private function sourceReceipt(AssistantIdentity $who, string $action, string $source, bool $latest): array
    {
        if (preg_match(self::UUID_V4, $source) !== 1) {
            throw new InvalidArgumentException;
        }
        $draftAction = self::ACTIONS[$action]['draft'];
        $sale = $action === 'sale.edit';
        $row = DB::table('assistant_operations')
            ->where($who->ids())
            ->where('workspace', $who->workspace())
            ->where('channel', $who->channel)
            ->where('operation_ref', $source)
            ->where('state', 'committed')
            ->whereIn('action_family', [$draftAction, $action])
            ->lockForUpdate()
            ->first();
        if (! $row) {
            throw new AuthorizationException;
        }
        if ($latest && self::superseded($who, $source)) {
            throw AssistantFault::stale();
        }
        $saved = RecordReceipt::verified($who, $row);
        if (! isset($saved['line_evidence']) || ! array_is_list($saved['line_evidence'])
            || ! array_all($saved['line_evidence'], static fn (mixed $line): bool => is_array($line))) {
            throw new InvalidArgumentException;
        }
        $card = $saved['card'];
        $rawRecord = $card['record'] ?? null;
        if (! is_array($rawRecord)
            || ! is_string($rawRecord['id'] ?? null)
            || preg_match(self::ULID, $rawRecord['id']) !== 1
            || ! array_key_exists('number', $rawRecord)
            || ($rawRecord['number'] !== null && ! is_string($rawRecord['number']))) {
            throw new InvalidArgumentException;
        }
        $record = ['id' => $rawRecord['id'], 'number' => $rawRecord['number']];
        if ($row->action_family === $draftAction) {
            $originalTerms = $saved['terms'];
        } else {
            $priorSource = $saved['terms']['source'] ?? null;
            if (! is_array($priorSource)
                || ($priorSource['id'] ?? null) !== $record['id']
                || ($priorSource['number'] ?? null) !== $record['number']
                || ! is_string($priorSource['operation_ref'] ?? null)
                || preg_match(self::UUID_V4, $priorSource['operation_ref']) !== 1
                || $priorSource['operation_ref'] === $row->operation_ref
                || ! is_array($saved['terms']['after'] ?? null)) {
                throw new InvalidArgumentException;
            }
            $originalTerms = $saved['terms']['after'];
        }
        $evidence = $saved['line_evidence'];
        if (! is_array($originalTerms['form'] ?? null)
            || ! is_array($originalTerms['lines'] ?? null)
            || ! array_is_list($originalTerms['lines'])
            || count($originalTerms['lines']) < 1
            || count($originalTerms['lines']) > 12
            || count($evidence) !== count($originalTerms['lines'])
            || ($originalTerms['currency'] ?? null) !== 'ILS'
            || ! is_string($originalTerms['issue_date'] ?? null)
            || ! is_string($originalTerms['customer']['id'] ?? null)
            || preg_match(self::ULID, $originalTerms['customer']['id']) !== 1) {
            throw new InvalidArgumentException;
        }
        $original = SalesDraftForm::normalize($originalTerms['form'], $sale);

        return ['record' => $record, 'terms' => $originalTerms, 'original' => $original,
            'digest' => $row->review_digest, 'evidence' => $evidence, 'handoff' => $saved['handoff'] ?? []];
    }

    /**
     * Forbid silent remapping of unchanged selectors to different underlying IDs.
     *
     * @param  array<string,mixed>  $before
     * @param  list<array<string,mixed>>  $beforeEvidence
     * @param  array<string,mixed>  $proposed
     */
    private static function checkSelections(string $action, array $before, array $beforeEvidence, array $proposed): void
    {
        $after = $proposed['terms'];
        $afterData = $proposed['private']['data'];
        if ($action === 'sale.edit'
            && $before['form']['warehouse'] === $after['form']['warehouse']
            && ($before['warehouse']['id'] ?? null) !== ($after['warehouse']['id'] ?? null)) {
            throw new InvalidArgumentException;
        }
        foreach ($after['form']['lines'] as $i => $line) {
            foreach ($before['form']['lines'] as $j => $old) {
                $sameProduct = SalesDraftMatch::sameSelector($before, $proposed, $j, $i);
                $sameUnit = $old['unit_code'] === $line['unit_code'] && ($sameProduct || $line['unit_code'] !== null);
                $sameTax = $old['tax_code'] !== null && $old['tax_code'] === $line['tax_code'];
                if (($sameProduct && $before['lines'][$j]['product']['id'] !== $after['lines'][$i]['product']['id'])
                    || ($sameUnit && $before['lines'][$j]['unit']['id'] !== $after['lines'][$i]['unit']['id'])
                    || ($sameTax && $beforeEvidence[$j]['tax'] !== $afterData['lines'][$i]['tax_rate_id'])) {
                    throw new InvalidArgumentException;
                }
            }
        }
    }
}
