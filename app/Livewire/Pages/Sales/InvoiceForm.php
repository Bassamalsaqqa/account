<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Sales;

use App\Application\AI\AiDraftProvenance;
use App\Application\Commands\ImmediateSaleCommands;
use App\Application\Commands\SalesInvoiceCommands;
use App\Application\Reporting\Security\ReportingGuard;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Domain\Money\Exceptions\InvalidMoneyException;
use App\Domain\Sales\Calculators\SalesDocumentTotalsCalculator;
use App\Domain\Sales\Calculators\SalesLineCalculationInput;
use App\Domain\Sales\Calculators\SalesLineCalculator;
use App\Domain\Sales\DocumentDiscountIntent;
use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use App\Domain\Sales\Queries\CustomerCreditLimitQuery;
use App\Domain\Sales\Queries\CustomerLastPriceQuery;
use App\Livewire\Concerns\AdjustsDocumentQuantity;
use App\Livewire\Concerns\AiUnsavedForm;
use App\Livewire\Concerns\CameraBarcodeScan;
use App\Livewire\Concerns\FindsEmptyDocumentLine;
use App\Livewire\Concerns\HandlesDocumentLineIdentity;
use App\Livewire\Concerns\HandlesInvoiceSettlement;
use App\Livewire\Concerns\HandlesSearchableSelectors;
use App\Livewire\Concerns\QuickPartyCreate;
use App\Livewire\Concerns\QuickProductCreate;
use App\Livewire\Concerns\ResolvesSalesInvoiceErrors;
use App\Livewire\Concerns\ReviewsSalesCurrency;
use App\Livewire\Concerns\ValidatesSalesHeaderDiscount;
use App\Livewire\Concerns\ValidatesSalesLineAmounts;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Money\EligibleMoneyAccounts;
use App\Services\Sales\ImmediateSettlementPreview;
use App\Services\Sales\SalesActorGuard;
use App\Services\Sales\SalesProductSelection;
use App\Services\Search\ProductCodeMatch;
use App\Support\InvoiceConfirmation;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

#[Layout('layouts.app')]
class InvoiceForm extends Component
{
    use AdjustsDocumentQuantity;
    use AiUnsavedForm {
        applyAiEditResult as private applyAiEditResultToForm;
    }
    use CameraBarcodeScan;
    use FindsEmptyDocumentLine;
    use HandlesDocumentLineIdentity;
    use HandlesInvoiceSettlement;
    use HandlesSearchableSelectors;
    use QuickPartyCreate;
    use QuickProductCreate;
    use ResolvesSalesInvoiceErrors;
    use ReviewsSalesCurrency;
    use ValidatesSalesHeaderDiscount;
    use ValidatesSalesLineAmounts;

    protected function onPreviewTotalsInvalidated(): void
    {
        if ($this->automaticPaymentAmount) {
            $this->settlement['amount'] = '';
        }
        $this->cashExcess = '';
        $this->recalculateSettlementPreview();
    }

    protected function salesDiscountDocumentCurrencyMinorUnits(): ?int
    {
        return $this->invoice !== null && $this->invoice->currency_code === $this->currency_code
            ? $this->invoice->resolvedCurrencyMinorUnits()
            : null;
    }

    /** @return list<string> */
    private function manualPricePermissions(): array
    {
        return ['sales.invoice.change_price'];
    }

    protected function quickProductFormPermission(): string
    {
        return $this->quickProductDocumentId === null ? 'sales.invoice.create' : 'sales.invoice.edit_draft';
    }

    protected function assertQuickProductDraft(): void
    {
        if ($this->quickProductDocumentId !== null) {
            $document = SalesInvoice::where('company_id', $this->pageCompanyId)->findOrFail($this->quickProductDocumentId);
            abort_unless($document->isDraft(), 403);
        }
    }

    protected function quickPartyKind(): string
    {
        return 'customer';
    }

    protected function quickPartyFormPermission(): string
    {
        return $this->isEditing ? 'sales.invoice.edit_draft' : 'sales.invoice.create';
    }

    protected function authorizeQuickPartyForm(): Company
    {
        return DB::transaction(fn () => app(SalesActorGuard::class)->lockAndAuthorize($this->pageCompanyId, auth()->user(), $this->quickPartyFormPermission()));
    }

    protected function selectQuickParty(int $id): void
    {
        $this->customer_id = $id;
        $this->updatedCustomerId();
    }

    public ?SalesInvoice $invoice = null;

    #[Locked]
    public bool $isEditing = false;

    #[Locked]
    public bool $confirmationOnly = false;

    public ?int $customer_id = null;

    public ?int $warehouse_id = null;

    public string $currency_code = 'ILS';

    public string $exchange_rate = '1.0000000000';

    public string $issue_date = '';

    public string $due_date = '';

    public ?string $notes = null;

    public ?string $terms = null;

    public string $document_locale = 'ar';

    public string $barcodeSearch = '';

    #[Locked]
    public int $pageCompanyId;

    #[Locked]
    public int $pageActorId = 0;

    /**
     * @var list<array{
     *     id?: ?int,
     *     row_key?: string,
     *     product_id?: ?int,
     *     product_unit_id?: ?int,
     *     item_description: string,
     *     quantity: string|numeric,
     *     unit_price: string|numeric,
     *     discount_type: string,
     *     discount_value: string|numeric,
     *     tax_rate_id?: ?int,
     *     subtotal?: string,
     *     discount_amount?: string,
     *     tax_amount?: string,
     *     line_total?: string,
     *     available_quantity?: ?string,
     * }>
     */
    public array $lines = [];

    #[Locked]
    public ?string $descriptionRowKey = null;

    // Preview totals
    public string $previewSubtotal = '0.00';

    public string $previewDiscountTotal = '0.00';

    public string $previewTaxTotal = '0.00';

    public string $previewGrandTotal = '0.00';

    #[Locked]
    public string $discount_scope = 'document';

    #[Locked]
    public int $discount_calculation_version = 2;

    #[Locked]
    public ?int $currency_minor_units = null;

    /** @var array<int|string, array{discount_type: string, discount_value: string}> */
    #[Locked]
    public array $persistedLineDiscounts = [];

    /** @var array<int, int> Saved line ID to product ID for lines originally missing a unit. */
    #[Locked]
    public array $draftLinesMissingUnit = [];

    public string $discount_type = 'none';

    public mixed $discount_value = '0';

    public bool $showDiscountControl = false;

    #[Locked]
    public ?string $previousCurrencyCode = null;

    // Phase 11 Command Parity & State Guarding
    #[Locked]
    public ?string $createRequestKey = null;

    #[Locked]
    public ?string $updateRequestKey = null;

    #[Locked]
    public ?string $lastSavedPayloadDigest = null;

    #[Locked]
    public ?string $draftRevision = null;

    #[Locked]
    public bool $sentDocumentDiscount = false;

    #[Locked]
    public ?string $confirmationToken = null;

    #[Locked]
    public ?string $executeKey = null;

    #[Locked]
    public ?string $previewDigest = null;

    public bool $showPreview = false;

