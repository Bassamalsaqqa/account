<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Platform\SupportViewContext;
use App\Application\Reporting\Security\ReportingGuard;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Domain\Money\Exceptions\InvalidMoneyException;
use App\Exceptions\NoActiveCompanyException;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyLanguage;
use App\Models\Purchase;
use App\Models\TaxRate;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Purchasing\PurchaseDraftBuilder;
use App\Services\Purchasing\PurchaseIdentitySnapshot;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class PurchaseDrafts implements DocumentRecord
{
    private const ACTION = 'purchase.draft';

    private const VIEW = ['vendors.view', 'purchasing.purchase.view', 'purchasing.cost.view'];

    private const WORK = [...self::VIEW, 'ai.assistant.use', 'ai.purchases.use', 'purchasing.purchase.create'];

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (! in_array($who->channel, ['web', 'native'], true)
            || ($who->channel === 'native' && config('mobile.merchant_api_enabled') !== true)
            || array_diff($viewOnly ? self::VIEW : self::WORK, $permissions)
            || (! $viewOnly && ($who->company->base_currency_code !== 'ILS' || ! RecordProfile::forAction(self::ACTION)->enabled()))) {
            return [];
        }

        return [self::ACTION];
    }

    public function authorizeEdit(AssistantIdentity $who): Company
    {
        return $this->authorize($who, self::ACTION, editing: true);
    }

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false, bool $editing = false): Company
    {
        if ($action !== self::ACTION) {
            throw new InvalidArgumentException;
        }
        if (! DB::transactionLevel()) {
            throw new AuthorizationException;
        }
        $company = Company::whereKey($who->company->id)->where('status', 'active')->lockForUpdate()->first();
        if (! $company || (! $viewOnly && $company->base_currency_code !== 'ILS')) {
            throw new AuthorizationException;
        }
        try {
            $permissions = app(ReportingGuard::class)->readPermissions($company, $who->actor);
        } catch (NoActiveCompanyException) {
            throw new AuthorizationException;
        }
        if (! $this->available($who, $permissions, $viewOnly)
            || ($editing && (app(SupportViewContext::class)->active() || ! PurchaseEdits::enabled($permissions)))) {
            throw new AuthorizationException;
        }
        if (! $viewOnly) {
            app(AssistantAccess::class)->requireAvailable($company, $who->actor, $who->channel, true);
        }

        return $company;
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    public function prepare(AssistantIdentity $who, string $action, array $form): array
    {
        return $this->quote($this->authorize($who, $action), $form);
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    public function prepareForEdit(AssistantIdentity $who, Purchase $existing, array $form): array
    {
        $company = $this->authorizeEdit($who);
        if ($existing->company_id !== $company->id || $existing->created_by !== $who->actor->id || ! $existing->isDraft()) {
            throw new AuthorizationException;
        }

        return $this->quote($company, $form, $existing);
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    private function quote(Company $company, array $form, ?Purchase $existing = null): array
    {
        $date = now($company->timezone)->toDateString();
        $form = PurchaseDraftForm::normalize($form, $date);
        $locale = $form['document_locale'];
        $language = CompanyLanguage::where('company_id', $company->id)->where('locale', $locale)->lockForUpdate()->first();
        if (! $language?->enabled || app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($company, 'ILS') !== 2) {
            throw new InvalidArgumentException;
        }
        $catalogue = new PurchaseDraftCatalogue($company->id);
        $taxes = new SalesDraftCatalogue($company->id);
        $vendor = $catalogue->vendor($form['vendor'], $form['vendor_invoice_number'], $existing);
        $warehouse = $catalogue->warehouse($form['warehouse']);
        $terms = ['form' => $form, 'vendor' => self::named($vendor, $locale), 'warehouse' => self::named($warehouse, $locale),
            'purchase_date' => $date, 'currency' => 'ILS', 'lines' => []];
        $data = ['vendor_id' => $vendor->id, 'vendor_invoice_number' => $form['vendor_invoice_number'],
            'warehouse_id' => $warehouse->id, 'purchase_date' => $date, 'due_date' => $form['due_date'],
            'currency_code' => 'ILS', 'exchange_rate' => '1', 'document_locale' => $locale, 'lines' => []];
        $dependencies = ['company' => self::version($company), 'language' => self::version($language),
            'vendor' => self::version($vendor), 'warehouse' => self::version($warehouse)];
        $selections = [];
        $seen = [];
        foreach ($form['lines'] as $line) {
            [$product, $mapping, $unit, $barcode, $base] = $catalogue->item($line['product'], $line['unit_code']);
            if (isset($seen[$mapping->id])) {
                throw new InvalidArgumentException;
            }
            $seen[$mapping->id] = true;
            $tax = $taxes->tax($line['tax_code']);
            $selections[] = ['barcode' => self::version($barcode), 'ratio' => $mapping->conversion_to_base,
                'product' => self::version($product), 'base' => self::version($base), 'mapping' => self::version($mapping),
                'unit' => self::version($unit), 'tax' => self::version($tax)];
            $item = self::named($product, $locale);
            $terms['lines'][] = ['product' => $item, 'unit' => self::named($unit, $locale),
                'quantity' => $line['quantity'], 'unit_cost' => $line['unit_cost'],
                'tax' => $tax ? ['code' => $tax->code, 'rate' => $tax->rate, 'calculation' => $tax->calculation] : null];
            $data['lines'][] = ['product_id' => $product->id, 'product_unit_id' => $mapping->id,
                'item_description' => $item['label'], 'quantity' => $line['quantity'],
                'unit_cost' => $line['unit_cost'], 'tax_rate_id' => $tax?->id];
        }

        try {
            $draft = app(PurchaseDraftBuilder::class)->prepare($company, $data, $existing);
            $header = $draft->header;
            if ($header['currency_minor_units'] !== 2 || $header['vendor_invoice_number'] !== $form['vendor_invoice_number']
                || $header['vendor_snapshot'] !== app(PurchaseIdentitySnapshot::class)->vendor($vendor)) {
                throw new InvalidArgumentException;
            }
            foreach ($draft->lines as $i => $prepared) {
                $attributes = $prepared['attributes'];
                $tax = $terms['lines'][$i]['tax'];
                if ($attributes['tax_rate_snapshot'] !== ($tax['rate'] ?? null)
                    || $attributes['tax_inclusive'] !== (($tax['calculation'] ?? null) === TaxRate::CALC_INCLUSIVE)
                    || $attributes['unit_conversion_ratio'] !== $selections[$i]['ratio']) {
                    throw new InvalidArgumentException;
                }
                $terms['lines'][$i] += ['tax_amount' => self::money($attributes['line_tax']), 'total' => self::money($attributes['line_total'])];
            }
            $terms += ['subtotal' => self::money($header['subtotal_currency']), 'tax_amount' => self::money($header['tax_total_currency']),
                'total' => self::money($header['grand_total_currency'])];
        } catch (InvalidQuantityException|InvalidUnitConversionException|InvalidMoneyException|MathException|ValidationException|ModelNotFoundException) {
            throw new InvalidArgumentException;
        }

        return ['action' => self::ACTION, 'terms' => $terms, 'private' => ['data' => $data, 'selections' => $selections,
            'dependencies' => $dependencies,
            'evidence' => PurchaseDraftMatch::evidence($terms, $header, array_column($draft->lines, 'attributes'))]];
    }

    private static function version(?Model $model): ?string
    {
        return $model === null ? null : hash('sha256', json_encode($model->getRawOriginal(), JSON_THROW_ON_ERROR));
    }

    /** @return array{id:string,label:string} */
    private static function named(Model $model, string $locale): array
    {
        $name = SaleCandidates::named($model, $locale);
        if (! Str::isUlid($name['id'])) {
            throw new InvalidArgumentException;
        }

        return $name;
    }

    private static function money(string $value): string
    {
        return (string) BigDecimal::of($value)->toScale(2);
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,number:null}
     */
    public function save(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        if (($quote['action'] ?? null) !== self::ACTION || ! is_array($quote['terms']['form'] ?? null)
            || $quote !== $this->prepare($who, self::ACTION, $quote['terms']['form'])) {
            throw new InvalidArgumentException;
        }
        $approval->consume($who, $quote, $key);
        $purchase = app(CreatePurchaseDraftAction::class)->execute($who->company, $who->actor, $quote['private']['data']);

        return ['id' => $purchase->public_id, 'number' => null];
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array<mixed>
     */
    public static function receiptEvidence(array $quote): array
    {
        return $quote['private']['evidence'];
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     * @param  array<mixed>  $evidence
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, array $evidence): string
    {
        $company = $this->authorize($who, $action, true);
        if (! is_string($record['id'] ?? null) || ! Str::isUlid($record['id'])
            || ! array_key_exists('number', $record) || $record['number'] !== null) {
            throw new InvalidArgumentException;
        }
        $purchase = Purchase::where('company_id', $company->id)
            ->where('public_id', $record['id'])->lockForUpdate()->first();
        if (! $purchase && self::deletedByOwner($who, $record['id'])) {
            return 'removed';
        }
        if (! $purchase || $purchase->created_by !== $who->actor->id || $purchase->public_id !== $record['id']) {
            throw new AuthorizationException;
        }

        return match ($purchase->status) {
            Purchase::STATUS_POSTED => 'posted',
            Purchase::STATUS_VOID => 'cancelled',
            Purchase::STATUS_DRAFT => PurchaseDraftMatch::status($purchase, $terms, $evidence),
            default => throw new InvalidArgumentException,
        };
    }

    private static function deletedByOwner(AssistantIdentity $who, string $publicId): bool
    {
        $companyId = $who->company->id;
        $events = AuditEvent::where('company_id', $companyId)->where('event_key', 'purchase.draft.deleted')
            ->where('before_json->public_id', $publicId)->limit(2)->lockForUpdate()->get();
        $deleted = $events->first();
        if (! $deleted || $events->count() !== 1 || $deleted->subject_type !== Purchase::class
            || ! $deleted->actor_user_id || ! $deleted->subject_id || ($deleted->before_json['public_id'] ?? null) !== $publicId
            || Purchase::where('company_id', $companyId)->whereKey($deleted->subject_id)->lockForUpdate()->first()) {
            return false;
        }

        // The owner who discarded the draft may differ from the receipt holder.
        $creations = AuditEvent::where('company_id', $companyId)->where('event_key', 'purchase.draft.created')
            ->where('subject_type', Purchase::class)->where('subject_id', $deleted->subject_id)->limit(2)->lockForUpdate()->get();
        $created = $creations->first();

        return $created && $creations->count() === 1 && $created->id < $deleted->id
            && $created->actor_user_id === $who->actor->id;
    }
}
