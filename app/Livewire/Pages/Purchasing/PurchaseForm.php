<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Purchasing;

use App\Actions\Purchasing\CreatePurchaseDraftAction;
use App\Actions\Purchasing\UpdatePurchaseDraftAction;
use App\Application\AI\AiDraftProvenance;
use App\Application\AI\PurchaseDraftCommands;
use App\Application\Commands\ImmediatePurchaseCommands;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Domain\Money\Exceptions\InvalidMoneyException;
use App\Domain\Money\ValueObjects\ExchangeRate;
use App\Domain\Money\ValueObjects\MoneyAmount;
use App\Domain\Purchasing\DocumentDiscountAllocator;
use App\Domain\Purchasing\DocumentDiscountIntent;
use App\Domain\Purchasing\DocumentDiscountLineCandidate;
use App\Domain\Purchasing\PurchaseCalculator;
use App\Domain\Purchasing\Queries\VendorProductPriceHistoryQuery;
use App\Domain\Sales\Calculators\SalesDocumentTotalsCalculator;
use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use App\Exceptions\NoActiveCompanyException;
use App\Livewire\Concerns\AdjustsDocumentQuantity;
use App\Livewire\Concerns\AiUnsavedForm;
use App\Livewire\Concerns\CameraBarcodeScan;
use App\Livewire\Concerns\FindsEmptyDocumentLine;
use App\Livewire\Concerns\HandlesDocumentLineIdentity;
use App\Livewire\Concerns\HandlesSearchableSelectors;
use App\Livewire\Concerns\QuickPartyCreate;
use App\Livewire\Concerns\QuickProductCreate;
use App\Livewire\Pages\Purchasing\Concerns\AuthorizesPurchasingPages;
use App\Models\Company;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\TaxRate;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Money\EligibleMoneyAccounts;
use App\Services\Purchasing\DuplicateVendorInvoice;
use App\Services\Purchasing\PurchaseDocumentRules;
use App\Services\Purchasing\PurchaseDraftBuilder;
use App\Services\Purchasing\PurchaseFormConfirmation;
use App\Services\Purchasing\PurchaseProductSelection;
use App\Services\Search\ProductCodeMatch;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[Layout('layouts.app')]
class PurchaseForm extends Component
{
    use AdjustsDocumentQuantity;
    use AiUnsavedForm {
        applyAiEditResult as private applyAiEditResultToForm;
    }
    use AuthorizesPurchasingPages;
    use CameraBarcodeScan;
    use FindsEmptyDocumentLine;
    use HandlesDocumentLineIdentity;
    use HandlesSearchableSelectors;
    use QuickPartyCreate;
    use QuickProductCreate;

    protected function quickProductFormPermission(): string
    {
        return $this->quickPartyFormPermission();
    }

    protected function assertQuickProductDraft(): void
    {
        $this->authorizeForm();
    }

    protected function quickPartyKind(): string
    {
        return 'vendor';
    }

    protected function quickPartyFormPermission(): string
    {
        return $this->publicId === null ? 'purchasing.purchase.create' : 'purchasing.purchase.edit_draft';
    }

    protected function authorizeQuickPartyForm(): Company
    {
        return $this->authorizeForm();
    }

    protected function selectQuickParty(int $id): void
    {
        $this->vendor_id = $id;
        $this->updatedVendorId();
    }

    #[Locked]
    public ?string $publicId = null;

    #[Locked]
    public ?string $savedDraftPublicId = null;

    #[Locked]
    public ?string $savedDraftPayloadHash = null;

    #[Locked]
    public string $draftRevision = '';

    #[Locked]
    public bool $draftSubmitted = false;

    #[Locked]
    public string $confirmationRequestIdentity = '';

    /** @var array{public_id: string, token: string, key: string, digest: string, paid: bool}|null */
    #[Locked]
    public ?array $completedConfirmation = null;

    public ?int $vendor_id = null;

    public ?int $warehouse_id = null;

    public ?string $vendor_invoice_number = null;

    public string $purchase_date = '';

    public ?string $due_date = null;

    public string $currency_code = 'ILS';

    #[Locked]
    public bool $currencyManuallySelected = false;

    #[Locked]
    public string $previousCurrencyCode = 'ILS';

    public string $exchange_rate = '1.0000000000';

    public string $document_locale = 'ar';

    public ?string $notes = null;

    #[Locked]
    public bool $receivingStock = false;

    public string $barcodeSearch = '';

    /** @var list<array<string, mixed>> */
    public array $lines = [];

    /** @var array<string, string> */
    public array $totals = [];

    /** @var array<string, mixed> */
    public array $settlement = [
        'mode' => 'unpaid',
        'payment_method' => 'cash',
        'money_account_id' => '',
        'payment_date' => '',
        'amount' => '',
        'exchange_rate' => '1.0000000000',
        'purchase_amount' => '',
        'payment_currency_amount' => '',
        'reference_number' => '',
        'notes' => '',
        'currency_code' => '',
        'check_number' => '',
        'bank_name' => '',
        'drawer' => '',
        'due_date' => '',
    ];

    #[Locked]
    public ?int $defaultSettlementAccountId = null;

    #[Locked]
    public string $previousSettlementCurrency = '';

    #[Locked]
    public bool $settlementPreview = false;

    #[Locked]
    public bool $showPreview = false;

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $previewData = null;

    #[Locked]
    public ?string $confirmationToken = null;

    #[Locked]
    public ?string $executeKey = null;

    #[Locked]
    public ?string $previewDigest = null;

    #[Locked]
    public ?string $previewError = null;

    /** @var array<int, bool> */
    public array $expandedLotCustomization = [];

    /** @var array<int, bool> */
    public array $expandedRowOptions = [];

    #[Locked]
    public string $discount_scope = 'document';

    #[Locked]
    public int $discount_calculation_version = 1;

    #[Locked]
    public ?int $currency_minor_units = null;

    /** @var array<string, array{discount_type: string, discount_value: string}> */
    #[Locked]
    public array $persistedLineDiscounts = [];

    public string $discount_type = 'none';

    public mixed $discount_value = '0';

    private bool $currencyUpdatePending = false;

    #[Locked]
    public bool $focusFormErrors = false;

    public bool $showDiscountControl = false;

    public bool $showMoreDetails = false;

    public ?string $previewGrandTotal = null;

    protected function authorizeFormReadOnly(): Company
    {
        $company = $this->authorizePurchasingReadOnly([
            $this->publicId === null ? 'purchasing.purchase.create' : 'purchasing.purchase.edit_draft',
            'purchasing.cost.view',
        ]);
        if ($this->publicId !== null && ($this->completedConfirmation['public_id'] ?? null) !== $this->publicId
            && ($this->confirmationRequestIdentity === '' || ! app(PurchaseFormConfirmation::class)->completed(
                (int) $company->id, auth()->user(), $this->publicId, $this->confirmationRequestIdentity
            ))) {
            Purchase::where('company_id', $company->id)->where('public_id', $this->publicId)->firstOrFail()->assertMutableDraft();
        }

        return $company;
    }

    protected function authorizeForm(): Company
    {
        $company = $this->authorizePurchasing($this->publicId === null ? 'purchasing.purchase.create' : 'purchasing.purchase.edit_draft');
        $this->authorizePurchasing('purchasing.cost.view');
        if ($this->publicId !== null && ($this->completedConfirmation['public_id'] ?? null) !== $this->publicId
            && ($this->confirmationRequestIdentity === '' || ! app(PurchaseFormConfirmation::class)->completed(
                (int) $company->id, auth()->user(), $this->publicId, $this->confirmationRequestIdentity
            ))) {
            Purchase::where('company_id', $company->id)->where('public_id', $this->publicId)->firstOrFail()->assertMutableDraft();
        }

        return $company;
    }

    public function mount(CompanyContext $context, ?string $publicId = null, ?string $receiveProduct = null, ?int $vendor_id = null): void
    {
        $this->pageCompanyId = $context->companyId();
        $this->publicId = $publicId;
        $this->confirmationRequestIdentity = app(PurchaseFormConfirmation::class)->identity($this->pageCompanyId, auth()->user(), $publicId);
        $receiveProduct ??= request()->query('receiveProduct');
        abort_unless($receiveProduct === null || is_string($receiveProduct), 422);
        $vendor_id ??= request()->integer('vendor_id') ?: null;
        $company = $this->authorizeFormReadOnly();
        // These are separate explicit entry intents; neither may silently replace the other's lines.
        abort_if($publicId === null && $receiveProduct !== null && request()->query('assistant') !== null, 422);
        if ($publicId !== null) {
            $purchase = Purchase::with(['lines.lots', 'landedCostAllocations'])->where('company_id', $company->id)->where('public_id', $publicId)->firstOrFail();
            $builder = app(PurchaseDraftBuilder::class);
            $this->draftRevision = $builder->revision($purchase);
            $editableData = $builder->editableData($purchase);
            foreach ($editableData as $key => $value) {
                $this->{$key} = $value;
            }
            $this->currencyManuallySelected = true;
            $this->discount_type = $editableData['discount_type'] ?? ($purchase->discount_type ?? 'none');
            $this->discount_value = isset($editableData['discount_value'])
                ? (string) $editableData['discount_value']
                : (isset($purchase->discount_value) ? (string) $purchase->discount_value : '0');
            $this->discount_scope = $editableData['discount_scope'] ?? ($purchase->discount_scope ?? 'document');
            $this->discount_calculation_version = (int) ($editableData['discount_calculation_version'] ?? ($purchase->discount_calculation_version ?? 1));
            $this->currency_minor_units = isset($editableData['currency_minor_units'])
                ? (int) $editableData['currency_minor_units']
                : ($purchase->currency_minor_units ?? $purchase->resolvedCurrencyMinorUnits());
            $this->persistedLineDiscounts = [];
            foreach ($editableData['lines'] as $l) {
                if (! empty($l['public_id'])) {
                    $this->persistedLineDiscounts[$l['public_id']] = [
                        'discount_type' => $l['discount_type'] ?? 'none',
                        'discount_value' => (string) ($l['discount_value'] ?? '0'),
                    ];
                }
            }
            if ($this->discount_type !== 'none' || ($this->discount_scope === 'document' && ! BigDecimal::of((string) ($this->discount_value ?: '0'))->isZero())) {
                $this->showDiscountControl = true;
            }
            // A saved empty split is still unassigned. Only a full, unlabelled
            // lot can safely resume following the line quantity automatically.
            $unallocatedProducts = collect($this->lines)->where('lots', [])->pluck('product_id')->unique();
            $unallocatedExpiry = $unallocatedProducts->isEmpty() ? [] : Product::where('company_id', $company->id)
                ->whereIn('id', $unallocatedProducts)->where('track_expiry', true)->pluck('id')->all();
            foreach ($this->lines as $index => $line) {
                $lots = $line['lots'] ?? [];
                if (($lots === [] && in_array($line['product_id'], $unallocatedExpiry, true)) || count($lots) > 1
                    || filled($lots[0]['lot_number'] ?? null) || filled($lots[0]['expiry_date'] ?? null)
                    || (isset($lots[0]['quantity']) && (string) $lots[0]['quantity'] !== (string) $line['quantity'])) {
                    $this->expandedLotCustomization[$index] = true;
                }
            }
        } else {
            $this->discount_scope = 'document';
            $this->discount_calculation_version = 1;
            $this->currency_minor_units = app(CurrencyMinorUnitsResolver::class)->resolve($company->base_currency_code);
            $this->discount_type = 'none';
            $this->discount_value = '0';
            $this->showDiscountControl = false;
            $this->purchase_date = now($company->timezone)->format('Y-m-d');
            $this->due_date = app(PurchaseDocumentRules::class)->defaultDueDate($company, $this->purchase_date);
            $this->currency_code = $company->base_currency_code;
            $currentLocale = app()->getLocale();
            $this->document_locale = $company->isLanguageEnabled($currentLocale) ? $currentLocale : $company->default_locale;
            try {
                $this->warehouse_id = app(PurchaseDocumentRules::class)->warehouse($company, null)->id;
            } catch (\InvalidArgumentException) {
                $this->warehouse_id = null;
            }
            $this->appendBlankLine();
            if ($receiveProduct !== null) {
                $product = Product::where('company_id', $company->id)->where('public_id', $receiveProduct)
                    ->where('active', true)->where('track_stock', true)->firstOrFail();
                $this->selectProduct(0, $product->id);
                $this->receivingStock = true;
            }
        }
        $this->previousCurrencyCode = $this->currency_code;
        if ($publicId === null) {
            $this->mountAiInput('purchase');
            if ($this->aiFormToken === null && $vendor_id !== null && $vendor_id > 0) {
                $vendor = Vendor::where('company_id', $company->id)
                    ->where('status', 'active')
                    ->find($vendor_id);
                if ($vendor !== null) {
                    $this->vendor_id = (int) $vendor->id;
                    $this->updatedVendorId();
                    $this->previousCurrencyCode = $this->currency_code;
                }
            }
        }
        if (trim((string) ($this->vendor_invoice_number ?? '')) !== '' || trim((string) ($this->notes ?? '')) !== '') {
            $this->showMoreDetails = true;
        }
        $this->settlement['payment_date'] = now($company->timezone)->format('Y-m-d');
        $this->settlement['due_date'] = now($company->timezone)->format('Y-m-d');
        $this->settlement['currency_code'] = $this->currency_code ?: $company->base_currency_code;
        $this->syncSettlementDefaults('settlement.mode');
        $this->ensureLineIdentities();
        $this->recalculate();
    }