    /**
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $previewData = null;

    public ?string $previewError = null;

    #[Locked]
    public bool $needsFreshReview = false;

    #[Locked]
    public bool $draftConflict = false;

    public function mount(CompanyContext $context, ?string $publicId = null, ?int $customer_id = null): void
    {
        $customer_id ??= request()->integer('customer_id') ?: null;
        $company = $context->company();
        $this->pageCompanyId = (int) $company->id;
        $user = auth()->user();
        $this->pageActorId = (int) $user->id;

        $this->createRequestKey = (string) Str::uuid();
        $this->updateRequestKey = (string) Str::uuid();

        if ($publicId !== null) {
            if (! $user->hasPermissionTo('sales.invoice.edit_draft')) {
                abort(403, 'Unauthorized.');
            }

            $this->invoice = SalesInvoice::with('lines')
                ->where('company_id', $company->id)
                ->where('public_id', $publicId)
                ->firstOrFail();

            if (! $this->invoice->isDraft()) {
                abort(400, 'Cannot edit invoice in non-draft status.');
            }

            $this->draftRevision = app(SalesInvoiceCommands::class)->draftRevision($this->invoice);
            $this->quickProductDocumentId = (int) $this->invoice->id;
            $this->isEditing = true;
            $this->customer_id = $this->invoice->customer_id;
            $this->warehouse_id = $this->invoice->warehouse_id;
            $this->currency_code = $this->invoice->currency_code;
            $this->exchange_rate = (string) $this->invoice->exchange_rate;
            $this->issue_date = $this->invoice->issue_date->toDateString();
            $this->due_date = $this->invoice->due_date?->toDateString() ?? '';
            $this->notes = $this->invoice->notes;
            $this->terms = $this->invoice->terms;
            $this->document_locale = $this->invoice->document_locale ?? 'ar';
            $this->discount_type = $this->invoice->discount_type ?? 'none';
            $this->sentDocumentDiscount = $this->discount_type !== 'none';
            $this->discount_value = (string) ($this->invoice->discount_value ?? '0');
            $this->discount_scope = $this->invoice->discount_scope ?? 'document';
            $this->discount_calculation_version = (int) ($this->invoice->discount_calculation_version ?? 2);
            $this->currency_minor_units = $this->invoice->resolvedCurrencyMinorUnits();
            $this->previousCurrencyCode = $this->currency_code;
            if ($this->discount_type !== 'none' || ($this->discount_scope === 'document' && ! BigDecimal::of((string) ($this->discount_value ?: '0'))->isZero())) {
                $this->showDiscountControl = true;
            }

            $this->lines = [];
            $this->persistedLineDiscounts = [];
            foreach ($this->invoice->lines as $line) {
                if ($line->product_id !== null && $line->product_unit_id === null) {
                    $this->draftLinesMissingUnit[$line->id] = (int) $line->product_id;
                }

                $discountType = $line->discount_type ?? 'none';
                if ($discountType === 'percentage') {
                    $discountType = 'percent';
                }
                $this->persistedLineDiscounts[$line->id] = [
                    'discount_type' => $discountType,
                    'discount_value' => (string) ($line->discount_value ?? '0'),
                ];
                $this->lines[] = [
                    'id' => $line->id,
                    'product_id' => $line->product_id,
                    'product_unit_id' => $line->product_unit_id,
                    'item_description' => $line->item_description,
                    'quantity' => SalesMoneyFormatter::formatQuantity($line->quantity),
                    'unit_price' => SalesMoneyFormatter::formatMoneyInput($line->unit_price),
                    'discount_type' => $discountType,
                    'discount_value' => (string) ($line->discount_value ?? '0'),
                    'tax_rate_id' => $line->tax_rate_id,
                    'subtotal' => (string) $line->line_subtotal,
                    'discount_amount' => (string) $line->line_discount,
                    'tax_amount' => (string) $line->line_tax,
                    'line_total' => (string) $line->line_total,
                ];
            }
            if ($this->discount_scope === 'line'
                && ! collect($this->persistedLineDiscounts)->contains(fn (array $discount): bool => in_array($discount['discount_type'], ['fixed', 'percent'], true)
                    && BigDecimal::of($discount['discount_value'])->isPositive())) {
                $this->discount_scope = 'document';
                $this->discount_calculation_version = DocumentDiscountIntent::VERSION_CANONICAL;
            }
        } else {
            if (! $user->hasPermissionTo('sales.invoice.create')) {
                abort(403, 'Unauthorized.');
            }

            $this->customer_id = $customer_id;
            $this->currency_code = $company->base_currency_code;
            $this->previousCurrencyCode = $this->currency_code;
            $this->currency_minor_units = app(CurrencyMinorUnitsResolver::class)->resolveForCompany($company, $this->currency_code);
            $this->discount_scope = 'document';
            $this->discount_calculation_version = 2;
            $this->discount_type = 'none';
            $this->discount_value = '0';
            $this->showDiscountControl = false;
            $this->issue_date = Carbon::now($company->timezone)->toDateString();
            $this->due_date = Carbon::now($company->timezone)->addDays(30)->toDateString();
            $currentLocale = app()->getLocale();
            $this->document_locale = $company->isLanguageEnabled($currentLocale) ? $currentLocale : ($company->default_locale ?? 'ar');
            $this->warehouse_id = $company->inventorySettings?->default_warehouse_id;

            $this->lines = [
                [
                    'product_id' => null,
                    'product_unit_id' => null,
                    'item_description' => '',
                    'quantity' => '1',
                    'unit_price' => '0.00',
                    'discount_type' => 'none',
                    'discount_value' => '0',
                    'tax_rate_id' => null,
                    'subtotal' => '0.00',
                    'discount_amount' => '0.00',
                    'tax_amount' => '0.00',
                    'line_total' => '0.00',
                ],
            ];
        }

        if (! $this->isEditing) {
            $this->mountAiInput('sales');
            $this->previousCurrencyCode = $this->currency_code;
            if ($this->customer_id !== null && $this->aiFormToken === null) {
                $this->updatedCustomerId();
            }
        }
        $this->updatedWarehouseId();
        $this->syncSettlementDefaults();
        $this->ensureLineIdentities();
        $this->recalculate();
    }

    /** @param array<string, mixed> $result */
    protected function applyAiEditResult(array $result): void
    {
        $this->applyAiEditResultToForm($result);
        if ($this->currency_code !== $this->previousCurrencyCode) {
            $this->requirePriceReviewOnCurrencyChange();
            $this->previousCurrencyCode = $this->currency_code;
            $this->syncSettlementDefaults('currency_code');
            $this->recalculate();
        }
    }

    public function hydrate(): void
    {
        abort_unless(auth()->id() === $this->pageActorId, 403);

        $this->ensureLineIdentities();
    }

    public function toggleDiscountControl(): void
    {
        abort_unless(auth()->user()?->hasPermissionTo('sales.invoice.change_discount'), 403);

        $this->showDiscountControl = ! $this->showDiscountControl;
        if (! $this->showDiscountControl) {
            $this->discount_type = 'none';
            $this->discount_value = '0';
            $this->resetErrorBag('discount_value');
            $this->recalculate();
        }
    }

    public function updated(?string $property = null): void
    {
        if ($this->showPreview && ! in_array($property, ['showPreview', 'confirmationToken', 'executeKey', 'previewDigest', 'previewData', 'previewError'], true)) {
            $this->cancelPreview();
        }

        if ($property !== null && ($property === 'settlement' || str_starts_with($property, 'settlement.'))) {
            $this->settlementChanged($property);
        }
        if ($property === 'cashExcess') {
            $this->resetErrorBag('cashExcess');
        }
    }