    public function hydrate(): void
    {
        $this->authorizeFormReadOnly();
        $this->ensureLineIdentities();
    }

    public function updatedVendorId(): void
    {
        $company = $this->authorizeForm();
        if ($this->vendor_id !== null) {
            $vendor = app(PurchaseDocumentRules::class)->vendor($company, $this->vendor_id);
            $this->resetErrorBag('vendor_id');
            if (! $this->currencyManuallySelected && ! $this->currencyUpdatePending) {
                $this->initializeCurrency($company, app(PurchaseDocumentRules::class)->defaultCurrency($company, $vendor));
            }
        }
    }

    public function updatingCurrencyCode(): void
    {
        $this->currencyUpdatePending = true;
    }

    public function updatedCurrencyCode(): void
    {
        $this->currencyUpdatePending = false;
        $company = $this->authorizeForm();
        $this->currencyManuallySelected = true;
        $this->initializeCurrency($company, $this->currency_code);
    }

    private function initializeCurrency(Company $company, string $currency): void
    {
        $changed = $currency !== $this->previousCurrencyCode;
        $this->resetErrorBag('currency_code');
        if ($changed && $this->discount_scope === 'line'
            && collect($this->persistedLineDiscounts)->contains(fn ($discount) => ! BigDecimal::of($discount['discount_value'])->isZero())) {
            $this->currency_code = $this->previousCurrencyCode;
            $this->recalculate();
            $this->addError('currency_code', __('purchasing.currency_change_legacy_discount'));

            return;
        }
        $this->currency_code = $currency;
        if ($currency === $company->base_currency_code) {
            $this->exchange_rate = '1.0000000000';
        } elseif ($changed) {
            // No authoritative quote exists; require a rate for the new currency.
            $this->exchange_rate = '';
        }
        if ($changed) {
            if ($this->discount_type === 'fixed') {
                $this->discount_value = '';
                $this->showDiscountControl = true;
            }
            $this->syncSettlementDefaults('currency_code');
            foreach ($this->lines as &$line) {
                if (! empty($line['product_id'])) {
                    // Supplier costs and discounts cannot be reinterpreted in another currency.
                    $line['unit_cost'] = '';
                    $line['discount_type'] = 'none';
                    $line['discount_value'] = '0';
                    $this->addError('currency', __('purchasing.currency_changed_reenter_costs'));
                }
            }
        }
        $this->recalculate();
        if ($changed && $this->discount_type === 'fixed') {
            $this->resetErrorBag('discount_value');
            $this->addError('discount_value', __('purchasing.currency_change_discount'));
        }
    }

    public function updated(?string $property = null): void
    {
        $this->focusFormErrors = false;
        if ($property !== null && preg_match('/^lines\.(\d+)\.(quantity|lots\.)/', $property, $matches)) {
            $this->resetErrorBag(["lines.{$matches[1]}.lots", $property]);
        }
        if ($this->showPreview && ! in_array($property, ['showPreview', 'confirmationToken', 'executeKey', 'previewDigest', 'previewData', 'previewError'], true)) {
            $this->cancelPreview();
        }

        if (in_array($property, ['settlement.mode', 'settlement.money_account_id', 'settlement.payment_method'], true)) {
            $this->resetErrorBag(array_map(fn ($field) => 'settlement.'.$field, array_keys($this->settlement)));
            $this->syncSettlementDefaults($property);
        } elseif ($property !== null && str_starts_with($property, 'settlement.')) {
            $this->resetErrorBag($property);
        }
    }

    public function updatedExchangeRate(): void
    {
        $this->recalculate();
    }

    public function toggleDiscountControl(): void
    {
        $this->showDiscountControl = ! $this->showDiscountControl;
        if (! $this->showDiscountControl) {
            $this->discount_type = 'none';
            $this->discount_value = '0';
            $this->resetErrorBag('discount_value');
            $this->recalculate();
        } elseif ($this->discount_type === 'none') {
            $this->discount_type = 'percent';
            try {
                if (trim((string) $this->discount_value) === '' || BigDecimal::of(trim((string) $this->discount_value))->isZero()) {
                    $this->discount_value = '0';
                }
            } catch (MathException) {
                $this->discount_value = '0';
            }
            $this->resetErrorBag('discount_value');
        }
    }

    public function updatedDiscountType(): void
    {
        if ($this->discount_type === 'none') {
            $this->discount_value = '0';
        }
        $this->recalculate();
    }

    public function updatedDiscountValue(): void
    {
        $this->resetErrorBag('discount_value');
        $this->recalculate();
    }

    /** @param array<string, mixed> $result */
    protected function applyAiEditResult(array $result): void
    {
        $this->applyAiEditResultToForm($result);
        if (array_intersect(['vendor_invoice_number', 'due_date', 'document_locale', 'notes'], $result['changed_fields']) !== []) {
            $this->showMoreDetails = true;
        }
    }

    public function toggleMoreDetails(): void
    {
        $this->showMoreDetails = ! $this->showMoreDetails;
    }

    public function toggleRowOptions(int|string $lineRef): void
    {
        $index = $this->resolveLineIndex($lineRef);
        if ($index === null) {
            return;
        }
        $this->expandedRowOptions[$index] = ! ($this->expandedRowOptions[$index] ?? false);
    }

    public function updatedLines(): void
    {
        foreach ($this->lines as &$line) {
            if (! empty($line['public_id']) && isset($this->persistedLineDiscounts[$line['public_id']])) {
                $line['discount_type'] = $this->persistedLineDiscounts[$line['public_id']]['discount_type'];
                $line['discount_value'] = $this->persistedLineDiscounts[$line['public_id']]['discount_value'];
            } else {
                $line['discount_type'] = 'none';
                $line['discount_value'] = '0';
            }
        }
        unset($line);

        $this->syncAutomaticLots();
        $this->recalculate();
    }

    // Lots are part of the queued quantity buttons' row identity. Keep that
    // identity stable between batches, then sync before editing lots or saving.
    private function syncAutomaticLots(): void
    {
        foreach ($this->lines as $index => $line) {
            if (isset($line['lots'][0]['public_id']) && ! ($this->expandedLotCustomization[$index] ?? false)
                && count($line['lots']) === 1 && blank($line['lots'][0]['lot_number'] ?? null)
                && blank($line['lots'][0]['expiry_date'] ?? null) && is_string($line['quantity'] ?? null)) {
                $this->lines[$index]['lots'][0]['quantity'] = $line['quantity'];
            }
        }
    }

    public function saveAndConfirm(): mixed
    {
        $this->focusFormErrors = true;
        $company = $this->authorizeForm();
        if ($this->showQuickVendorModal || $this->showQuickProductModal) {
            return null;
        }
        $this->syncAutomaticLots();
        try {
            $confirmation = app(PurchaseFormConfirmation::class)->execute(
                (int) $company->id, auth()->user(), $this->publicId, $this->confirmationRequestIdentity,
                $this->settlementDigest(), function (): ?array {
                    $this->saveAndConfirmOnce();

                    return $this->completedConfirmation;
                },
                legacyDigest: $this->legacySettlementDigest()
            );
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() !== 409) {
                throw $exception;
            }
            $this->previewError = __('commands.form_changed_repreview_required');

            return null;
        }
        if ($confirmation === null) {
            return null;
        }
        $this->completedConfirmation = $confirmation;