    public function updatedCustomerId(): void
    {
        $this->customerCurrencyHint = null;
        $this->cashExcess = '';
        if ($this->customer_id !== null) {
            $customer = Customer::where('company_id', app(CompanyContext::class)->companyId())->find($this->customer_id);
            if ($customer !== null) {
                // Livewire assigns the entire batch before running update hooks.
                // The currency hook must see the last reviewed currency even when
                // a customer and currency arrive in the same request.
                if ($this->currency_code !== $this->previousCurrencyCode) {
                    return;
                }
                $previousCurrency = $this->currency_code;
                $newCurrency = $customer->default_currency_code ?? app(CompanyContext::class)->company()->base_currency_code;
                if ($newCurrency === $previousCurrency) {
                    // The customer event can flush edited line quantities in the same request.
                    // Refresh the total without applying method, currency or account defaults.
                    $this->recalculate();

                    return;
                }
                if ($this->hasEnteredItems()) {
                    // A preference must never redenominate an existing cart.
                    $this->customerCurrencyHint = $newCurrency;

                    return;
                }
                if ($this->discount_scope === 'line'
                    && collect($this->persistedLineDiscounts)->contains(fn ($discount) => ! BigDecimal::of((string) $discount['discount_value'])->isZero())) {
                    $this->addError('currency_code', __('sales.currency_change_legacy_discount'));
                } else {
                    $this->currency_code = $newCurrency;
                    if ($this->discount_type === 'fixed') {
                        $this->discount_value = '0';
                    }
                    $this->previousCurrencyCode = $this->currency_code;
                    $company = app(CompanyContext::class)->company();
                    if ($this->currency_code === $company->base_currency_code) {
                        $this->exchange_rate = '1.0000000000';
                    } else {
                        $this->exchange_rate = '';
                    }
                    $this->syncSettlementDefaults('currency_code');
                    $this->recalculate();
                }
            }
        }
    }

    public function updatedCurrencyCode(): void
    {
        $changed = $this->currency_code !== $this->previousCurrencyCode;
        if (! $changed) {
            $this->recalculate();

            return;
        }
        if ($this->discount_scope === 'line'
            && collect($this->persistedLineDiscounts)->contains(fn ($discount) => ! BigDecimal::of((string) $discount['discount_value'])->isZero())) {
            $this->currency_code = $this->previousCurrencyCode;
            $this->recalculate();
            $this->addError('currency_code', __('sales.currency_change_legacy_discount'));

            return;
        }

        $this->requirePriceReviewOnCurrencyChange();
        if ($this->discount_type === 'fixed') {
            $this->discount_value = '0';
        }

        $this->previousCurrencyCode = $this->currency_code;
        $company = app(CompanyContext::class)->company();
        if ($this->currency_code === $company->base_currency_code) {
            $this->exchange_rate = '1.0000000000';
        } else {
            $this->exchange_rate = '';
        }
        $this->syncSettlementDefaults('currency_code');
        $this->recalculate();
    }

    public function saveDraft(): mixed
    {
        if ($this->showPreview || $this->showQuickCustomerModal || $this->showQuickProductModal) {
            return null;
        }

        return $this->save(false, app(SalesInvoiceCommands::class));
    }

    public function scanBarcode(): void
    {
        $context = app(CompanyContext::class);
        abort_unless(auth()->check() && $context->hasCompany() && (int) $context->companyId() === (int) $this->pageCompanyId, 403);
        $user = auth()->user();
        abort_unless($user->hasPermissionTo($this->isEditing ? 'sales.invoice.edit_draft' : 'sales.invoice.create'), 403);

        $raw = trim((string) $this->barcodeSearch);
        if ($raw === '') {
            return;
        }

        // Reject oversized barcode instead of truncating to a different valid barcode
        if (mb_strlen($raw) > 128) {
            $this->addError('barcodeSearch', __('workflow.barcode_too_long'));

            return;
        }

        $term = $raw;

        if ($this->showPreview) {
            $this->cancelPreview();
        }

        $match = ProductCodeMatch::scan($this->pageCompanyId, $term, stockOnly: false);
        $product = $match->product;
        $productUnit = $match->unit;
        if ($product === null) {
            $this->addError('barcodeSearch', __($match->invalidUnit ? 'workflow.barcode_unit_mismatch' : 'workflow.product_not_found'));

            return;
        }

        if (! $this->hasPriceExchangeRate()) {
            return;
        }

        // Resolve the effective unit before matching a row.
        try {
            $selected = app(SalesProductSelection::class)->select(
                (int) $product->id,
                $productUnit?->id,
                $this->exchange_rate,
                $this->warehouse_id
            );
        } catch (\InvalidArgumentException|ModelNotFoundException|InvalidMoneyException|InvalidQuantityException|InvalidUnitConversionException $e) {
            $this->addError('barcodeSearch', __('commands.code_validation_failed'));

            return;
        }

        $starter = count($this->lines) === 1 ? $this->firstTrulyEmptyLineIndex($this->lines, 'unit_price') : null;
        if (! $this->addInvoiceSelection($selected, $starter)) {
            return;
        }

        $this->barcodeSearch = '';
        $this->resetErrorBag('barcodeSearch');
        $this->recalculate();
        $this->dispatch('barcode-scanned');
    }

    public function quickAddProduct(?int $productId = null, ?int $productUnitId = null): bool
    {
        $context = app(CompanyContext::class);
        abort_unless(auth()->check() && $context->hasCompany() && (int) $context->companyId() === (int) $this->pageCompanyId, 403);
        $company = DB::transaction(fn () => app(SalesActorGuard::class)->lockAndAuthorize(
            $this->pageCompanyId,
            auth()->user(),
            $this->isEditing ? 'sales.invoice.edit_draft' : 'sales.invoice.create'
        ));

        if ($this->isEditing) {
            $invoiceId = $this->invoice->id ?? $this->quickProductDocumentId;
            $freshInvoice = $invoiceId !== null
                ? SalesInvoice::where('company_id', $company->id)->whereKey($invoiceId)->first()
                : null;
            if ($freshInvoice === null || ! $freshInvoice->isDraft()) {
                $this->addError('quickProduct', __('sales.cannot_modify_posted'));

                return false;
            }
        }

        if ($productId === null || $productId <= 0) {
            return false;
        }

        if ($this->showPreview) {
            $this->cancelPreview();
        }

        $product = Product::where('company_id', $company->id)
            ->where('active', true)
            ->find($productId);

        if ($product === null) {
            $this->addError('quickProduct', __('workflow.product_not_found'));

            return false;
        }

        if (! $this->hasPriceExchangeRate()) {
            $this->addError('quickProduct', __('fin1.invalid_exchange_rate'));

            return false;
        }

        try {
            $selected = app(SalesProductSelection::class)->select(
                (int) $product->id,
                $productUnitId,
                $this->exchange_rate,
                $this->warehouse_id
            );
        } catch (\InvalidArgumentException|MathException|ModelNotFoundException|InvalidMoneyException|InvalidQuantityException|InvalidUnitConversionException) {
            $this->addError('quickProduct', __('commands.code_validation_failed'));

            return false;
        }

        $emptyIndex = $this->firstTrulyEmptyLineIndex($this->lines, 'unit_price');
        if (! $this->addInvoiceSelection($selected, $emptyIndex)) {
            return false;
        }

        $this->resetErrorBag('quickProduct');
        $this->recalculate();

        return true;
    }

    /**
     * Searching twice and scanning twice use the same exact match. Picking a
     * product in an explicit row still preserves the user's separate line.
     *
     * @param  array{product_id: int, product_unit_id: int, item_description: string, unit_price: string, available_quantity: ?string}  $selected
     */
    private function addInvoiceSelection(array $selected, ?int $emptyIndex): bool
    {
        foreach ($this->lines as $index => $line) {
            if ((int) ($line['product_id'] ?? 0) !== $selected['product_id']
                || (int) ($line['product_unit_id'] ?? 0) !== $selected['product_unit_id']
                || ! is_string($line['unit_price'])
                || preg_match('/^\d+(?:\.\d{1,6})?$/D', $line['unit_price']) !== 1
                || ! BigDecimal::of($line['unit_price'])->isEqualTo($selected['unit_price'])
                || $line['item_description'] !== $selected['item_description']
                || $line['discount_type'] !== 'none'
                || ! empty($line['tax_rate_id'])) {
                continue;
            }

            $quantity = $line['quantity'];
            if (! is_string($quantity) || preg_match('/^\d+(?:\.\d{1,6})?$/D', $quantity) !== 1) {
                $this->addError("lines.{$index}.quantity", __('commands.exact_string_required'));

                return false;
            }

            $next = (string) BigDecimal::of($quantity)->plus(1);
            try {
                // Validate both the chosen unit and its conversion to the base unit.
                $selection = app(SalesProductSelection::class)->restoreDraftUnit(
                    $selected['product_id'], $selected['product_unit_id'], $next, $this->warehouse_id
                );
            } catch (\InvalidArgumentException|ModelNotFoundException|InvalidUnitConversionException|InvalidQuantityException|MathException) {
                $this->addError("lines.{$index}.quantity", __('sales.draft_unit_quantity_mismatch'));

                return false;
            }

            $this->resetErrorBag("lines.{$index}.quantity");
            $this->lines[$index]['quantity'] = $next;
            $this->lines[$index]['available_quantity'] = $selection['available_quantity'];

            return true;
        }

        $rowKey = $emptyIndex !== null
            ? $this->lineRowKey($emptyIndex)
            : $this->newUiIdentityKey();

        $newLine = [
            'row_key' => $rowKey,
            'product_id' => $selected['product_id'],
            'product_unit_id' => $selected['product_unit_id'],
            'item_description' => $selected['item_description'],
            'quantity' => '1',
            'unit_price' => $selected['unit_price'],
            'discount_type' => 'none',
            'discount_value' => '0',
            'tax_rate_id' => null,
            'available_quantity' => $selected['available_quantity'],
            'subtotal' => '0.00',
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'line_total' => '0.00',
        ];

        if ($emptyIndex !== null) {
            $this->lines[$emptyIndex] = $newLine;
        } else {
            $this->lines[] = $newLine;
        }

        return true;
    }

    public function addLine(bool $forDescription = false): void
    {
        if ($this->showPreview) {
            $this->cancelPreview();
        }

        // A description-only item can use the starter already reserved for search and scans.
        if ($forDescription && ($emptyIndex = $this->firstTrulyEmptyLineIndex($this->lines)) !== null) {
            $this->descriptionRowKey = $this->lineRowKey($emptyIndex);

            return;
        }

        $this->lines[] = [
            'row_key' => $this->newUiIdentityKey(),
            'product_id' => null,
            'product_unit_id' => null,
            'item_description' => '',
            'quantity' => '1',
            'unit_price' => '0.00',
            'discount_type' => 'none',
            'discount_value' => '0',
            'tax_rate_id' => null,
            'subtotal' => '0.00',
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'line_total' => '0.00',
        ];
        if ($forDescription) {
            $this->descriptionRowKey = $this->lineRowKey(array_key_last($this->lines));
        }
        $this->invalidatePreviewTotals();
    }

    public function removeLine(int|string $lineRef): void
    {
        if ($this->showPreview) {
            $this->cancelPreview();
        }

        $index = $this->resolveLineIndex($lineRef);
        if ($index === null) {
            return;
        }

        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
        $this->recalculate();
    }

    public function selectProduct(int|string $lineRef, ?int $productId = null, ?int $productUnitId = null): bool
    {
        if ($this->showPreview) {
            $this->cancelPreview();
        }

        $context = app(CompanyContext::class);
        abort_unless(auth()->check() && $context->hasCompany() && (int) $context->companyId() === (int) $this->pageCompanyId, 403);
        $user = auth()->user();
        abort_unless($user->hasPermissionTo($this->isEditing ? 'sales.invoice.edit_draft' : 'sales.invoice.create'), 403);

        $index = $this->resolveLineIndex($lineRef);
        if ($index === null) {
            if (is_int($lineRef)) {
                abort(422);
            }

            return false;
        }

        if ($productId === null || $productId === 0) {
            $this->lines[$index] = $this->preserveLineRowKey($index, [
                'product_id' => null,
                'product_unit_id' => null,
                'item_description' => '',
                'quantity' => '1',
                'unit_price' => '0',
                'discount_type' => 'none',
                'discount_value' => '0',
                'tax_rate_id' => null,
            ]);
            $this->recalculate();

            return true;
        }

        if ($this->needsDraftUnitRecovery($this->lines[$index]) && (int) $this->lines[$index]['product_id'] === $productId) {
            if ($productUnitId !== null) {
                $this->changeUnit($lineRef, $productUnitId);
            }

            return ! empty($this->lines[$index]['product_unit_id']);
        }

        $product = Product::where('company_id', $this->pageCompanyId)
            ->where('id', $productId)
            ->where('active', true)
            ->first();

        if (! $product || ! $this->hasPriceExchangeRate()) {
            return false;
        }

        $selected = app(SalesProductSelection::class)->select(
            $productId,
            $productUnitId,
            $this->exchange_rate,
            $this->warehouse_id
        );
        $this->lines[$index] = $this->preserveLineRowKey($index, array_merge($this->lines[$index], $selected));
        $this->recalculate();

        return true;
    }

    public function changeUnit(int|string $lineRef, int $productUnitId): void
    {
        $context = app(CompanyContext::class);
        $user = auth()->user();
        abort_unless($user && $context->hasCompany() && $context->companyId() === $this->pageCompanyId, 403);
        abort_unless($user->hasPermissionTo($this->isEditing ? 'sales.invoice.edit_draft' : 'sales.invoice.create'), 403);

        $index = $this->resolveLineIndex($lineRef);
        if ($index === null) {
            return;
        }

        $line = $this->lines[$index];
        $productId = $line['product_id'] ?? null;
        if ($productId === null) {
            return;
        }

        $selection = app(SalesProductSelection::class);
        $unitField = "lines.{$index}.product_unit_id";
        $this->resetErrorBag($unitField);
        if ($this->needsDraftUnitRecovery($line)) {
            try {
                $selected = $selection->restoreDraftUnit($productId, $productUnitId, $line['quantity'], $this->warehouse_id);
            } catch (\InvalidArgumentException|ModelNotFoundException|InvalidUnitConversionException|InvalidQuantityException|MathException $exception) {
                $this->addError($unitField, $exception instanceof InvalidQuantityException
                    ? __('sales.draft_unit_quantity_mismatch')
                    : __('sales.draft_unit_invalid'));
                $this->dispatch('invoice-draft-unit-rejected', rowKey: $this->lineRowKey($index));

                return;
            }
        } else {
            if (! $this->hasPriceExchangeRate()) {
                $this->dispatch('invoice-draft-unit-rejected', rowKey: $this->lineRowKey($index));

                return;
            }
            $selected = $selection->select($productId, $productUnitId, $this->exchange_rate, $this->warehouse_id);
        }

        if ($this->showPreview) {
            $this->cancelPreview();
        }

        $this->lines[$index] = $this->preserveLineRowKey($index, array_merge($line, $selected));
        $this->recalculate();
    }