        return redirect()->route('purchases.show', $confirmation['public_id']);
    }

    private function saveAndConfirmOnce(): mixed
    {
        $company = $this->authorizeForm();
        $this->authorizePurchasing('purchasing.purchase.post');
        if ($this->showQuickVendorModal || $this->showQuickProductModal) {
            return null;
        }
        if ($this->completedConfirmation !== null) {
            return $this->confirmPost();
        }
        $this->resetErrorBag('draft');
        $this->cancelPreview();
        $this->resetValidation();
        $response = $this->save(true);
        if ($this->getErrorBag()->isNotEmpty() || $this->previewError !== null) {
            return null;
        }
        if ($this->showPreview && ($this->previewData['can_execute'] ?? false) === true) {
            return $this->confirmPost();
        }

        return $response;
    }

    public function saveDraft(): mixed
    {
        $this->focusFormErrors = true;
        if ($this->showQuickVendorModal || $this->showQuickProductModal) {
            return null;
        }

        if ($this->savedDraftPublicId !== null) {
            $this->authorizeForm();
            if (! hash_equals((string) $this->savedDraftPayloadHash, hash('sha256', json_encode($this->draftData(), JSON_THROW_ON_ERROR)))) {
                $this->addError('draft', __('workflow.saved_draft_changed'));

                return null;
            }

            return redirect()->route('purchases.show', $this->savedDraftPublicId);
        }

        return $this->save(false);
    }

    public function scanBarcode(): void
    {
        $this->authorizeForm();
        $raw = trim((string) $this->barcodeSearch);
        if ($raw === '') {
            return;
        }

        // Reject oversized barcode instead of truncating to a different valid barcode
        if (mb_strlen($raw) > 128) {
            $this->addError('barcodeSearch', __('workflow.barcode_too_long'));

            return;
        }

        if ($this->showPreview) {
            $this->cancelPreview();
        }

        $term = $raw;
        $match = ProductCodeMatch::scan($this->pageCompanyId, $term, stockOnly: true);
        $product = $match->product;
        $productUnit = $match->unit;
        if ($product === null) {
            $this->addError('barcodeSearch', __($match->invalidUnit ? 'workflow.barcode_unit_mismatch' : 'workflow.product_not_found'));

            return;
        }

        // Canonical product selection BEFORE matching existing row to resolve concrete effective product_unit_id
        try {
            $selected = app(PurchaseProductSelection::class)->select(
                (int) $product->id,
                $productUnit?->id,
                $this->currency_code,
                $this->exchange_rate
            );
        } catch (\InvalidArgumentException|ModelNotFoundException|InvalidMoneyException|InvalidQuantityException|InvalidUnitConversionException $e) {
            $this->addError('barcodeSearch', __('purchasing.invalid_draft'));

            return;
        }

        $selectedUnitId = (int) $selected['product_unit_id'];
        $selectedCost = (string) $selected['unit_cost'];
        $selectedDescription = (string) $selected['item_description'];

        // Preserve lot/line data; safest append or fill truly empty row, do not silently merge differing unit/lot/cost/tax/discount/description lines.
        $existingIndex = null;
        foreach ($this->lines as $idx => $line) {
            $linePid = ! empty($line['product_id']) ? (int) $line['product_id'] : null;
            $lineUnitId = ! empty($line['product_unit_id']) ? (int) $line['product_unit_id'] : null;
            $lineCost = (string) ($line['unit_cost'] ?? '');
            $lineDesc = (string) ($line['item_description'] ?? '');
            $hasLots = ! empty($line['lots']);
            $discountType = $line['discount_type'] ?? 'none';
            $taxRateId = $line['tax_rate_id'] ?? null;

            if ($linePid === (int) $product->id
                && $lineUnitId === $selectedUnitId
                && ! $hasLots
                && $lineCost === $selectedCost
                && $lineDesc === $selectedDescription
                && $discountType === 'none'
                && empty($taxRateId)
            ) {
                $existingIndex = $idx;
                break;
            }
        }

        if ($existingIndex !== null) {
            if (! is_string($this->lines[$existingIndex]['quantity']) || preg_match('/^\d+(?:\.\d{1,6})?$/D', $this->lines[$existingIndex]['quantity']) !== 1) {
                $this->addError("lines.{$existingIndex}.quantity", __('commands.exact_string_required'));

                return;
            }
            $curQty = BigDecimal::of((string) ($this->lines[$existingIndex]['quantity'] ?: '0'));
            $this->lines[$existingIndex]['quantity'] = (string) $curQty->plus(1);
        } else {
            $isTrulyEmptyFirstRow = count($this->lines) === 1
                && $this->firstTrulyEmptyLineIndex($this->lines, 'unit_cost') === 0;

            $newLine = array_replace([
                'row_key' => $isTrulyEmptyFirstRow ? $this->lineRowKey(0) : $this->newUiIdentityKey(),
                'product_id' => $product->id,
                'product_unit_id' => $selectedUnitId,
                'item_description' => $selectedDescription,
                'quantity' => '1',
                'unit_cost' => $selectedCost,
                'discount_type' => 'none',
                'discount_value' => '0',
                'tax_rate_id' => null,
                'lots' => [],
            ], $selected);

            if ($isTrulyEmptyFirstRow) {
                $this->lines[0] = $newLine;
            } else {
                $this->lines[] = $newLine;
            }
        }

        $this->barcodeSearch = '';
        $this->resetErrorBag('barcodeSearch');
        $this->recalculate();
        $this->dispatch('barcode-scanned');
    }

    public function quickAddProduct(?int $productId = null, ?int $productUnitId = null): bool
    {
        $company = $this->authorizeForm();
        if ($productId === null || $productId <= 0) {
            return false;
        }

        if ($this->showPreview) {
            $this->cancelPreview();
        }

        $product = Product::where('company_id', $company->id)
            ->where('active', true)
            ->where('product_type', Product::TYPE_STOCK)
            ->where('track_stock', true)
            ->find($productId);

        if ($product === null) {
            $this->addError('quickProduct', __('workflow.product_not_found'));

            return false;
        }

        if ($this->currency_code !== $company->base_currency_code && trim((string) $this->exchange_rate) === '') {
            $this->addError('exchange_rate', __('purchasing.exchange_rate_required'));
            $this->addError('quickProduct', __('purchasing.exchange_rate_required'));

            return false;
        }

        try {
            $selected = app(PurchaseProductSelection::class)->select(
                (int) $product->id,
                $productUnitId,
                $this->currency_code,
                $this->exchange_rate
            );
        } catch (\InvalidArgumentException|ModelNotFoundException|InvalidMoneyException|InvalidQuantityException|InvalidUnitConversionException) {
            $this->addError('quickProduct', __('purchasing.invalid_draft'));

            return false;
        }

        $emptyIndex = $this->firstTrulyEmptyLineIndex($this->lines, 'unit_cost');
        $rowKey = $emptyIndex !== null
            ? $this->lineRowKey($emptyIndex)
            : $this->newUiIdentityKey();

        $newLine = array_replace([
            'row_key' => $rowKey,
            'product_id' => $product->id,
            'product_unit_id' => (int) $selected['product_unit_id'],
            'item_description' => (string) $selected['item_description'],
            'quantity' => '1',
            'unit_cost' => (string) $selected['unit_cost'],
            'discount_type' => 'none',
            'discount_value' => '0',
            'tax_rate_id' => null,
            'lots' => [],
        ], $selected);

        if ($this->lines === []) {
            $this->resetErrorBag('lines');
        }
        if ($emptyIndex !== null) {
            unset($this->expandedLotCustomization[$emptyIndex]);
            $this->resetErrorBag("lines.{$emptyIndex}.*");
            $this->lines[$emptyIndex] = $newLine;
        } else {
            $this->lines[] = $newLine;
        }

        $this->resetErrorBag(['quickProduct', 'exchange_rate']);
        $this->recalculate();

        return true;
    }

    public function addLine(): void
    {
        if ($this->showPreview) {
            $this->cancelPreview();
        }
        $this->authorizeForm();
        $this->appendBlankLine();
    }

    private function appendBlankLine(): void
    {
        $this->lines[] = ['row_key' => $this->newUiIdentityKey(), 'product_id' => null, 'product_unit_id' => null, 'item_description' => '',
            'quantity' => '1', 'unit_cost' => '0', 'discount_type' => 'none', 'discount_value' => '0', 'tax_rate_id' => null, 'lots' => []];
        $this->clearPurchaseTotals();
    }

    public function removeLine(int|string $lineRef): void
    {
        if ($this->showPreview) {
            $this->cancelPreview();
        }
        $this->authorizeForm();
        $index = $this->resolveLineIndex($lineRef);
        if ($index === null) {
            return;
        }
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
        $this->resetErrorBag(['lines', 'lines.*']);

        $this->expandedLotCustomization = $this->reindexRemovedLineMap($this->expandedLotCustomization, $index);
        $this->expandedRowOptions = $this->reindexRemovedLineMap($this->expandedRowOptions, $index);

        $this->recalculate();
    }

    public function selectProduct(int|string $lineRef, mixed $productId, mixed $productUnitId = null): bool
    {
        if ($this->showPreview) {
            $this->cancelPreview();
        }
        $company = $this->authorizeForm();
        $index = $this->resolveLineIndex($lineRef);
        if ($index === null) {
            if (is_int($lineRef)) {
                abort(422);
            }

            return false;
        }
        $currentPublicId = $this->lines[$index]['public_id'] ?? null;
        $persisted = $currentPublicId !== null ? ($this->persistedLineDiscounts[$currentPublicId] ?? null) : null;
        $hasPersistedDiscount = $persisted !== null && $persisted['discount_type'] !== 'none' && ! BigDecimal::of((string) ($persisted['discount_value'] ?: '0'))->isZero();

        if ($productId === '' || $productId === null) {
            if ($hasPersistedDiscount) {
                $this->addError("lines.{$index}.product_id", __('purchasing.legacy_discounted_line_immutable_product'));

                return false;
            }
            unset($this->expandedLotCustomization[$index]);
            $this->resetErrorBag("lines.{$index}.*");
            $this->lines[$index] = $this->preserveLineRowKey($index, ['product_id' => null, 'product_unit_id' => null, 'item_description' => '',
                'quantity' => '1', 'unit_cost' => '0', 'discount_type' => 'none', 'discount_value' => '0', 'tax_rate_id' => null, 'lots' => []]);
            $this->recalculate();

            return true;
        }

        try {
            if ($this->currency_code !== $company->base_currency_code && trim((string) $this->exchange_rate) === '') {
                $this->addError('exchange_rate', __('purchasing.exchange_rate_required'));

                return false;
            }
            $unitId = ($productUnitId !== null && $productUnitId !== '') ? (int) $productUnitId : null;
            $selected = app(PurchaseProductSelection::class)->select((int) $productId, $unitId, $this->currency_code, $this->exchange_rate);
        } catch (\InvalidArgumentException|InvalidMoneyException|InvalidUnitConversionException $exception) {
            $this->addError('draft', __('purchasing.invalid_draft'));

            return false;
        }

        $isSameProduct = (int) ($this->lines[$index]['product_id'] ?? 0) === (int) $productId;
        $isSameUnit = (int) ($this->lines[$index]['product_unit_id'] ?? 0) === (int) $selected['product_unit_id'];

        if ($hasPersistedDiscount) {
            if (! $isSameProduct) {
                $this->addError("lines.{$index}.product_id", __('purchasing.legacy_discounted_line_immutable_product'));

                return false;
            }
            if (! $isSameUnit) {
                $this->addError("lines.{$index}.product_unit_id", __('purchasing.legacy_discounted_line_immutable_unit'));

                return false;
            }
        }

        if ($isSameProduct && $isSameUnit && ($this->expandedLotCustomization[$index] ?? false)) {
            $this->retainLotSelection($index, $selected['unit_cost']);

            return true;
        }
        if ($isSameProduct && $isSameUnit && $currentPublicId !== null) {
            $selected['public_id'] = $currentPublicId;
            if ($hasPersistedDiscount) {
                $selected['discount_type'] = $persisted['discount_type'];
                $selected['discount_value'] = $persisted['discount_value'];
            }
        } else {
            unset($this->lines[$index]['public_id']);
        }

        unset($this->expandedLotCustomization[$index]);
        $this->resetErrorBag(["lines.{$index}.*", 'quickProduct']);
        $this->lines[$index] = array_replace($this->lines[$index], $selected, ['lots' => []]);
        $this->recalculate();

        return true;
    }

    public function changeUnit(int|string $lineRef, mixed $unitId): void
    {
        if ($this->showPreview) {
            $this->cancelPreview();
        }
        $company = $this->authorizeForm();
        $index = $this->resolveLineIndex($lineRef);
        if ($index === null) {
            if (is_int($lineRef)) {
                abort(422);
            }

            return;
        }
        abort_unless(isset($this->lines[$index]['product_id']), 422);

        $currentPublicId = $this->lines[$index]['public_id'] ?? null;
        $persisted = $currentPublicId !== null ? ($this->persistedLineDiscounts[$currentPublicId] ?? null) : null;
        $hasPersistedDiscount = $persisted !== null && $persisted['discount_type'] !== 'none' && ! BigDecimal::of((string) ($persisted['discount_value'] ?: '0'))->isZero();

        if ($unitId === '') {
            if ($hasPersistedDiscount) {
                $this->addError("lines.{$index}.product_unit_id", __('purchasing.legacy_discounted_line_immutable_unit'));

                return;
            }
            unset($this->expandedLotCustomization[$index]);
            $this->resetErrorBag("lines.{$index}.lots*");
            $this->lines[$index]['product_unit_id'] = null;
            $this->lines[$index]['lots'] = [];
            unset($this->lines[$index]['public_id']);

            return;
        }

        $isSameUnit = (int) ($this->lines[$index]['product_unit_id'] ?? 0) === (int) $unitId;
        if ($hasPersistedDiscount && ! $isSameUnit) {
            $this->addError("lines.{$index}.product_unit_id", __('purchasing.legacy_discounted_line_immutable_unit'));

            return;
        }

        try {
            if ($this->currency_code !== $company->base_currency_code && trim((string) $this->exchange_rate) === '') {
                $this->addError('exchange_rate', __('purchasing.exchange_rate_required'));

                return;
            }
            $selected = app(PurchaseProductSelection::class)->select($this->lines[$index]['product_id'], (int) $unitId, $this->currency_code, $this->exchange_rate);
        } catch (\InvalidArgumentException|InvalidMoneyException|InvalidUnitConversionException $exception) {
            $this->addError('draft', __('purchasing.invalid_draft'));

            return;
        }

        if ($isSameUnit && ($this->expandedLotCustomization[$index] ?? false)) {
            $this->retainLotSelection($index, $selected['unit_cost']);

            return;
        }
        if ($isSameUnit && $currentPublicId !== null) {
            $selected['public_id'] = $currentPublicId;
            if ($hasPersistedDiscount) {
                $selected['discount_type'] = $persisted['discount_type'];
                $selected['discount_value'] = $persisted['discount_value'];
            }
        } else {
            unset($this->lines[$index]['public_id']);
        }

        unset($this->expandedLotCustomization[$index]);
        $this->resetErrorBag(["lines.{$index}.lots*", "lines.{$index}.product_unit_id"]);
        $this->lines[$index] = array_replace($this->lines[$index], $selected, ['lots' => []]);
        $this->recalculate();
    }

    private function retainLotSelection(int $index, string $suggestedCost): void
    {
        $this->resetErrorBag(["lines.{$index}.product_id", "lines.{$index}.product_unit_id"]);
        // A currency change clears the previous cost. Explicit reselection
        // can then supply a fresh suggestion without resetting the split.
        if (blank($this->lines[$index]['unit_cost'] ?? null)) {
            $this->lines[$index]['unit_cost'] = $suggestedCost;
            $this->resetErrorBag("lines.{$index}.unit_cost");
            $this->recalculate();
        }
    }

    public function customizeLots(int|string $lineRef): void
    {
        $this->editLots($lineRef, append: false);
    }

    public function resetToAutoLot(int|string $lineRef): void
    {
        $this->authorizeForm();
        $index = $this->resolveLineIndex($lineRef);
        if ($index === null) {
            return;
        }
        $this->expandedLotCustomization[$index] = false;
        $this->lines[$index]['lots'] = [];
        $this->resetErrorBag("lines.{$index}.lots*");
    }

    public function addLot(int|string $lineRef): void
    {
        $this->editLots($lineRef, append: true);
    }

    private function editLots(int|string $lineRef, bool $append): void
    {
        $company = $this->authorizeForm();
        $index = $this->resolveLineIndex($lineRef);
        if ($index === null) {
            return;
        }
        $this->syncAutomaticLots();
        $line = $this->lines[$index] ?? [];
        $product = Product::where('company_id', $company->id)->findOrFail($line['product_id'] ?? null);
        abort_unless($product->track_expiry, 422);
        $this->expandedLotCustomization[$index] = true;
        if (! $append && ! empty($line['lots'])) {
            $this->dispatch('purchase-lot-edit', field: "lot-{$index}-0-lot_number");

            return;
        }
        $this->resetErrorBag("lines.{$index}.lots");
        $remaining = $this->lotProgress($line)['remaining'];
        $this->lines[$index]['lots'][] = [
            'lot_key' => $this->newUiIdentityKey(),
            'product_unit_id' => $line['product_unit_id'],
            'lot_number' => '',
            'expiry_date' => null,
            'quantity' => $remaining?->isPositive() ? SalesMoneyFormatter::formatQuantity($remaining) : '',
        ];
        $lotIndex = array_key_last($this->lines[$index]['lots']);
        $this->dispatch('purchase-lot-edit', field: "lot-{$index}-{$lotIndex}-lot_number");
    }

    public function removeLot(int|string $lineRef, int|string $lotRef): void
    {
        $this->authorizeForm();
        $index = $this->resolveLineIndex($lineRef);
        if ($index === null) {
            return;
        }
        $lotIndex = $this->resolveLotIndex($index, $lotRef);
        if ($lotIndex === null) {
            return;
        }
        unset($this->lines[$index]['lots'][$lotIndex]);
        $this->lines[$index]['lots'] = array_values($this->lines[$index]['lots']);
        $this->resetErrorBag("lines.{$index}.lots*");
    }

    /**
     * Progress in this line's purchase unit only. Do not present a partial
     * sum while a quantity is invalid, or imply any stock has been received.
     *
     * @param  array<string, mixed>  $line
     * @return array{allocated: ?BigDecimal, remaining: ?BigDecimal, invalid: ?string}
     */
    private function lotProgress(array $line): array
    {
        $field = 'quantity';
        try {
            $quantity = Quantity::of($line['quantity'] ?? null)->toBigDecimal();
            if (! $quantity->isPositive()) {
                return ['allocated' => null, 'remaining' => null, 'invalid' => $field];
            }
            $allocated = BigDecimal::zero();
            foreach ($line['lots'] ?? [] as $index => $lot) {
                $field = "lots.{$index}.quantity";
                $amount = Quantity::of($lot['quantity'] ?? null)->toBigDecimal();
                if (! $amount->isPositive()) {
                    return ['allocated' => null, 'remaining' => null, 'invalid' => $field];
                }
                $allocated = $allocated->plus($amount);
            }

            return ['allocated' => $allocated, 'remaining' => $quantity->minus($allocated), 'invalid' => null];
        } catch (InvalidQuantityException) {
            return ['allocated' => null, 'remaining' => null, 'invalid' => $field];
        }
    }

    /** Keep a partial split editable before an attempted confirmation saves a draft. */
    private function checkLotInputs(bool $andPost): bool
    {
        foreach ($this->lines as $index => $line) {
            if (! ($this->expandedLotCustomization[$index] ?? false)) {
                continue;
            }
            $this->resetErrorBag("lines.{$index}.lots");
            $progress = $this->lotProgress($line);
            $remaining = $progress['remaining'];
            if ($progress['invalid'] !== null) {
                $this->addError("lines.{$index}.".$progress['invalid'], __('purchasing.positive_quantity_required'));

                return false;
            }
            if ($remaining?->isNegative() || ($andPost && $remaining?->isPositive())) {
                $this->addError("lines.{$index}.lots", __($remaining->isNegative()
                    ? 'purchasing.lot_quantity_exceeds_line' : 'purchase_entry.partial'));

                return false;
            }
            foreach ($line['lots'] ?? [] as $lotIndex => $lot) {
                $date = $lot['expiry_date'] ?? null;
                if ($date === null || $date === '') {
                    continue;
                }
                try {
                    app(PurchaseDocumentRules::class)->date(is_string($date) ? $date : '');
                } catch (\InvalidArgumentException) {
                    $this->addError("lines.{$index}.lots.{$lotIndex}.expiry_date", __('purchase_entry.invalid_date'));

                    return false;
                }
            }
        }

        return true;
    }

    #[Locked]
    public bool $documentTotalsValid = false;

    public function recalculate(): void
    {
        $this->ensureLineIdentities();
        // A scan can also fill the empty cart after validation highlighted the search.
        if (count($this->lines) === 1 && ! empty($this->lines[0]['product_id']) && $this->getErrorBag()->has('quickProduct')) {
            foreach (['lines', 'lines.0.product_id'] as $field) {
                if ($this->getErrorBag()->first($field) === $this->getErrorBag()->first('quickProduct')) {
                    $this->resetErrorBag(['quickProduct', $field]);
                    break;
                }
            }
        }
        // Livewire hydrates every edit before running the updated hooks. Let the
        // currency hook clear old-currency amounts before any preview is calculated.
        if ($this->currencyUpdatePending) {
            return;
        }

        $this->documentTotalsValid = false;
        $this->previewGrandTotal = '0';
        if ($this->showPreview) {
            $this->cancelPreview();
        }
        $company = $this->authorizeFormReadOnly();
        $this->resetErrorBag('calculation');
        $this->resetErrorBag('exchange_rate');
        $this->resetErrorBag('discount_value');
        if ($this->lines === []) {
            $this->clearPurchaseTotals();

            return;
        }
        $results = [];
        try {
            if ($this->currency_code !== $this->previousCurrencyCode || $this->currency_minor_units === null) {
                $draftId = $this->savedDraftPublicId ?? $this->publicId;
                $draft = $draftId === null ? null : Purchase::where('company_id', $company->id)
                    ->where('public_id', $draftId)->where('currency_code', $this->currency_code)->first();
                $this->currency_minor_units = $draft?->resolvedCurrencyMinorUnits()
                    ?? app(CurrencyMinorUnitsResolver::class)->resolve($this->currency_code);
                $this->previousCurrencyCode = $this->currency_code;
            }

            $intent = $this->documentDiscountIntent();

            try {
                $rate = ExchangeRate::from($this->exchange_rate)->getValue();
                if ($this->currency_code === $company->base_currency_code && ! $rate->isEqualTo(1)) {
                    throw new \InvalidArgumentException;
                }
            } catch (InvalidMoneyException|\InvalidArgumentException) {
                $this->clearPurchaseTotals();
                $this->addError('exchange_rate', trim($this->exchange_rate) === ''
                    ? __('purchasing.exchange_rate_required')
                    : __('purchasing.invalid_exchange_rate'));

                return;
            }

            foreach ($this->lines as $line) {
                if (empty($line['product_id'])
                    || ! isset($line['quantity']) || ! is_string($line['quantity']) || trim($line['quantity']) === ''
                    || ! isset($line['unit_cost']) || ! is_string($line['unit_cost']) || trim($line['unit_cost']) === '') {
                    $this->clearPurchaseTotals();

                    return;
                }
            }

            $lineTaxIds = array_map(static fn (array $line): int|false => filter_var($line['tax_rate_id'] ?? null, FILTER_VALIDATE_INT), $this->lines);
            $taxIds = array_values(array_unique(array_filter($lineTaxIds)));
            $taxes = $taxIds === [] ? collect() : TaxRate::query()
                ->where('company_id', $company->id)
                ->where('active', true)
                ->whereKey($taxIds)
                ->get()
                ->keyBy('id');
            $discountScope = $this->discount_scope;
            $minor = $this->currency_minor_units;
            $allocationResult = null;

            if ($discountScope === 'document') {
                $candidates = [];
                foreach ($this->lines as $index => $line) {
                    $qty = Quantity::of($line['quantity'])->toBigDecimal();
                    $price = MoneyAmount::from($line['unit_cost'])->getAmount();
                    $subtotal = $qty->multipliedBy($price)->toScale($minor, RoundingMode::HALF_UP);
                    $tax = $taxes->get($lineTaxIds[$index] ?: 0);

                    $candidates[] = new DocumentDiscountLineCandidate(
                        lineNumber: $index + 1,
                        unitCost: $price,
                        quantity: $qty,
                        subtotal: $subtotal,
                        taxInclusive: $tax?->calculation === TaxRate::CALC_INCLUSIVE,
                        taxRate: $tax?->rate !== null ? BigDecimal::of((string) $tax->rate) : null,
                    );
                }

                try {
                    $allocationResult = app(DocumentDiscountAllocator::class)->allocate($intent, $candidates, $this->currency_code, $minor);
                } catch (\InvalidArgumentException $e) {
                    $this->clearPurchaseTotals();
                    $this->addError('discount_value', $e->getMessage());

                    return;
                }
            }

            foreach ($this->lines as $index => $line) {
                $tax = $taxes->get($lineTaxIds[$index] ?: 0);
                $qty = $line['quantity'];
                $cost = $line['unit_cost'];

                if ($discountScope === 'document' && $allocationResult !== null) {
                    $allocatedDiscount = $allocationResult->forLine($index + 1);
                    $result = app(PurchaseCalculator::class)->line(
                        $qty,
                        $cost,
                        'fixed',
                        (string) $allocatedDiscount,
                        $tax?->rate,
                        $tax?->calculation === TaxRate::CALC_INCLUSIVE,
                        $this->currency_code,
                        $this->exchange_rate,
                        $minor
                    );
                } else {
                    $lineDiscountType = $line['discount_type'] ?? 'none';
                    if ($lineDiscountType !== 'none') {
                        if (! isset($line['discount_value']) || ! is_string($line['discount_value']) || trim($line['discount_value']) === '') {
                            $this->clearPurchaseTotals();

                            return;
                        }
                        try {
                            BigDecimal::of($line['discount_value']);
                        } catch (\Throwable) {
                            $this->clearPurchaseTotals();

                            return;
                        }
                    }

                    $disc = isset($line['discount_value']) && is_string($line['discount_value']) && trim($line['discount_value']) !== '' ? $line['discount_value'] : '0';
                    $result = app(PurchaseCalculator::class)->line($qty, $cost, $line['discount_type'] ?? null,
                        $disc, $tax?->rate, $tax?->calculation === TaxRate::CALC_INCLUSIVE, $this->currency_code, $this->exchange_rate, $minor);
                }

                $this->lines[$index]['preview_discount'] = (string) $result->discount;
                $this->lines[$index]['preview_tax'] = (string) $result->tax;
                $this->lines[$index]['preview_total'] = (string) $result->total;
                $results[] = $result;
            }
            $total = app(SalesDocumentTotalsCalculator::class)->calculate($results);
            $this->totals = ['subtotal' => (string) $total->subtotalCurrency, 'discount' => (string) $total->discountTotalCurrency,
                'tax' => (string) $total->taxTotalCurrency, 'total' => (string) $total->grandTotalCurrency];
            $this->previewGrandTotal = (string) $total->grandTotalCurrency->toScale($minor, RoundingMode::HALF_UP);
            $this->resetErrorBag('currency');
            $this->documentTotalsValid = true;

            if (($this->settlement['mode'] ?? 'unpaid') === 'full') {
                $paymentCurrency = $this->settlementPaymentCurrency();
                if ($paymentCurrency === $this->currency_code) {
                    $this->settlement['amount'] = $this->previewGrandTotal;
                } else {
                    $this->settlement['purchase_amount'] = $this->previewGrandTotal;
                }
            }
        } catch (ValidationException $exception) {
            $this->clearPurchaseTotals();
            $this->addError('discount_value', $exception->errors()['discount_value'][0]);
        } catch (\InvalidArgumentException|MathException|ModelNotFoundException|InvalidMoneyException|InvalidQuantityException|InvalidUnitConversionException $exception) {
            $this->clearPurchaseTotals();
            $this->addError('calculation', __('purchasing.invalid_line_amounts'));
            if ($this->exchange_rate === '') {
                $this->addError('exchange_rate', __('purchasing.exchange_rate_required'));
            }
        }
    }

    private function clearPurchaseTotals(): void
    {
        $this->documentTotalsValid = false;
        $this->previewGrandTotal = '0';
        $this->totals = [];
        foreach ($this->lines as &$line) {
            unset($line['preview_discount'], $line['preview_tax'], $line['preview_total']);
        }
    }

    private function documentDiscountIntent(): DocumentDiscountIntent
    {
        try {
            return new DocumentDiscountIntent(
                discountType: $this->discount_type === 'percentage' ? 'percent' : $this->discount_type,
                discountValue: $this->discount_value,
            );
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['discount_value' => $exception->getMessage()]);
        }
    }

    public function save(bool $andPost = false): mixed
    {
        $this->focusFormErrors = true;
        $company = $this->authorizeForm();
        if ($andPost) {
            $this->authorizePurchasing('purchasing.purchase.post');
        }

        $this->resetErrorBag(['warehouse_id', 'document_locale']);

        // A completed save redirects to the document. Editing or posting it
        // requires opening its current revision, even after a lost response.
        if ($this->draftSubmitted) {
            $this->addError('draft', __('workflow.saved_draft_changed'));

            return null;
        }

        $this->documentDiscountIntent();

        foreach ($this->lines as $idx => $line) {
            $humanIndex = $idx + 1;
            if (! isset($line['quantity']) || ! is_string($line['quantity']) || trim($line['quantity']) === '') {
                $this->addError("lines.{$idx}.quantity", __('validation.required', ['attribute' => __('purchasing.line_attribute_quantity', ['index' => $humanIndex])]));

                return null;
            }
            if (! isset($line['unit_cost']) || ! is_string($line['unit_cost']) || trim($line['unit_cost']) === '') {
                $this->addError("lines.{$idx}.unit_cost", __('validation.required', ['attribute' => __('purchasing.line_attribute_cost', ['index' => $humanIndex])]));

                return null;
            }
            $lineDiscountType = $line['discount_type'] ?? 'none';
            if ($lineDiscountType !== 'none') {
                if (! isset($line['discount_value']) || ! is_string($line['discount_value']) || trim($line['discount_value']) === '') {
                    $this->addError("lines.{$idx}.discount_value", __('validation.required', ['attribute' => __('purchasing.line_attribute_discount', ['index' => $humanIndex])]));

                    return null;
                }
                try {
                    BigDecimal::of($line['discount_value']);
                } catch (\Throwable) {
                    $this->addError("lines.{$idx}.discount_value", __('validation.required', ['attribute' => __('purchasing.line_attribute_discount', ['index' => $humanIndex])]));

                    return null;
                }
            } else {
                $this->lines[$idx]['discount_value'] = '0';
            }
        }

        $this->syncAutomaticLots();
        if (! $this->checkLotInputs($andPost)) {
            return null;
        }

        $choice = ['mode' => 'unpaid'];
        if ($andPost) {
            // A rejected payment must leave the editable draft and its line identities intact.
            $this->previewError = null;
            $this->recalculate();
            $choice = $this->settlementChoice();
        }

        $data = $this->draftData();
        try {
            $draftId = $this->publicId ?? $this->savedDraftPublicId;
            if ($draftId !== null) {
                $current = Purchase::where('company_id', $company->id)->where('public_id', $draftId)->firstOrFail();
                $purchase = app(UpdatePurchaseDraftAction::class)->execute($current, auth()->user(), $data, $this->draftRevision);
            } elseif ($this->aiFormToken !== null && $this->aiFormKey !== null) {
                $purchase = DB::transaction(function () use ($company): Purchase {
                    app(AiDraftProvenance::class)->source($company, auth()->user(), $this->aiFormToken, session()->getId(), $this->aiFormKey, 'purchase', $this->aiFormRevision);

                    return app(PurchaseDraftCommands::class)->create($company, auth()->user(), $this->aiEditablePayload(), $this->aiFormKey, $this->aiDraftSourceId);
                });
            } else {
                $purchase = app(CreatePurchaseDraftAction::class)->fromForm($company, auth()->user(), $data, $this->confirmationRequestIdentity, $andPost);
            }
        } catch (ModelNotFoundException|\InvalidArgumentException|MathException|InvalidMoneyException|InvalidQuantityException|InvalidUnitConversionException|ValidationException $exception) {
            if ($this->addPurchaseHeaderError($exception) !== null) {
                return null;
            }
            if ($exception instanceof ModelNotFoundException) {
                throw $exception;
            }
            if ($exception instanceof ValidationException) {
                $emptyCart = $this->lines === [] || $this->hideStarter();
                foreach ($exception->errors() as $key => $messages) {
                    if ($emptyCart && $key === 'lines.0.item_description') {
                        // A product selection supplies the starter description.
                        continue;
                    }
                    foreach ($messages as $msg) {
                        $this->addError($key, $msg);
                        if ($emptyCart && in_array($key, ['lines', 'lines.0.product_id'], true)) {
                            $this->addError('quickProduct', $msg);
                        }
                    }
                }
            } else {
                $this->addError('draft', __('purchasing.invalid_draft'));
            }

            return null;
        }

        if (! $andPost && ! $purchase->wasRecentlyCreated && $this->publicId === null
            && $this->savedDraftPublicId === null && $this->aiFormToken === null) {
            // An identical create was already accepted. Never copy current
            // persisted line ids into the old editable Livewire state.
            return redirect()->route('purchases.show', $purchase->public_id);
        }
        $this->resetErrorBag('discount_value');
        $this->savedDraftPublicId = $purchase->public_id;
        $this->draftRevision = app(PurchaseDraftBuilder::class)->revision($purchase);
        $this->currency_minor_units = $purchase->resolvedCurrencyMinorUnits();
        $this->persistedLineDiscounts = [];
        foreach ($purchase->lines as $persistedLine) {
            $index = $persistedLine->line_number - 1;
            $this->lines[$index]['public_id'] = $persistedLine->public_id;
            foreach ($this->lines[$index]['lots'] ?? [] as $lotIndex => $lot) {
                if (isset($lot['public_id'], $persistedLine->lots[$lotIndex])) {
                    $this->lines[$index]['lots'][$lotIndex]['public_id'] = $persistedLine->lots[$lotIndex]->public_id;
                }
            }
            if ($persistedLine->discount_type !== null) {
                $this->persistedLineDiscounts[$persistedLine->public_id] = [
                    'discount_type' => $persistedLine->discount_type,
                    'discount_value' => (string) $persistedLine->discount_value,
                ];
            }
        }
        $this->savedDraftPayloadHash = hash('sha256', json_encode($this->draftData(), JSON_THROW_ON_ERROR));

        if ($this->aiFormToken !== null) {
            // Accepted proposals cannot be synchronized as unsubmitted edits on dehydration.
            // Retain their session state if the outer confirmation rolls back.
            DB::afterCommit(function (): void {
                try {
                    $this->discardAiInput();
                } catch (\Throwable) {
                    // The committed source is already marked accepted. A busy cache
                    // must not turn a successful post into a failed response.
                    $this->clearAiInput();
                }
            });
        }
        if (! $andPost) {
            $this->draftSubmitted = true;
            session()->flash('success', __('purchasing.draft_saved'));

            return redirect()->route('purchases.show', $purchase->public_id);
        }

        try {
            $user = auth()->user();
            $this->settlementPreview = $choice['mode'] !== 'unpaid';
            $preview = app(ImmediatePurchaseCommands::class)->preview($purchase, $user, $choice, $this->draftRevision);
            $this->previewData = $preview;
            $this->confirmationToken = $preview['confirmation_token'] ?? null;
            $this->executeKey = (string) Str::uuid();
            $this->previewDigest = $this->settlementDigest();
            $this->showPreview = true;
        } catch (ValidationException $exception) {
            $this->cancelPreview();
            $this->previewError = $exception->errors()['draft'][0] ?? __('commands.form_changed_repreview_required');
        } catch (\Throwable $e) {
            if ($e instanceof AuthorizationException || $e instanceof NoActiveCompanyException || ($e instanceof HttpException && $e->getStatusCode() === 403)) {
                throw $e;
            }
            $this->showPreview = false;
            $this->previewError = $this->resolveUserErrorMessage($e);
        }

        return null;
    }

    public function confirmPost(): mixed
    {
        $this->focusFormErrors = true;
        $company = $this->authorizeForm();
        $this->authorizePurchasing('purchasing.purchase.post');
        $user = auth()->user();

        $confirmation = $this->completedConfirmation ?? [
            'public_id' => $this->savedDraftPublicId,
            'token' => $this->confirmationToken,
            'key' => $this->executeKey,
            'digest' => $this->previewDigest,
            'paid' => $this->settlementPreview,
        ];

        if (($this->completedConfirmation === null && ! $this->showPreview) || ! $confirmation['token'] || ! $confirmation['key'] || ! $confirmation['public_id']) {
            $this->previewError = __('commands.preview_expired');

            return null;
        }

        $digestMatches = $confirmation['digest'] !== null && (
            $confirmation['digest'] === $this->settlementDigest()
            || ($this->legacySettlementDigest() !== null && $confirmation['digest'] === $this->legacySettlementDigest())
        );

        if (! $digestMatches) {
            $this->cancelPreview();
            $this->previewError = __('commands.form_changed_repreview_required');

            return null;
        }

        if (! empty($this->previewData['blockers']) || ($this->previewData['can_execute'] ?? true) === false) {
            $this->previewError = __('commands.cannot_confirm_blockers');

            return null;
        }

        $purchase = Purchase::where('company_id', $company->id)->where('public_id', $confirmation['public_id'])->firstOrFail();

        try {
            $paid = $confirmation['paid'];
            $result = app(ImmediatePurchaseCommands::class)->execute($purchase, $user, $confirmation['token'], $confirmation['key']);
            $this->completedConfirmation = $confirmation;
            $this->cancelPreview();
            session()->flash('success', __($paid ? 'purchase_settlement.posted_with_payment' : 'purchasing.purchase_posted'));

            return redirect()->route('purchases.show', $result['purchase']->public_id);
        } catch (\Throwable $e) {
            if ($e instanceof AuthorizationException || $e instanceof NoActiveCompanyException || ($e instanceof HttpException && $e->getStatusCode() === 403)) {
                throw $e;
            }
            $this->cancelPreview();
            $this->previewError = $this->resolveUserErrorMessage($e);

            return null;
        }
    }

    public function cancelPreview(): void
    {
        $this->showPreview = false;
        $this->previewData = null;
        $this->confirmationToken = null;
        $this->executeKey = null;
        $this->previewDigest = null;
        $this->settlementPreview = false;
    }

    public function settlementPaymentCurrency(): string
    {
        $company = app(CompanyContext::class)->company();
        $accountId = $this->settlement['money_account_id'] ?? null;
        if ((is_int($accountId) || is_string($accountId)) && ctype_digit((string) $accountId) && (int) $accountId > 0) {
            $type = in_array($this->settlement['payment_method'] ?? null, ['bank_transfer', 'check'], true) ? 'bank' : 'cash';
            $account = app(EligibleMoneyAccounts::class)->query($this->pageCompanyId, $type)->find($accountId);
            if ($account !== null && ! empty($account->currency_code)) {
                return $account->currency_code;
            }
        }

        if (($this->settlement['payment_method'] ?? null) === 'check' && ! empty($this->settlement['currency_code'])) {
            return $this->settlement['currency_code'];
        }

        return $this->currency_code ?: $company->base_currency_code;
    }

    /** @return array{remaining: string, credit: string|null}|null */
    private function settlementBalance(?string $paymentCurrency, string $baseCurrency): ?array
    {
        if (! $this->documentTotalsValid) {
            return null;
        }

        $mode = $this->settlement['mode'] ?? 'unpaid';
        $total = BigDecimal::of($this->previewGrandTotal);
        if ($mode === 'unpaid') {
            return ['remaining' => (string) $total, 'credit' => null];
        }
        if ($paymentCurrency === null || ! in_array($mode, ['full', 'partial'], true)) {
            return null;
        }

        $sameCurrency = $paymentCurrency === $this->currency_code;
        $paymentMinor = $sameCurrency ? $this->currency_minor_units : app(CurrencyMinorUnitsResolver::class)->resolve($paymentCurrency);
        $paid = $mode === 'full' && $sameCurrency ? $total : $this->settlementPreviewAmount('amount', $paymentMinor);
        $applied = $mode === 'full' ? $total : ($sameCurrency ? $paid : $this->settlementPreviewAmount('purchase_amount', $this->currency_minor_units));
        $consumed = $sameCurrency ? $applied : $this->settlementPreviewAmount('payment_currency_amount', $paymentMinor);
        if ($paid === null || $applied === null || $consumed === null || ! $applied->isPositive()
            || $consumed->isGreaterThan($paid) || ($mode === 'partial' && ! $applied->isLessThan($total))) {
            return null;
        }

        if ($paymentCurrency !== $baseCurrency) {
            try {
                ExchangeRate::from($this->settlement['exchange_rate'] ?? null);
            } catch (InvalidMoneyException) {
                return null;
            }
        }

        return [
            'remaining' => (string) $total->minus($applied),
            'credit' => $sameCurrency ? null : (string) $paid->minus($consumed),
        ];
    }

    private function settlementPreviewAmount(string $field, ?int $scale): ?BigDecimal
    {
        $raw = $this->settlement[$field] ?? null;
        if ($scale === null || ! is_string($raw) || ! preg_match('/\A\d{1,14}(?:\.\d{1,6})?\z/', $raw)) {
            return null;
        }
        $amount = BigDecimal::of($raw);

        return $amount->getScale() <= $scale && $amount->isPositive() ? $amount->toScale($scale) : null;
    }

    private function syncSettlementDefaults(?string $changedProperty = null): void
    {
        $user = auth()->user();
        if (! $user || ! $user->hasPermissionTo('purchasing.purchase.post') || ! $user->hasPermissionTo('money.vendor_payment.create')) {
            return;
        }
        $company = app(CompanyContext::class)->company();
        $initial = $this->previousSettlementCurrency === '';
        if ($initial) {
            $this->settlement['payment_date'] = now($company->timezone)->format('Y-m-d');
            $this->settlement['due_date'] = $this->settlement['payment_date'];
        }
        $preferredCurrency = $this->currency_code ?: $company->base_currency_code;
        $method = $this->settlement['payment_method'] ?? 'cash';
        $accountType = in_array($method, ['bank_transfer', 'check'], true) ? 'bank' : 'cash';
        $automatic = (int) ($this->settlement['money_account_id'] ?? 0) === ($this->defaultSettlementAccountId ?? 0);
        if ($initial || $changedProperty === 'settlement.payment_method' || ($changedProperty === 'currency_code' && $automatic)) {
            $account = app(EligibleMoneyAccounts::class)->query($this->pageCompanyId, $accountType)
                ->reorder()->orderByRaw('currency_code = ? desc', [$preferredCurrency])
                ->orderByRaw('currency_code = ? desc', [$company->base_currency_code])
                ->orderBy('sort_order')->orderBy('id')->first();
            $this->settlement['money_account_id'] = $account === null ? '' : (string) $account->id;
            $this->defaultSettlementAccountId = $account?->id;
        } elseif ($changedProperty === 'settlement.money_account_id') {
            $this->defaultSettlementAccountId = null;
        }
        $currency = $this->settlementPaymentCurrency();
        if ($method === 'check') {
            $this->settlement['currency_code'] = $currency;
        }
        if ($changedProperty === 'currency_code') {
            $this->settlement['purchase_amount'] = '';
            $this->settlement['payment_currency_amount'] = '';
        }
        if ($changedProperty === 'settlement.mode' && ($this->settlement['mode'] ?? null) === 'partial') {
            if ($currency === $this->currency_code && $this->settlement['amount'] === $this->previewGrandTotal) {
                $this->settlement['amount'] = '';
            }
            if ($currency !== $this->currency_code && $this->settlement['purchase_amount'] === $this->previewGrandTotal) {
                $this->settlement['purchase_amount'] = '';
            }
        }
        if ($currency === $company->base_currency_code) {
            $this->settlement['exchange_rate'] = '1.0000000000';
        } elseif ($currency !== $this->previousSettlementCurrency) {
            $this->settlement['exchange_rate'] = '';
        }
        if (! $initial && $currency !== $this->previousSettlementCurrency) {
            // Never reinterpret a previously entered amount in another currency.
            $this->settlement['amount'] = '';
            $this->settlement['purchase_amount'] = '';
            $this->settlement['payment_currency_amount'] = '';
        }
        if ($currency === $this->currency_code) {
            $this->settlement['payment_currency_amount'] = '';
            if (($this->settlement['mode'] ?? 'unpaid') === 'full' && $this->documentTotalsValid) {
                $this->settlement['amount'] = $this->previewGrandTotal;
            }
        } elseif (($this->settlement['mode'] ?? 'unpaid') === 'full' && $this->documentTotalsValid) {
            $this->settlement['purchase_amount'] = $this->previewGrandTotal;
        }
        $this->previousSettlementCurrency = $currency;
    }

    public function settlementDigest(): string
    {
        return hash('sha256', $this->computePayloadDigest().'|'.json_encode($this->settlement, JSON_THROW_ON_ERROR));
    }

    public function computePayloadDigest(): string
    {
        $normalizedLines = [];
        foreach ($this->lines as $line) {
            $discountType = $line['discount_type'] ?? 'none';
            if ($discountType === 'percentage') {
                $discountType = 'percent';
            }
            $normalizedLines[] = [
                'product_id' => ! empty($line['product_id']) ? (int) $line['product_id'] : null,
                'product_unit_id' => ! empty($line['product_unit_id']) ? (int) $line['product_unit_id'] : null,
                'item_description' => trim((string) ($line['item_description'] ?? '')),
                'quantity' => trim((string) ($line['quantity'] ?? '')),
                'unit_cost' => trim((string) ($line['unit_cost'] ?? '')),
                'discount_type' => $discountType !== 'none' ? $discountType : null,
                'discount_value' => $discountType !== 'none' ? trim((string) ($line['discount_value'] ?? '0')) : '0',
                'tax_rate_id' => ! empty($line['tax_rate_id']) ? (int) $line['tax_rate_id'] : null,
                'lots' => $this->stripUiKeysFromLots($line['lots'] ?? []),
            ];
        }

        $headerDiscountType = $this->discount_type;
        if ($headerDiscountType === 'percentage') {
            $headerDiscountType = 'percent';
        }
        $hasHeaderDiscount = ! $this->documentDiscountIntent()->isNone();
        $headerDiscountValue = $hasHeaderDiscount ? trim((string) $this->discount_value) : null;

        $normalized = [
            'vendor_id' => (int) $this->vendor_id,
            'warehouse_id' => $this->warehouse_id ? (int) $this->warehouse_id : null,
            'vendor_invoice_number' => $this->vendor_invoice_number ? trim($this->vendor_invoice_number) : null,
            'currency_code' => strtoupper(trim($this->currency_code)),
            'exchange_rate' => trim($this->exchange_rate),
            'purchase_date' => trim($this->purchase_date),
            'due_date' => $this->due_date ? trim($this->due_date) : null,
            'notes' => $this->notes !== null ? trim($this->notes) : null,
            'document_locale' => $this->document_locale,
            'discount_type' => $hasHeaderDiscount ? $headerDiscountType : null,
            'discount_value' => $headerDiscountValue,
            'lines' => $normalizedLines,
        ];

        return hash('sha256', json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function computeLegacyPayloadDigest(): ?string
    {
        if (! $this->documentDiscountIntent()->isNone()) {
            return null;
        }

        $normalizedLines = [];
        foreach ($this->lines as $line) {
            $discountType = $line['discount_type'] ?? 'none';
            if ($discountType === 'percentage') {
                $discountType = 'percent';
            }
            $normalizedLines[] = [
                'product_id' => ! empty($line['product_id']) ? (int) $line['product_id'] : null,
                'product_unit_id' => ! empty($line['product_unit_id']) ? (int) $line['product_unit_id'] : null,
                'item_description' => trim((string) ($line['item_description'] ?? '')),
                'quantity' => trim((string) ($line['quantity'] ?? '')),
                'unit_cost' => trim((string) ($line['unit_cost'] ?? '')),
                'discount_type' => $discountType !== 'none' ? $discountType : null,
                'discount_value' => $discountType !== 'none' ? trim((string) ($line['discount_value'] ?? '0')) : '0',
                'tax_rate_id' => ! empty($line['tax_rate_id']) ? (int) $line['tax_rate_id'] : null,
                'lots' => $this->stripUiKeysFromLots($line['lots'] ?? []),
            ];
        }

        $normalized = [
            'vendor_id' => (int) $this->vendor_id,
            'warehouse_id' => $this->warehouse_id ? (int) $this->warehouse_id : null,
            'vendor_invoice_number' => $this->vendor_invoice_number ? trim($this->vendor_invoice_number) : null,
            'currency_code' => strtoupper(trim($this->currency_code)),
            'exchange_rate' => trim($this->exchange_rate),
            'purchase_date' => trim($this->purchase_date),
            'due_date' => $this->due_date ? trim($this->due_date) : null,
            'notes' => $this->notes !== null ? trim($this->notes) : null,
            'document_locale' => $this->document_locale,
            'lines' => $normalizedLines,
        ];

        return hash('sha256', json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function legacySettlementDigest(): ?string
    {
        $legacyPayload = $this->computeLegacyPayloadDigest();
        if ($legacyPayload === null) {
            return null;
        }

        return hash('sha256', $legacyPayload.'|'.json_encode($this->settlement, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function settlementChoice(): array
    {
        $this->validate(['settlement.mode' => ['required', 'in:unpaid,full,partial']]);
        if ($this->settlement['mode'] === 'unpaid') {
            return ['mode' => 'unpaid'];
        }

        $company = app(CompanyContext::class)->company();
        $paymentCurrency = $this->settlementPaymentCurrency();
        if ($paymentCurrency === $company->base_currency_code) {
            $this->settlement['exchange_rate'] = '1.0000000000';
        }

        $check = ($this->settlement['payment_method'] ?? null) === 'check';
        $rules = [
            'settlement.payment_method' => ['required', 'in:cash,bank_transfer,check'],
            'settlement.money_account_id' => ['required', 'integer', 'min:1'],
            'settlement.payment_date' => ['required', 'string', 'date'],
            'settlement.amount' => ['required', 'string', 'regex:/^\d+(\.\d{1,6})?$/'],
            'settlement.exchange_rate' => ['required', 'string', 'regex:/^\d+(\.\d{1,10})?$/'],
        ];

        $isCrossCurrency = $paymentCurrency !== $this->currency_code;
        if (! $isCrossCurrency && $this->settlement['mode'] === 'full') {
            $this->settlement['amount'] = $this->previewGrandTotal;
        } elseif ($isCrossCurrency && $this->settlement['mode'] === 'full') {
            $this->settlement['purchase_amount'] = $this->previewGrandTotal;
        }

        if ($this->settlement['mode'] === 'partial' && ! $isCrossCurrency) {
            $this->settlement['purchase_amount'] = $this->settlement['amount'];
        }
        if ($this->settlement['mode'] === 'partial') {
            $rules['settlement.purchase_amount'] = ['required', 'string', 'regex:/^\d+(\.\d{1,6})?$/'];
        }

        if ($isCrossCurrency) {
            $rules['settlement.payment_currency_amount'] = ['required', 'string', 'regex:/^\d+(\.\d{1,6})?$/'];
        } else {
            $this->settlement['payment_currency_amount'] = '';
        }

        if ($check) {
            $rules += [
                'settlement.currency_code' => ['required', 'string', 'size:3'],
                'settlement.check_number' => ['required', 'string', 'max:100'],
                'settlement.bank_name' => ['required', 'string', 'max:200'],
                'settlement.drawer' => ['nullable', 'string', 'max:200'],
                'settlement.due_date' => ['required', 'date'],
            ];
        }

        $this->validate($rules, [], collect(array_keys($rules))->mapWithKeys(fn ($key) => [$key => __('purchase_settlement.'.str_replace('settlement.', '', $key))])->all());

        $payMinor = app(CurrencyMinorUnitsResolver::class)->resolve($paymentCurrency);
        $amountStr = (string) ($this->settlement['amount'] ?? '');
        if ($amountStr !== '') {
            $parts = explode('.', $amountStr);
            if (isset($parts[1]) && strlen($parts[1]) > $payMinor) {
                throw ValidationException::withMessages(['settlement.amount' => __('purchase_settlement.precision_error', ['places' => $payMinor, 'currency' => $paymentCurrency])]);
            }
        }
        if ($isCrossCurrency) {
            $purchaseMinor = app(CurrencyMinorUnitsResolver::class)->resolve($this->currency_code);
            $purchaseAmountStr = (string) ($this->settlement['purchase_amount'] ?? '');
            if ($purchaseAmountStr !== '') {
                $parts = explode('.', $purchaseAmountStr);
                if (isset($parts[1]) && strlen($parts[1]) > $purchaseMinor) {
                    throw ValidationException::withMessages(['settlement.purchase_amount' => __('purchase_settlement.precision_error', ['places' => $purchaseMinor, 'currency' => $this->currency_code])]);
                }
            }
            $paymentCurrencyAmountStr = (string) ($this->settlement['payment_currency_amount'] ?? '');
            if ($paymentCurrencyAmountStr !== '') {
                $parts = explode('.', $paymentCurrencyAmountStr);
                if (isset($parts[1]) && strlen($parts[1]) > $payMinor) {
                    throw ValidationException::withMessages(['settlement.payment_currency_amount' => __('purchase_settlement.precision_error', ['places' => $payMinor, 'currency' => $paymentCurrency])]);
                }
            }
        }

        if ($this->documentTotalsValid && $this->previewGrandTotal !== null) {
            $grandTotal = BigDecimal::of($this->previewGrandTotal);
            if (! $isCrossCurrency) {
                $payAmount = BigDecimal::of($this->settlement['amount'] !== '' ? $this->settlement['amount'] : '0');
                if ($this->settlement['mode'] === 'full' && ! $payAmount->isEqualTo($grandTotal)) {
                    throw ValidationException::withMessages(['settlement.amount' => __('purchase_settlement.full_amount_error')]);
                } elseif ($this->settlement['mode'] === 'partial' && ($payAmount->isZero() || $payAmount->isGreaterThanOrEqualTo($grandTotal))) {
                    throw ValidationException::withMessages(['settlement.amount' => __('purchase_settlement.partial_amount_error')]);
                }
            } else {
                $purchaseAmount = BigDecimal::of(($this->settlement['purchase_amount'] ?? '') !== '' ? $this->settlement['purchase_amount'] : '0');
                if ($this->settlement['mode'] === 'full' && ! $purchaseAmount->isEqualTo($grandTotal)) {
                    throw ValidationException::withMessages(['settlement.purchase_amount' => __('purchase_settlement.full_amount_error')]);
                } elseif ($this->settlement['mode'] === 'partial' && ($purchaseAmount->isZero() || $purchaseAmount->isGreaterThanOrEqualTo($grandTotal))) {
                    throw ValidationException::withMessages(['settlement.purchase_amount' => __('purchase_settlement.partial_amount_error')]);
                }
            }
        }

        $choice = array_intersect_key($this->settlement, array_flip(['mode', 'payment_method', 'amount', 'exchange_rate']));
        $choice['money_account_id'] = (int) $this->settlement['money_account_id'];
        $choice['payment_date'] = ($this->settlement['payment_date'] ?? '') ?: now($company->timezone)->format('Y-m-d');
        if ($this->settlement['mode'] === 'partial') {
            $choice['purchase_amount'] = $this->settlement['purchase_amount'];
        }
        if ($isCrossCurrency && ($this->settlement['payment_currency_amount'] ?? '') !== '') {
            $choice['payment_currency_amount'] = $this->settlement['payment_currency_amount'];
        }
        if ($check) {
            $choice += array_intersect_key($this->settlement, array_flip(['currency_code', 'check_number', 'bank_name', 'drawer', 'due_date']));
        }

        return $choice;
    }

    private function addPurchaseHeaderError(\Throwable $exception): ?string
    {
        $error = match (true) {
            $exception instanceof ModelNotFoundException => match ($exception->getModel()) {
                Vendor::class => ['vendor_id', __('purchasing.vendor_unavailable')],
                Warehouse::class => ['warehouse_id', __('purchasing.receiving_warehouse_required')],
                default => null,
            },
            $exception instanceof \InvalidArgumentException => match ($exception->getMessage()) {
                'Document language must be enabled for this company.' => ['document_locale', __('purchasing.document_language_unavailable')],
                'Explicit vendor payment document language must be enabled.' => ['document_locale', __('purchasing.payment_language_unavailable')],
                'Direct-receipt purchase bills cannot use an in-transit warehouse.' => ['warehouse_id', __('purchasing.direct_warehouse_required')],
                'Staged purchase bills must use an in-transit warehouse.' => ['warehouse_id', __('purchasing.transit_warehouse_required')],
                __('purchasing.receiving_warehouse_required') => ['warehouse_id', __('purchasing.receiving_warehouse_required')],
                default => null,
            },
            default => null,
        };
        if ($error === null) {
            return null;
        }
        [$field, $message] = $error;
        $this->addError($field, $message);

        return $message;
    }

    protected function resolveUserErrorMessage(\Throwable $e): string
    {
        if ($e instanceof AuthorizationException
            || $e instanceof NoActiveCompanyException
            || ($e instanceof HttpException && $e->getStatusCode() === 403)) {
            throw $e;
        }

        report($e);

        $headerError = $this->addPurchaseHeaderError($e);
        if ($headerError !== null) {
            return $headerError;
        }

        $msg = strtolower($e->getMessage());

        if (str_contains($msg, 'outgoing check requires an active bank account')
            || str_contains($msg, 'choose an active company payment account')
            || str_contains($msg, 'choose an active matching company payment account')) {
            $this->addError('settlement.money_account_id', __('purchase_settlement.no_accounts'));
        }
        if (str_contains($msg, 'check currency')) {
            $this->addError('settlement.currency_code', __('purchase_settlement.currency_code'));
        }
        if (str_contains($msg, 'check due date')) {
            $this->addError('settlement.due_date', __('purchase_settlement.due_date'));
        }
        if (str_contains($msg, 'cross-currency') || str_contains($msg, 'payment_currency_amount')) {
            $this->addError('settlement.payment_currency_amount', __('purchase_settlement.payment_currency_amount'));
        }
        if (str_contains($msg, 'reviewed payment and allocation amounts')
            || str_contains($msg, 'payment amount must be strictly positive')
            || (str_contains($msg, 'allocated amount') && str_contains($msg, 'exceeds'))) {
            $this->addError('settlement.amount', __('purchase_settlement.check_amount'));
        }
        if (str_contains($msg, 'exchange_rate') || str_contains($msg, 'exchange rate')) {
            $this->addError('settlement.exchange_rate', __('purchase_settlement.exchange_rate'));
        }

        if ($e instanceof \InvalidArgumentException) {
            if (str_contains($msg, 'token') || str_contains($msg, 'expired') || str_contains($msg, 'stale')) {
                return __('commands.preview_expired');
            }
            // PurchaseDraftIntegrity already translates this multi-field warning.
            if ($e->getMessage() === __('purchasing.post_integrity_failed')
                || str_contains($msg, 'post_integrity_failed') || str_contains($msg, 'integrity')) {
                return __('purchasing.post_integrity_failed');
            }
            if (str_contains($msg, 'positive_post_total_required')) {
                return __('purchasing.positive_post_total_required');
            }
            if (str_contains($msg, 'lot') || str_contains($msg, 'expiry')) {
                return __('purchasing.lots_must_be_complete');
            }

            return __('commands.code_validation_failed');
        }

        if ($e instanceof InvalidUnitConversionException || $e instanceof InvalidQuantityException) {
            return __('mobile.invalid_unit');
        }

        if ($e instanceof ConflictHttpException
            || $e->getCode() === 409
            || ($e instanceof HttpException && $e->getStatusCode() === 409)) {
            if (str_contains($msg, 'expired')) {
                return __('commands.preview_expired');
            }
            if (str_contains($msg, 'changed') || str_contains($msg, 'stale')) {
                return __('commands.form_changed_repreview_required');
            }

            return __('commands.conflict_error');
        }

        return __('commands.generic_error');
    }

    /** @return array<string, mixed> */
    private function draftData(): array
    {
        $company = app(CompanyContext::class)->company();
        if ($this->currency_code === $company->base_currency_code) {
            $this->exchange_rate = '1.0000000000';
        }

        $lines = $this->lines;
        foreach ($lines as &$line) {
            unset($line['preview_discount'], $line['preview_tax'], $line['preview_total'], $line['row_key']);
            if (isset($line['lots']) && is_array($line['lots'])) {
                $line['lots'] = $this->stripUiKeysFromLots($line['lots']);
            }
            if (! empty($line['public_id']) && isset($this->persistedLineDiscounts[$line['public_id']])) {
                $line['discount_type'] = $this->persistedLineDiscounts[$line['public_id']]['discount_type'];
                $line['discount_value'] = $this->persistedLineDiscounts[$line['public_id']]['discount_value'];
            } else {
                $line['discount_type'] = 'none';
                $line['discount_value'] = '0';
            }
        }
        unset($line);
        $selectedProductIds = collect($lines)->pluck('product_id')->filter()->unique()->values()->all();
        $selectedProducts = ! empty($selectedProductIds)
            ? Product::where('company_id', $company->id)->whereIn('id', $selectedProductIds)->get()->keyBy('id')
            : collect();

        foreach ($lines as $idx => &$line) {
            $pid = ! empty($line['product_id']) ? (int) $line['product_id'] : null;
            $product = $pid ? $selectedProducts->get($pid) : null;
            if ($product && $product->track_expiry) {
                if (empty($line['lots']) && ! ($this->expandedLotCustomization[$idx] ?? false)) {
                    $line['lots'] = [[
                        'product_unit_id' => $line['product_unit_id'] ?? null,
                        'lot_number' => null,
                        'expiry_date' => null,
                        'quantity' => (string) ($line['quantity'] ?? ''),
                    ]];
                }
            } elseif ($product !== null) {
                $line['lots'] = [];
            }
        }
        unset($line);

        $data = [];
        foreach (['vendor_id', 'vendor_invoice_number', 'warehouse_id', 'purchase_date', 'due_date', 'currency_code', 'exchange_rate', 'document_locale', 'notes'] as $field) {
            $data[$field] = $this->{$field};
        }
        $data['discount_type'] = $this->discount_type;
        $data['discount_value'] = $this->discount_value;
        $data['discount_scope'] = $this->discount_scope;
        $data['discount_basis'] = 'subtotal';
        $data['discount_calculation_version'] = $this->discount_calculation_version;
        if ($this->currency_minor_units !== null) {
            $data['currency_minor_units'] = $this->currency_minor_units;
        }
        $data['lines'] = $lines;

        return $data;
    }

    private function hideStarter(): bool
    {
        return $this->publicId === null && $this->aiFormToken === null
            && count($this->lines) === 1 && $this->firstTrulyEmptyLineIndex($this->lines, 'unit_cost') === 0
            && ($this->lines[0]['quantity'] ?? null) === '1' && ($this->lines[0]['unit_cost'] ?? null) === '0'
            && ($this->lines[0]['discount_value'] ?? null) === '0' && empty($this->lines[0]['product_unit_id'])
            && ! ($this->expandedRowOptions[0] ?? false);
    }

    public function render(): View
    {
        $company = $this->authorizeFormReadOnly();
        $this->ensureLineIdentities();
        $unitOptions = [];
        $expiryLines = [];
        $lotProgress = [];
        $selectedProductIds = collect($this->lines)->pluck('product_id')->filter()->unique()->values()->all();
        $selectedProducts = $selectedProductIds !== []
            ? Product::where('company_id', $company->id)->whereIn('id', $selectedProductIds)
                ->with(['productUnits' => fn ($units) => $units->where('company_id', $company->id)->where('active', true)
                    ->whereHas('unit', fn ($unit) => $unit->where('company_id', $company->id)->where('active', true))->with('unit')])->get()->keyBy('id')
            : collect();
        abort_unless($selectedProducts->count() === count($selectedProductIds), 404);
        foreach ($this->lines as $index => $line) {
            if (! empty($line['product_id'])) {
                $product = $selectedProducts->get($line['product_id']);
                $expiryLines[$index] = $product->track_expiry;
                $unitOptions[$index] = $product->productUnits;
                if ($product->track_expiry && ($this->expandedLotCustomization[$index] ?? false)) {
                    $lotProgress[$index] = $this->lotProgress($line);
                }
            }
        }
        $editingPurchase = $this->publicId === null ? null : Purchase::where('company_id', $company->id)
            ->where('public_id', $this->publicId)->firstOrFail(['id', 'is_staged']);
        $staged = $editingPurchase?->isStaged() ?? false;

        // Keep the current local label for recovery, even if the warehouse became inactive.
        $candidates = Warehouse::where('company_id', $company->id)
            ->where(fn ($query) => $query->where('active', true)->where('is_transit', $staged)
                ->orWhere('id', $this->warehouse_id))
            ->get(['id', 'name_ar', 'name_en', 'active', 'is_transit']);
        $warehouses = $candidates->where('active', true)->where('is_transit', $staged);
        $unavailableWarehouse = null;
        $warehouseTypeMismatch = false;
        if ($this->warehouse_id !== null && ! $warehouses->contains('id', $this->warehouse_id)) {
            $selected = $candidates->firstWhere('id', $this->warehouse_id);
            $unavailableWarehouse = $selected?->displayName() ?? __('purchasing.warehouse_unavailable');
            $warehouseTypeMismatch = $selected?->active && $selected->is_transit !== $staged;
        }

        $lastPriceHints = [];
        if ($this->vendor_id !== null && auth()->check() && auth()->user()->can('purchasing.cost.view')) {
            $productIds = collect($this->lines)
                ->pluck('product_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            if (! empty($productIds)) {
                $hintsByProduct = app(VendorProductPriceHistoryQuery::class)
                    ->latestForProducts($this->vendor_id, $productIds, $company->id);

                foreach ($this->lines as $index => $line) {
                    $pid = (int) ($line['product_id'] ?? 0);
                    if ($pid > 0 && isset($hintsByProduct[$pid])) {
                        $item = $hintsByProduct[$pid];
                        $lastPriceHints[$index] = [
                            'unit_cost' => $item->unit_cost,
                            'currency_code' => $item->currency_code,
                            'unit_name' => $item->unit_name,
                            'purchase_date' => $item->purchase_date,
                            'purchase_number' => $item->purchase_number,
                        ];
                    }
                }
            }
        }

        $selectedVendor = $this->vendor_id
            ? Vendor::where('company_id', $company->id)->where('status', 'active')->find($this->vendor_id)
            : null;
        $user = auth()->user();
        $canPost = $user && $user->hasPermissionTo('purchasing.purchase.post');
        $canPay = $canPost && $user->hasPermissionTo('money.vendor_payment.create');
        $canPayCheck = $canPay && $user->hasPermissionTo('money.check.outgoing.manage');

        $settlementAccounts = $canPay && ($this->settlement['mode'] ?? 'unpaid') !== 'unpaid'
            ? app(EligibleMoneyAccounts::class)->query(
                (int) $company->id,
                in_array($this->settlement['payment_method'] ?? null, ['bank_transfer', 'check'], true) ? 'bank' : 'cash'
            )->get()
            : collect();

        $selectedAccount = $settlementAccounts->firstWhere('id', $this->settlement['money_account_id'] ?? null);
        $settlementBalance = $canPay ? $this->settlementBalance($selectedAccount?->currency_code, $company->base_currency_code) : null;

        return view('livewire.pages.purchasing.purchase-form', [
            'hideStarter' => $this->hideStarter(),
            'lotProgress' => $lotProgress,
            'companyToday' => now($company->timezone)->toDateString(),
            'baseCurrencyCode' => $company->base_currency_code,
            'selectedProducts' => $selectedProducts,
            'selectedVendor' => $selectedVendor,
            'warehouses' => $warehouses,
            'unavailableWarehouse' => $unavailableWarehouse,
            'warehouseTypeMismatch' => $warehouseTypeMismatch,
            'staged' => $staged,
            'currencies' => $company->currencies()->where('enabled', true)->get(),
            'languages' => $company->languages()->where('enabled', true)->get(),
            'taxes' => TaxRate::where('company_id', $company->id)->where('active', true)->get(),
            'unitOptions' => $unitOptions,
            'expiryLines' => $expiryLines,
            'duplicateWarning' => app(DuplicateVendorInvoice::class)->exists($company->id, $this->vendor_id, $this->vendor_invoice_number, $editingPurchase?->id),
            'lastPriceHints' => $lastPriceHints,
            'canManageVendors' => auth()->user()->can('vendors.manage'),
            'canPost' => $canPost,
            'canPay' => $canPay,
            'canPayCheck' => $canPayCheck,
            'settlementAccounts' => $settlementAccounts,
            'settlementBalance' => $settlementBalance,
            'previewData' => $this->previewData,
            'showPreview' => $this->showPreview,
            'previewError' => $this->previewError,
        ]);
    }
}