    /** @param array<string, mixed> $line */
    protected function needsDraftUnitRecovery(array $line): bool
    {
        $savedProductId = $this->draftLinesMissingUnit[$line['id'] ?? 0] ?? null;

        return $savedProductId !== null && $savedProductId === (int) ($line['product_id'] ?? 0)
            && empty($line['product_unit_id']);
    }

    public function updatedWarehouseId(): void
    {
        if ($this->showPreview) {
            $this->cancelPreview();
        }

        $selections = [];
        foreach ($this->lines as $index => $line) {
            if (! empty($line['product_id'])) {
                $selections[$index] = [
                    'product_id' => (int) $line['product_id'],
                    'product_unit_id' => ! empty($line['product_unit_id']) ? (int) $line['product_unit_id'] : null,
                ];
            }
        }

        $availability = app(SalesProductSelection::class)->availableQuantities($selections, $this->warehouse_id);
        foreach ($availability as $index => $quantity) {
            $this->lines[$index]['available_quantity'] = $quantity;
        }
    }

    #[Locked]
    public bool $documentTotalsValid = false;

    public function recalculate(): void
    {
        $this->ensureLineIdentities();
        $this->documentTotalsValid = false;
        $this->recalculateSettlementPreview();
        if ($this->showPreview) {
            $this->cancelPreview();
        }

        $company = app(CompanyContext::class)->company();
        try {
            $document = $this->invoice;
            $minorUnits = $document !== null && $document->currency_code === $this->currency_code
                ? $document->resolvedCurrencyMinorUnits()
                : app(CurrencyMinorUnitsResolver::class)->resolveForCompany($company, $this->currency_code);
            $this->currency_minor_units = $minorUnits;
        } catch (\InvalidArgumentException) {
            $this->currency_minor_units = null;
            $this->invalidatePreviewTotals();
            $this->addError('currency_code', __('commands.code_validation_failed'));

            return;
        }
        if ($this->pricesNeedReview()) {
            $this->invalidatePreviewTotals();

            return;
        }
        if (! $this->salesLineAmountsAreExact(editing: true) || ! $this->hasPriceExchangeRate(showError: $this->exchange_rate !== '')) {
            $this->invalidatePreviewTotals();

            return;
        }
        $lineCalculator = app(SalesLineCalculator::class);
        $totalsCalculator = app(SalesDocumentTotalsCalculator::class);

        $baseMinorUnits = app(CurrencyMinorUnitsResolver::class)->resolve($company->base_currency_code);
        $fx = BigDecimal::of($this->exchange_rate);

        $lineTaxIds = array_map(static fn (array $line): int|false => filter_var($line['tax_rate_id'] ?? null, FILTER_VALIDATE_INT), $this->lines);
        $taxIds = array_values(array_unique(array_filter($lineTaxIds)));
        $taxes = $taxIds === [] ? collect() : TaxRate::query()
            ->where('company_id', $company->id)
            ->whereKey($taxIds)
            ->get()
            ->keyBy('id');

        $discountScope = $this->discount_scope;
        $allocationResult = null;
        $this->resetErrorBag('discount_value');
        $headerDiscountIntent = $this->resolveHeaderDiscountIntent();
        if ($headerDiscountIntent === null) {
            $this->invalidatePreviewTotals();

            return;
        }

        if ($this->hasIncompleteDocumentLine()) {
            $this->invalidatePreviewTotals();

            return;
        }

        if ($discountScope === 'document' && ! $headerDiscountIntent->isNone()) {
            $allocationResult = $this->allocateSalesHeaderDiscount($headerDiscountIntent, $taxes, $lineTaxIds, $minorUnits);
            if ($allocationResult === null) {
                $this->invalidatePreviewTotals();

                return;
            }
        }

        $calcResults = [];

        foreach ($this->lines as $idx => $line) {
            $tax = $taxes->get($lineTaxIds[$idx] ?: 0);
            $taxRate = $tax === null ? null : BigDecimal::of((string) $tax->rate);
            $taxInclusive = $tax?->calculation === TaxRate::CALC_INCLUSIVE;

            if ($discountScope === 'document' && $allocationResult !== null) {
                $allocatedDiscount = $allocationResult->forLine($idx + 1);
                $input = new SalesLineCalculationInput(
                    quantity: $line['quantity'],
                    unitPrice: $line['unit_price'],
                    discountType: 'fixed',
                    discountValue: (string) $allocatedDiscount,
                    taxRate: $taxRate,
                    taxInclusive: $taxInclusive,
                    currencyMinorUnits: $minorUnits,
                    exchangeRate: $fx,
                    baseCurrencyMinorUnits: $baseMinorUnits,
                );
            } else {
                $discountType = (string) $line['discount_type'];
                if ($discountType === 'percentage') {
                    $discountType = 'percent';
                }

                $input = new SalesLineCalculationInput(
                    quantity: $line['quantity'],
                    unitPrice: $line['unit_price'],
                    discountType: $discountType !== 'none' ? $discountType : null,
                    discountValue: (string) $line['discount_value'],
                    taxRate: $taxRate,
                    taxInclusive: $taxInclusive,
                    currencyMinorUnits: $minorUnits,
                    exchangeRate: $fx,
                    baseCurrencyMinorUnits: $baseMinorUnits,
                );
            }

            $res = $lineCalculator->calculate($input);
            $calcResults[] = $res;

            $this->lines[$idx]['subtotal'] = (string) $res->subtotal;
            $this->lines[$idx]['discount_amount'] = (string) $res->discount;
            $this->lines[$idx]['tax_amount'] = (string) $res->tax;
            $this->lines[$idx]['line_total'] = (string) $res->total;
        }

        $totals = $totalsCalculator->calculate($calcResults);
        $oldGrandTotal = $this->previewGrandTotal;
        $this->previewSubtotal = (string) $totals->subtotalCurrency;
        $this->previewDiscountTotal = (string) $totals->discountTotalCurrency;
        $this->previewTaxTotal = (string) $totals->taxTotalCurrency;
        $this->previewGrandTotal = SalesMoneyFormatter::formatMoneyInput($totals->grandTotalCurrency);
        $this->documentTotalsValid = true;

        $this->syncPaymentToTotal($oldGrandTotal);
        $this->recalculateSettlementPreview();
    }

    public function requiresPaymentReview(): bool
    {
        $mode = $this->settlement['mode'] ?? 'unpaid';
        if ($mode !== 'full' || $this->cashExcess !== '') {
            return $mode === 'partial' || $this->cashExcess !== '';
        }

        $received = $this->settlement['amount'] ?? '';
        $applied = ($this->settlement['payment_currency_amount'] ?? '') ?: $this->previewGrandTotal;

        return is_string($received) && is_string($applied)
            && preg_match('/^\d+(?:\.\d{1,6})?$/D', $received) && preg_match('/^\d+(?:\.\d{1,6})?$/D', $applied)
            && BigDecimal::of($received)->isGreaterThan($applied);
    }

    public function saveAndConfirm(SalesInvoiceCommands $commands, bool $reviewFirst = false): mixed
    {
        if ($this->showQuickCustomerModal || $this->showQuickProductModal) {
            return null;
        }
        $reviewFirst = $reviewFirst || $this->needsFreshReview;
        $this->cancelPreview();
        $this->resetValidation();
        $response = $this->save(true, $commands);
        if (! empty($this->previewData['blockers'])) {
            $blockers = $this->previewData['blockers'];
            foreach ($blockers as $blocker) {
                $code = $blocker['code'] ?? 'generic';
                $key = 'commands.code_'.$code;
                $message = Lang::has($key) ? __($key) : __('commands.code_generic');
                $field = match ($code) {
                    'customer_inactive' => 'customer_id',
                    'warehouse_required', 'warehouse_inactive' => 'warehouse_id',
                    default => 'lines',
                };
                if (in_array($code, ['insufficient_stock', 'insufficient_fefo_stock', 'product_inactive'], true)
                    && isset($blocker['product_id'])) {
                    foreach ($this->lines as $index => $line) {
                        if ((int) ($line['product_id'] ?? 0) === (int) $blocker['product_id']) {
                            $this->addError('lines.'.$index.'.'.($code === 'product_inactive' ? 'product_id' : 'quantity'), $message);
                        }
                    }
                } else {
                    $this->addError($field, $message);
                }
            }
            $this->cancelPreview();

            return null;
        }
        $payment = $this->previewData['settlement'] ?? [];
        if (! $reviewFirst && $this->showPreview && $this->cashExcess === ''
            && ($payment['mode'] ?? null) !== 'partial'
            && ! SalesMoneyFormatter::isPositive($payment['unallocated_payment_amount'] ?? null)
            && InvoiceConfirmation::canConfirmDirectly($this->previewData ?? [])) {
            return $this->confirmPost($commands);
        }

        return $response;
    }

    public function save(bool $andPost, SalesInvoiceCommands $commands): mixed
    {
        $company = app(CompanyContext::class)->company();
        $user = auth()->user();

        if ($this->isEditing) {
            if (! $user->hasPermissionTo('sales.invoice.edit_draft')) {
                abort(403, 'Unauthorized.');
            }
        } else {
            if (! $user->hasPermissionTo('sales.invoice.create')) {
                abort(403, 'Unauthorized.');
            }
        }

        if ($andPost && ! $user->hasPermissionTo('sales.invoice.post')) {
            abort(403, 'Unauthorized to post invoices.');
        }

        if (! $this->draftConflict) {
            $this->previewError = null;
        }
        if (! $this->salesLineAmountsAreExact()) {
            $this->invalidatePreviewTotals();

            return null;
        }
        if ($this->pricesNeedReview()) {
            $this->addError('currency_code', __('sales.check_prices'));

            return null;
        }

        if ($this->currency_code === $company->base_currency_code) {
            $this->exchange_rate = '1.0000000000';
        }

        $this->validate([
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where('company_id', $company->id)],
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where('company_id', $company->id)],
            'currency_code' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'exchange_rate' => ['required', 'string', 'regex:/^\d+(\.\d{1,10})?$/'],
            'issue_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:issue_date'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_description' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['bail', 'required', 'string', 'regex:/^\d+(\.\d{1,6})?$/', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && ! BigDecimal::of($value)->isPositive()) {
                    $fail(__('commands.code_validation_failed'));
                }
            }],
            'lines.*.unit_price' => ['required', 'string', 'regex:/^\d+(\.\d{1,6})?$/'],
            'lines.*.discount_type' => ['nullable', 'string', 'in:none,fixed,percent'],
            'lines.*.discount_value' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,6})?$/'],
        ]);

        if (BigDecimal::of($this->exchange_rate)->isZero()) {
            $this->addError('exchange_rate', __('commands.code_validation_failed'));

            return null;
        }

        foreach ($this->lines as $idx => $line) {
            if (isset($line['id']) && ! empty($line['product_id']) && empty($line['product_unit_id'])) {
                $this->addError("lines.{$idx}.product_unit_id", __('sales.draft_select_unit_to_continue'));

                return null;
            }
            if (BigDecimal::of($line['quantity'])->isZero()) {
                $this->addError("lines.{$idx}.quantity", __('commands.code_validation_failed'));

                return null;
            }
        }

        if ($this->resolveAndValidateHeaderDiscountForSave($company) === null) {
            return null;
        }

        $dtoLines = [];
        foreach ($this->lines as $line) {
            $lineId = $line['id'] ?? null;
            if ($lineId !== null && isset($this->persistedLineDiscounts[$lineId])) {
                $discountType = $this->persistedLineDiscounts[$lineId]['discount_type'];
                $discountVal = $this->persistedLineDiscounts[$lineId]['discount_value'];
            } else {
                $discountType = (string) $line['discount_type'];
                $discountVal = (string) $line['discount_value'];
            }
            if ($discountType === 'percentage') {
                $discountType = 'percent';
            }
            $dtoLines[] = [
                'product_id' => ! empty($line['product_id']) ? (int) $line['product_id'] : null,
                'product_unit_id' => ! empty($line['product_unit_id']) ? (int) $line['product_unit_id'] : null,
                'item_description' => $line['item_description'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'discount_type' => $discountType !== 'none' ? $discountType : null,
                'discount_value' => $discountVal,
                'tax_rate_id' => ! empty($line['tax_rate_id']) ? (int) $line['tax_rate_id'] : null,
            ];
        }

        $payload = [
            'customer_id' => (int) $this->customer_id,
            'warehouse_id' => $this->warehouse_id ? (int) $this->warehouse_id : null,
            'currency_code' => $this->currency_code,
            'exchange_rate' => $this->exchange_rate,
            'issue_date' => $this->issue_date,
            'due_date' => $this->due_date ?: null,
            'notes' => $this->notes,
            'terms' => $this->terms,
            'document_locale' => $this->document_locale,
            'lines' => $dtoLines,
        ] + $this->headerDiscountInput();

        $currentDigest = $this->computePayloadDigest();
        $reviewOnly = ! $this->isEditing && $andPost && ! $user->hasPermissionTo('sales.invoice.edit_draft');
        $createdPreview = null;
        if ($andPost) {
            $this->recalculate();
            if (! $this->documentTotalsValid) {
                return null;
            }
        }

        try {
            if ($this->isEditing && $this->invoice !== null) {
                if ($this->lastSavedPayloadDigest !== null && $this->lastSavedPayloadDigest !== $currentDigest) {
                    $this->updateRequestKey = (string) Str::uuid();
                }
                $key = $this->updateRequestKey ?? (string) Str::uuid();
                $this->updateRequestKey = $key;

                $savedInvoice = $commands->update($this->invoice, $user, $payload, $key, $this->draftRevision ?? '');
                $this->invoice = $savedInvoice;
                $this->lastSavedPayloadDigest = $currentDigest;
                $this->sentDocumentDiscount = $this->sentDocumentDiscount || isset($payload['discount_type']);
            } else {
                if ($this->lastSavedPayloadDigest !== null && $this->lastSavedPayloadDigest !== $currentDigest) {
                    $this->createRequestKey = (string) Str::uuid();
                }
                $key = $this->createRequestKey ?? (string) Str::uuid();
                $this->createRequestKey = $key;

                $this->invoice = DB::transaction(function () use ($commands, $company, $user, $payload, $key, $reviewOnly, &$createdPreview): SalesInvoice {
                    if ($this->aiFormToken !== null && $this->aiFormKey !== null) {
                        app(AiDraftProvenance::class)->source($company, $user, $this->aiFormToken, session()->getId(), $this->aiFormKey, 'sales', $this->aiFormRevision);
                    }
                    $created = $commands->create($company, $user, $payload, $key);
                    if ($this->aiDraftSourceId !== null) {
                        app(AiDraftProvenance::class)->recordSales($company, $user, $this->aiDraftSourceId, $created, $payload, $key);
                    }

                    // A creator without draft-edit permission cannot fix tender on
                    // a saved invoice. Keep their entry editable on any payment
                    // error by obtaining the canonical review before committing.
                    if ($reviewOnly && $created->wasRecentlyCreated) {
                        $createdPreview = $this->postingReview($created, $user, $commands);
                    }

                    return $created;
                });
                $this->lastSavedPayloadDigest = $currentDigest;
                $this->sentDocumentDiscount = $this->sentDocumentDiscount || isset($payload['discount_type']);
                $this->discardAiInput();
                $this->isEditing = true;
                $this->confirmationOnly = $reviewOnly;
                $this->quickProductDocumentId = (int) $this->invoice->id;
                if (! $this->invoice->wasRecentlyCreated && ! $this->invoice->isDraft()) {
                    // A lost response can replay the create after posting or voiding.
                    // Reopen the authoritative result without submitting payment again.
                    return redirect()->route('invoices.show', $this->invoice->public_id);
                }
                if (! $this->invoice->wasRecentlyCreated && $andPost) {
                    // A replayed create can now point at someone else's edited draft.
                    throw new ConflictHttpException('Review the existing draft before confirming.');
                }
            }
            $this->draftRevision = $commands->draftRevision($this->invoice);
        } catch (ValidationException $error) {
            throw $error;
        } catch (ConflictHttpException) {
            $this->cancelPreview();
            $this->draftConflict = true;
            $this->previewError = __('sales.draft_changed_elsewhere');

            return null;
        } catch (\Throwable $e) {
            $message = $this->resolveUserErrorMessage($e);
            $this->showPreview = false;
            $this->previewError = $message;

            return null;
        }

        if (! $andPost) {
            session()->flash('success', __('sales.created_successfully'));

            return redirect()->route('invoices.show', $this->invoice->public_id);
        }

        // A review authorizes no posting until its token and revision are rechecked.
        try {
            $preview = $createdPreview ?? $this->postingReview($this->invoice, $user, $commands);
            if (($preview['draft_revision'] ?? null) !== $this->draftRevision) {
                $this->cancelPreview();
                $this->draftConflict = true;
                $this->previewError = __('sales.draft_changed_elsewhere');

                return null;
            }
            $this->previewData = $preview;
            $this->confirmationToken = $preview['confirmation_token'] ?? null;
            $this->executeKey = (string) Str::uuid();
            $this->previewDigest = $this->settlementDigest();
            $this->showPreview = true;
            if (empty($preview['blockers']) && $this->confirmationToken) {
                $this->needsFreshReview = false;
            }
        } catch (ValidationException $error) {
            throw $error;
        } catch (\Throwable $e) {
            $message = $this->resolveUserErrorMessage($e);
            $this->showPreview = false;
            $this->previewError = $message;
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function postingReview(SalesInvoice $invoice, User $user, SalesInvoiceCommands $commands): array
    {
        $choice = $this->settlementChoice((string) $invoice->grand_total_currency, $invoice->currency_code);
        $this->settlementPreview = $choice['mode'] !== 'unpaid';

        $preview = $this->settlementPreview
            ? app(ImmediateSaleCommands::class)->preview($invoice, $user, $choice)
            : $commands->preview($invoice, $user);

        // Display only. The canonical receipt excludes cash handed back.
        $preview['base_currency'] = app(CompanyContext::class)->company()->base_currency_code;
        if ($this->cashExcess === 'change' && isset($preview['settlement'])) {
            $change = app(ImmediateSettlementPreview::class)->cashExcess(
                (string) $invoice->grand_total_currency, $invoice->currency_code,
                $this->settlement, $preview['settlement']['payment_currency']
            );
            if ($change !== null) {
                $preview['cash_change'] = $change;
                $preview['cash_tendered'] = $this->settlement['amount'];
            }
        }

        return $preview;
    }

    public function confirmPost(SalesInvoiceCommands $commands): mixed
    {
        $user = auth()->user();
        if (! $user || ! $user->hasPermissionTo('sales.invoice.post')) {
            abort(403, 'Unauthorized to post invoices.');
        }

        // Dismissing a failed confirmation must never turn retry into one-step posting.
        $this->needsFreshReview = true;
        if (! $this->showPreview || ! $this->confirmationToken || ! $this->invoice) {
            $this->previewError = __('commands.preview_expired');

            return null;
        }

        // Reject stale/edited form
        $digestMatches = $this->previewDigest !== null && (
            $this->previewDigest === $this->settlementDigest()
            || ($this->legacySettlementDigest() !== null && $this->previewDigest === $this->legacySettlementDigest())
        );

        if (! $digestMatches) {
            $this->cancelPreview();
            $this->previewError = __('commands.form_changed_repreview_required');

            return null;
        }

        // Block execution if blockers exist or can_execute is false
        if (! empty($this->previewData['blockers']) || ($this->previewData['can_execute'] ?? true) === false) {
            $this->previewError = __('commands.cannot_confirm_blockers');

            return null;
        }

        try {
            $paid = $this->settlementPreview;
            $invoice = $paid
                ? app(ImmediateSaleCommands::class)->execute($this->invoice, $user, $this->confirmationToken, $this->executeKey)['invoice']
                : $commands->execute($this->invoice, $user, $this->confirmationToken, $this->executeKey);
            $this->cancelPreview();
            session()->flash('success', __($paid ? 'fin1.posted_with_payment' : 'sales.posted_successfully'));

            return redirect()->route('invoices.show', $invoice->public_id);
        } catch (\Throwable $e) {
            $message = $this->resolveUserErrorMessage($e);
            $this->cancelPreview();
            $this->previewError = $message;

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

    /** @return array{discount_type?: ?string, discount_value?: string, discount_scope?: string} */
    private function headerDiscountInput(): array
    {
        $type = $this->discount_type === 'percentage' ? 'percent' : $this->discount_type;
        $value = is_string($this->discount_value) || is_int($this->discount_value)
            ? trim((string) $this->discount_value)
            : '';
        if ($this->discount_scope !== 'document') {
            return [];
        }
        if ($type !== 'none' && $value !== '' && ! preg_match('/^0+(?:\.0+)?$/D', $value)) {
            return ['discount_type' => $type, 'discount_value' => $value, 'discount_scope' => 'document'];
        }

        return $this->sentDocumentDiscount
            ? ['discount_type' => null, 'discount_value' => '0', 'discount_scope' => 'document']
            : [];
    }

    public function computePayloadDigest(): string
    {
        return $this->payloadDigest($this->headerDiscountInput());
    }

    public function computeLegacyPayloadDigest(): ?string
    {
        return $this->headerDiscountInput() === [] ? $this->payloadDigest([]) : null;
    }

    /** @param array<string, string|null> $discount */
    private function payloadDigest(array $discount): string
    {
        $normalizedLines = [];
        foreach ($this->lines as $line) {
            $discountType = (string) $line['discount_type'];
            if ($discountType === 'percentage') {
                $discountType = 'percent';
            }
            $normalizedLines[] = [
                'product_id' => ! empty($line['product_id']) ? (int) $line['product_id'] : null,
                'product_unit_id' => ! empty($line['product_unit_id']) ? (int) $line['product_unit_id'] : null,
                'item_description' => trim((string) $line['item_description']),
                'quantity' => trim((string) $line['quantity']),
                'unit_price' => trim((string) $line['unit_price']),
                'discount_type' => $discountType !== 'none' ? $discountType : null,
                'discount_value' => trim((string) $line['discount_value']),
                'tax_rate_id' => ! empty($line['tax_rate_id']) ? (int) $line['tax_rate_id'] : null,
            ];
        }

        $normalized = [
            'customer_id' => (int) $this->customer_id,
            'warehouse_id' => $this->warehouse_id ? (int) $this->warehouse_id : null,
            'currency_code' => strtoupper(trim($this->currency_code)),
            'exchange_rate' => trim($this->exchange_rate),
            'issue_date' => trim($this->issue_date),
            'due_date' => $this->due_date ? trim($this->due_date) : null,
            'notes' => $this->notes !== null ? trim($this->notes) : null,
            'terms' => $this->terms !== null ? trim($this->terms) : null,
            'document_locale' => $this->document_locale,
        ] + $discount + ['lines' => $normalizedLines];

        return hash('sha256', json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function render(CompanyContext $context): View
    {
        $this->ensureLineIdentities();
        abort_unless(auth()->check() && $context->hasCompany() && $context->companyId() === $this->pageCompanyId, 403);
        $user = auth()->user();
        try {
            if ($this->confirmationOnly) {
                app(SalesActorGuard::class)->authorizeReadOnly($this->pageCompanyId, $user, [
                    'sales.invoice.view', 'sales.invoice.create', 'sales.invoice.post',
                    ...($this->settlementPreview ? ['money.receipt.create', 'money.receipt.allocate'] : []),
                ]);
                abort_unless($this->invoice !== null && (int) $this->invoice->company_id === $this->pageCompanyId, 403);

                return view('livewire.pages.sales.saved-invoice-review');
            }
            $company = app(SalesActorGuard::class)->authorizeReadOnly(
                $this->pageCompanyId,
                $user,
                $this->isEditing ? 'sales.invoice.edit_draft' : 'sales.invoice.create'
            );
        } catch (AuthorizationException) {
            abort(403, 'Unauthorized.');
        }

        $canChangePrice = $user->hasPermissionTo('sales.invoice.change_price');
        $canChangeDiscount = $user->hasPermissionTo('sales.invoice.change_discount');
        $canPost = $user->hasPermissionTo('sales.invoice.post');
        $canReceive = $canPost && $user->hasPermissionTo('money.receipt.create') && $user->hasPermissionTo('money.receipt.allocate');
        $settlementAccounts = $canReceive && ($this->settlement['mode'] ?? 'unpaid') !== 'unpaid'
            ? app(EligibleMoneyAccounts::class)->query(
                (int) $company->id,
                ($this->settlement['payment_method'] ?? null) === 'bank_transfer' ? 'bank' : 'cash'
            )->get()
            : collect();
        $selectedCustomer = $this->customer_id
            ? Customer::where('company_id', $company->id)->where('status', 'active')->find($this->customer_id)
            : null;
        $currencies = $company->currencies()->where('enabled', true)->get();
        $warehouses = Warehouse::where('company_id', $company->id)->where('active', true)->get();
        $selectedProductIds = collect($this->lines)->pluck('product_id')->filter()->unique()->values()->all();
        $selectedProducts = $selectedProductIds !== []
            ? Product::with('productUnits.unit')->where('company_id', $company->id)
                ->whereIn('id', $selectedProductIds)->get()->keyBy('id')
            : collect();
        abort_unless($selectedProducts->count() === count($selectedProductIds), 404);
        $lastCustomerPrices = $this->customer_id !== null && count($selectedProductIds) <= 100
            && app(ReportingGuard::class)->allows($company, ['reports.sales.view', 'sales.invoice.view'], $user)
            ? app(CustomerLastPriceQuery::class)->execute($company, $user, $this->customer_id, array_map('intval', $selectedProductIds)) : [];
        $taxes = TaxRate::where('company_id', $company->id)->where('active', true)->get();
        $creditLimitWarning = false;
        if ($selectedCustomer !== null && preg_match('/\A\d+(\.\d+)?\z/', $this->exchange_rate)) {
            $projectedBase = BigDecimal::of($this->previewGrandTotal)->multipliedBy($this->exchange_rate);
            $creditLimitWarning = app(CustomerCreditLimitQuery::class)->exceeds($selectedCustomer, $projectedBase);
        }

        return view('livewire.pages.sales.invoice-form', [
            // Leave the keyed backing row intact. Never filter or reindex a draft for display.
            'hideStarter' => ! $this->isEditing && $this->aiFormToken === null
                && count($this->lines) === 1 && $this->firstTrulyEmptyLineIndex($this->lines) === 0
                && ($this->lines[0]['row_key'] ?? null) !== $this->descriptionRowKey
                && $this->lines[0]['quantity'] === '1' && $this->lines[0]['unit_price'] === '0.00'
                && $this->lines[0]['discount_value'] === '0' && empty($this->lines[0]['product_unit_id'])
                && ! $this->getErrorBag()->has('lines.0.*'),
            'baseCurrencyCode' => $company->base_currency_code,
            'selectedCustomer' => $selectedCustomer,
            'currencies' => $currencies,
            'warehouses' => $warehouses,
            'selectedProducts' => $selectedProducts,
            'draftLinesNeedingUnit' => array_filter($this->lines, $this->needsDraftUnitRecovery(...)),
            'taxes' => $taxes,
            'canChangePrice' => $canChangePrice,
            'canChangeDiscount' => $canChangeDiscount,
            'canPost' => $canPost,
            'canReceive' => $canReceive,
            'canReceiveCheck' => $canReceive && $user->hasPermissionTo('money.check.incoming.manage'),
            'settlementAccounts' => $settlementAccounts,
            'canManageCustomers' => $user->hasPermissionTo('customers.manage'),
            'lastCustomerPrices' => $lastCustomerPrices,
            'creditLimitWarning' => $creditLimitWarning,
        ]);
    }
}
