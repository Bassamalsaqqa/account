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
use App\Exceptions\NoActiveCompanyException;
use App\Livewire\Concerns\AdjustsDocumentQuantity;
use App\Livewire\Concerns\AiUnsavedForm;
use App\Livewire\Concerns\CameraBarcodeScan;
use App\Livewire\Concerns\FindsEmptyDocumentLine;
use App\Livewire\Concerns\HandlesDocumentLineIdentity;
use App\Livewire\Concerns\HandlesSearchableSelectors;
use App\Livewire\Concerns\QuickPartyCreate;
use App\Livewire\Concerns\QuickProductCreate;
use App\Livewire\Concerns\ValidatesSalesHeaderDiscount;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Models\SalesInvoice;
use App\Models\TaxRate;
use App\Models\Warehouse;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Money\EligibleMoneyAccounts;
use App\Services\Sales\ImmediateSettlementPreview;
use App\Services\Sales\SalesActorGuard;
use App\Services\Sales\SalesProductSelection;
use App\Services\Search\ArabicSearchNormalizer;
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
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[Layout('layouts.app')]
class InvoiceForm extends Component
{
    use AdjustsDocumentQuantity;
    use AiUnsavedForm;
    use CameraBarcodeScan;
    use FindsEmptyDocumentLine;
    use HandlesDocumentLineIdentity;
    use HandlesSearchableSelectors;
    use QuickPartyCreate;
    use QuickProductCreate;
    use ValidatesSalesHeaderDiscount;

    protected function onPreviewTotalsInvalidated(): void
    {
        $this->recalculateSettlementPreview();
    }

    protected function salesDiscountDocumentCurrencyMinorUnits(): ?int
    {
        return $this->invoice !== null && $this->invoice->currency_code === $this->currency_code
            ? $this->invoice->resolvedCurrencyMinorUnits()
            : null;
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

    public bool $isEditing = false;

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

    public string $customerSearch = '';

    public string $productSearch = '';

    #[Locked]
    public int $pageCompanyId;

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

    /** @var array<string, mixed> */
    public array $settlement = ['mode' => 'unpaid', 'payment_method' => 'cash', 'money_account_id' => '',
        'amount' => '', 'exchange_rate' => '', 'invoice_amount' => '', 'payment_currency_amount' => '',
        'payment_date' => '', 'currency_code' => '', 'check_number' => '', 'bank_name' => '', 'drawer' => '', 'due_date' => ''];

    #[Locked]
    public bool $settlementPreview = false;

    #[Locked]
    public ?string $prospectiveRemainingBalance = null;

    #[Locked]
    public ?string $prospectiveRemainingExact = null;

    #[Locked]
    public ?string $prospectiveBalanceError = null;

    public function mount(CompanyContext $context, ?string $publicId = null, ?int $customer_id = null): void
    {
        $customer_id ??= request()->integer('customer_id') ?: null;
        $company = $context->company();
        $this->pageCompanyId = (int) $company->id;
        $user = auth()->user();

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

            $this->quickProductDocumentId = (int) $this->invoice->id;
            $this->isEditing = true;
            $this->customer_id = $this->invoice->customer_id;
            $this->warehouse_id = $this->invoice->warehouse_id;
            $this->currency_code = $this->invoice->currency_code;
            $this->exchange_rate = (string) $this->invoice->exchange_rate;
            $this->issue_date = $this->invoice->issue_date->toDateString();
            $this->due_date = $this->invoice->due_date ? $this->invoice->due_date->toDateString() : Carbon::now($company->timezone)->addDays(30)->toDateString();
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
                    'quantity' => (string) $line->quantity,
                    'unit_price' => (string) $line->unit_price,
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
            if ($this->customer_id !== null && $this->aiFormToken === null) {
                $this->updatedCustomerId();
            }
        }
        $this->updatedWarehouseId();
        $this->syncSettlementDefaults();
        $this->ensureLineIdentities();
        $this->recalculate();
    }

    public function hydrate(): void
    {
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
        if ($this->showPreview && ! in_array($property, ['showPreview', 'confirmationToken', 'executeKey', 'previewDigest', 'previewData', 'previewError', 'productSearch'], true)) {
            $this->cancelPreview();
        }

        if ($property !== null && str_starts_with($property, 'settlement.')) {
            $this->syncSettlementDefaults($property);
            $this->recalculateSettlementPreview();
        }
    }

    public function updatedCustomerId(): void
    {
        if ($this->customer_id !== null) {
            $customer = Customer::where('company_id', app(CompanyContext::class)->companyId())->find($this->customer_id);
            if ($customer !== null) {
                $previousCurrency = $this->currency_code;
                $newCurrency = $customer->default_currency_code ?? app(CompanyContext::class)->company()->base_currency_code;
                if ($newCurrency !== $previousCurrency && $this->discount_scope === 'line'
                    && collect($this->persistedLineDiscounts)->contains(fn ($discount) => ! BigDecimal::of((string) $discount['discount_value'])->isZero())) {
                    $this->addError('currency_code', __('sales.currency_change_legacy_discount'));
                } else {
                    $this->currency_code = $newCurrency;
                    if ($newCurrency !== $previousCurrency && $this->discount_type === 'fixed') {
                        $this->discount_value = '0';
                    }
                    $this->previousCurrencyCode = $this->currency_code;
                    $company = app(CompanyContext::class)->company();
                    if ($this->currency_code === $company->base_currency_code) {
                        $this->exchange_rate = '1.0000000000';
                    } elseif ($previousCurrency !== $this->currency_code) {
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
        if ($changed && $this->discount_scope === 'line'
            && collect($this->persistedLineDiscounts)->contains(fn ($discount) => ! BigDecimal::of((string) $discount['discount_value'])->isZero())) {
            $this->currency_code = $this->previousCurrencyCode;
            $this->recalculate();
            $this->addError('currency_code', __('sales.currency_change_legacy_discount'));

            return;
        }

        if ($changed && $this->discount_type === 'fixed') {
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

        $company = Company::where('id', $this->pageCompanyId)->firstOrFail();

        // 1. Try exact barcode
        $barcode = ProductBarcode::with(['product.productUnits', 'unit'])
            ->where('company_id', $company->id)
            ->whereHas('product', fn ($q) => $q->where('company_id', $company->id)->where('active', true))
            ->where('barcode', $term)
            ->first();

        $product = null;
        $productUnit = null;

        if ($barcode !== null) {
            $product = $barcode->product;
            if ($barcode->unit_id !== null) {
                $productUnit = ProductUnit::where('company_id', $company->id)
                    ->where('product_id', $product->id)
                    ->where('unit_id', $barcode->unit_id)
                    ->where('active', true)
                    ->whereHas('unit', fn ($u) => $u->where('company_id', $company->id)->where('active', true))
                    ->first();

                // Reject missing, inactive or foreign unit rather than fallback!
                if ($productUnit === null) {
                    $this->addError('barcodeSearch', __('workflow.barcode_unit_mismatch'));

                    return;
                }
            } else {
                $productUnit = null;
            }
        } else {
            // 2. Try SKU exact match
            $product = Product::with('productUnits')
                ->where('company_id', $company->id)
                ->where('active', true)
                ->where('sku', $term)
                ->first();

            if ($product !== null) {
                $productUnit = null;
            }
        }

        if ($product === null) {
            $this->addError('barcodeSearch', __('workflow.product_not_found'));

            return;
        }

        // Canonical product selection BEFORE matching existing row to resolve concrete effective product_unit_id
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

        $selectedUnitId = (int) $selected['product_unit_id'];
        $selectedPrice = (string) $selected['unit_price'];
        $selectedDescription = (string) $selected['item_description'];

        // Preserve lot/line data; safest append or fill truly empty row, do not silently merge differing unit/lot/cost/price/discount/tax/description lines.
        $existingIndex = null;
        foreach ($this->lines as $idx => $line) {
            $linePid = ! empty($line['product_id']) ? (int) $line['product_id'] : null;
            $lineUnitId = ! empty($line['product_unit_id']) ? (int) $line['product_unit_id'] : null;
            $linePrice = (string) ($line['unit_price']);
            $lineDesc = (string) ($line['item_description']);
            $discountType = $line['discount_type'];
            $taxRateId = $line['tax_rate_id'] ?? null;

            if ($linePid === (int) $product->id
                && $lineUnitId === $selectedUnitId
                && $linePrice === $selectedPrice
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
                && $this->firstTrulyEmptyLineIndex($this->lines, 'unit_price') === 0;

            $newLine = [
                'row_key' => $isTrulyEmptyFirstRow ? $this->lineRowKey(0) : $this->newUiIdentityKey(),
                'product_id' => (int) $product->id,
                'product_unit_id' => $selectedUnitId,
                'item_description' => $selectedDescription,
                'quantity' => '1',
                'unit_price' => $selectedPrice,
                'discount_type' => 'none',
                'discount_value' => '0',
                'tax_rate_id' => null,
                'available_quantity' => $selected['available_quantity'] ?? null,
                'subtotal' => '0.00',
                'discount_amount' => '0.00',
                'tax_amount' => '0.00',
                'line_total' => '0.00',
            ];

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
        $rowKey = $emptyIndex !== null
            ? $this->lineRowKey($emptyIndex)
            : $this->newUiIdentityKey();

        $newLine = [
            'row_key' => $rowKey,
            'product_id' => (int) $product->id,
            'product_unit_id' => (int) $selected['product_unit_id'],
            'item_description' => (string) $selected['item_description'],
            'quantity' => '1',
            'unit_price' => (string) $selected['unit_price'],
            'discount_type' => 'none',
            'discount_value' => '0',
            'tax_rate_id' => null,
            'available_quantity' => $selected['available_quantity'] ?? null,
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

        $this->resetErrorBag('quickProduct');
        $this->recalculate();

        return true;
    }

    public function addLine(): void
    {
        if ($this->showPreview) {
            $this->cancelPreview();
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

        if (! $product) {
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

        $availability = app(SalesProductSelection::class)->availableQuantities($selections, $this->exchange_rate, $this->warehouse_id);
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
        foreach ($this->lines as $index => $line) {
            foreach (['quantity', 'unit_price'] as $field) {
                if (! is_string($line[$field]) || preg_match('/^\d{1,14}(?:\.\d{1,6})?$/D', $line[$field]) !== 1) {
                    $this->addError("lines.{$index}.{$field}", __('commands.exact_string_required'));

                    return;
                }
            }
            if (! is_string($line['discount_value']) || preg_match('/^\d{1,14}(?:\.\d{1,6})?$/D', $line['discount_value']) !== 1) {
                $this->addError("lines.{$index}.discount_value", __('commands.exact_string_required'));

                return;
            }
        }
        $lineCalculator = app(SalesLineCalculator::class);
        $totalsCalculator = app(SalesDocumentTotalsCalculator::class);

        try {
            $document = $this->invoice;
            $minorUnits = $document !== null && $document->currency_code === $this->currency_code
                ? $document->resolvedCurrencyMinorUnits()
                : app(CurrencyMinorUnitsResolver::class)->resolveForCompany($company, $this->currency_code);
            $this->currency_minor_units = $minorUnits;
        } catch (\InvalidArgumentException) {
            $this->currency_minor_units = null;
            $this->addError('currency_code', __('commands.code_validation_failed'));

            return;
        }
        $baseMinorUnits = app(CurrencyMinorUnitsResolver::class)->resolve($company->base_currency_code);
        $fx = BigDecimal::of($this->exchange_rate ?: '1.0');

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

        if (($this->settlement['mode'] ?? 'unpaid') === 'full') {
            $paymentCurrency = $this->settlementPaymentCurrency();
            if ($paymentCurrency === $this->currency_code && $this->settlement['amount'] === $oldGrandTotal) {
                $this->settlement['amount'] = $this->previewGrandTotal;
            }
        }

        $this->recalculateSettlementPreview();
    }

    public function saveAndConfirm(SalesInvoiceCommands $commands): mixed
    {
        if ($this->showQuickCustomerModal || $this->showQuickProductModal) {
            return null;
        }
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
        if ($this->showPreview && InvoiceConfirmation::canConfirmDirectly($this->previewData ?? [])) {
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

        // Strict exact-string validation for economic values to reject raw floats/scientific notation
        foreach ($this->lines as $idx => $line) {
            if (! is_string($line['quantity'])) {
                $this->addError("lines.{$idx}.quantity", __('commands.exact_string_required'));

                return null;
            }
            if (! is_string($line['unit_price'])) {
                $this->addError("lines.{$idx}.unit_price", __('commands.exact_string_required'));

                return null;
            }
            if (! is_string($line['discount_value'])) {
                $this->addError("lines.{$idx}.discount_value", __('commands.exact_string_required'));

                return null;
            }
        }

        if ($this->currency_code === $company->base_currency_code) {
            $this->exchange_rate = '1.0000000000';
        }

        $this->validate([
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where('company_id', $company->id)],
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where('company_id', $company->id)],
            'currency_code' => ['required', 'string', 'size:3'],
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

        try {
            if ($this->isEditing && $this->invoice !== null) {
                if ($this->lastSavedPayloadDigest !== null && $this->lastSavedPayloadDigest !== $currentDigest) {
                    $this->updateRequestKey = (string) Str::uuid();
                }
                $key = $this->updateRequestKey ?? (string) Str::uuid();
                $this->updateRequestKey = $key;

                $savedInvoice = $commands->update($this->invoice, $user, $payload, $key);
                $this->invoice = $savedInvoice;
                $this->lastSavedPayloadDigest = $currentDigest;
                $this->sentDocumentDiscount = $this->sentDocumentDiscount || isset($payload['discount_type']);
            } else {
                if ($this->lastSavedPayloadDigest !== null && $this->lastSavedPayloadDigest !== $currentDigest) {
                    $this->createRequestKey = (string) Str::uuid();
                }
                $key = $this->createRequestKey ?? (string) Str::uuid();
                $this->createRequestKey = $key;

                $this->invoice = DB::transaction(function () use ($commands, $company, $user, $payload, $key): SalesInvoice {
                    if ($this->aiFormToken !== null && $this->aiFormKey !== null) {
                        app(AiDraftProvenance::class)->source($company, $user, $this->aiFormToken, session()->getId(), $this->aiFormKey, 'sales', $this->aiFormRevision);
                    }
                    $created = $commands->create($company, $user, $payload, $key);
                    if ($this->aiDraftSourceId !== null) {
                        app(AiDraftProvenance::class)->recordSales($company, $user, $this->aiDraftSourceId, $created, $payload, $key);
                    }

                    return $created;
                });
                $this->lastSavedPayloadDigest = $currentDigest;
                $this->sentDocumentDiscount = $this->sentDocumentDiscount || isset($payload['discount_type']);
                $this->discardAiInput();
                $this->isEditing = true;
            }
        } catch (\Throwable $e) {
            if ($e instanceof AuthorizationException || $e instanceof NoActiveCompanyException || ($e instanceof HttpException && $e->getStatusCode() === 403)) {
                throw $e;
            }
            $this->showPreview = false;
            $this->previewError = $this->resolveUserErrorMessage($e);

            return null;
        }

        if (! $andPost) {
            session()->flash('success', __('sales.created_successfully'));

            return redirect()->route('invoices.show', $this->invoice->public_id);
        }

        // save(true) creates authenticated server preview, displays reviewed panel, posts NO history.
        $this->previewError = null;
        $this->recalculate();
        $choice = $this->settlementChoice();

        try {
            $this->settlementPreview = $choice['mode'] !== 'unpaid';
            $preview = $this->settlementPreview
                ? app(ImmediateSaleCommands::class)->preview($this->invoice, $user, $choice)
                : $commands->preview($this->invoice, $user);
            $this->previewData = $preview;
            $this->confirmationToken = $preview['confirmation_token'] ?? null;
            $this->executeKey = (string) Str::uuid();
            $this->previewDigest = $this->settlementDigest();
            $this->showPreview = true;
        } catch (\Throwable $e) {
            if ($e instanceof AuthorizationException || $e instanceof NoActiveCompanyException || ($e instanceof HttpException && $e->getStatusCode() === 403)) {
                throw $e;
            }
            $this->showPreview = false;
            $this->previewError = $this->resolveUserErrorMessage($e);
        }

        return null;
    }

    public function confirmPost(SalesInvoiceCommands $commands): mixed
    {
        $user = auth()->user();
        if (! $user || ! $user->hasPermissionTo('sales.invoice.post')) {
            abort(403, 'Unauthorized to post invoices.');
        }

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

    private function recalculateSettlementPreview(): void
    {
        if (! $this->documentTotalsValid || ($this->settlement['mode'] ?? 'unpaid') !== 'partial') {
            $this->prospectiveRemainingBalance = null;
            $this->prospectiveRemainingExact = null;
            $this->prospectiveBalanceError = null;

            return;
        }

        $company = app(CompanyContext::class)->company();
        $paymentCurrency = $this->settlementPaymentCurrency();
        $preview = app(ImmediateSettlementPreview::class)->calculate(
            grandTotal: $this->previewGrandTotal,
            documentCurrency: $this->currency_code ?: $company->base_currency_code,
            settlement: $this->settlement,
            paymentCurrency: $paymentCurrency,
            baseCurrency: $company->base_currency_code,
        );

        $this->prospectiveRemainingBalance = $preview['remaining_balance'];
        $this->prospectiveRemainingExact = $preview['remaining_exact'];
        $this->prospectiveBalanceError = $preview['error'];

        if ($preview['error'] !== null && $preview['error_field'] !== null) {
            $this->addError('settlement.'.$preview['error_field'], $preview['error']);
        } else {
            $this->resetErrorBag(['settlement.amount', 'settlement.invoice_amount', 'settlement.payment_currency_amount', 'settlement.exchange_rate']);
        }
    }

    #[Locked]
    public ?int $defaultSettlementAccountId = null;

    #[Locked]
    public string $previousSettlementCurrency = '';

    public function settlementPaymentCurrency(): string
    {
        $company = app(CompanyContext::class)->company();
        if (($this->settlement['payment_method'] ?? null) === 'check') {
            return ! empty($this->settlement['currency_code'])
                ? $this->settlement['currency_code']
                : ($this->currency_code ?: $company->base_currency_code);
        }

        $accountId = $this->settlement['money_account_id'] ?? null;
        if (! empty($accountId)) {
            $account = app(EligibleMoneyAccounts::class)->query($this->pageCompanyId)->find($accountId);
            if ($account !== null && ! empty($account->currency_code)) {
                return $account->currency_code;
            }
        }

        return $this->currency_code ?: $company->base_currency_code;
    }

    private function syncSettlementDefaults(?string $changedProperty = null): void
    {
        foreach (['sales.invoice.post', 'money.receipt.create', 'money.receipt.allocate'] as $permission) {
            if (! auth()->user()->hasPermissionTo($permission)) {
                return;
            }
        }
        $company = app(CompanyContext::class)->company();
        $initial = $this->previousSettlementCurrency === '';
        if ($initial) {
            $this->settlement['payment_date'] = Carbon::now($company->timezone)->toDateString();
            $this->settlement['due_date'] = $this->settlement['payment_date'];
        }
        $preferredCurrency = $this->currency_code ?: $company->base_currency_code;
        $method = $this->settlement['payment_method'] ?? 'cash';
        if ($method === 'check') {
            $this->settlement['money_account_id'] = '';
            if ($initial || $changedProperty === 'settlement.payment_method' || $changedProperty === 'currency_code') {
                $this->settlement['currency_code'] = $preferredCurrency;
            }
        } else {
            $automatic = (int) ($this->settlement['money_account_id'] ?? 0) === ($this->defaultSettlementAccountId ?? 0);
            if ($initial || $changedProperty === 'settlement.payment_method' || ($changedProperty === 'currency_code' && $automatic)) {
                $account = app(EligibleMoneyAccounts::class)->query($this->pageCompanyId, $method === 'bank_transfer' ? 'bank' : 'cash')
                    ->reorder()->orderByRaw('currency_code = ? desc', [$preferredCurrency])
                    ->orderByRaw('currency_code = ? desc', [$company->base_currency_code])
                    ->orderBy('sort_order')->orderBy('id')->first();
                $this->settlement['money_account_id'] = $account === null ? '' : (string) $account->id;
                $this->defaultSettlementAccountId = $account?->id;
            } elseif ($changedProperty === 'settlement.money_account_id') {
                $this->defaultSettlementAccountId = null;
            }
        }
        $currency = $this->settlementPaymentCurrency();
        if ($changedProperty === 'currency_code') {
            $this->settlement['invoice_amount'] = '';
            $this->settlement['payment_currency_amount'] = '';
        }
        if ($changedProperty === 'settlement.mode' && ($this->settlement['mode'] ?? null) === 'partial' && $this->settlement['amount'] === $this->previewGrandTotal) {
            $this->settlement['amount'] = '';
        }
        if ($currency === $company->base_currency_code) {
            $this->settlement['exchange_rate'] = '1.0000000000';
        } elseif ($currency !== $this->previousSettlementCurrency) {
            $this->settlement['exchange_rate'] = '';
        }
        if (! $initial && $currency !== $this->previousSettlementCurrency) {
            // Never reinterpret a previously entered amount in another currency.
            $this->settlement['amount'] = '';
            $this->settlement['invoice_amount'] = '';
            $this->settlement['payment_currency_amount'] = '';
        }
        if ($currency === $this->currency_code) {
            $this->settlement['payment_currency_amount'] = '';
            if (($this->settlement['mode'] ?? 'unpaid') === 'full' && $this->settlement['amount'] === '' && ($initial || in_array($changedProperty, ['currency_code', 'settlement.mode', 'settlement.payment_method'], true) || ($changedProperty === 'settlement.money_account_id' && $this->settlement['money_account_id'] !== ''))) {
                $this->settlement['amount'] = $this->previewGrandTotal;
            }
        }
        $this->previousSettlementCurrency = $currency;
    }

    private function settlementDigest(): string
    {
        return hash('sha256', $this->computePayloadDigest().'|'.json_encode($this->settlement, JSON_THROW_ON_ERROR));
    }

    /** Normalize UI references only; monetary strings are validated by the canonical command.
     * @return array<string, mixed>
     */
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
            'settlement.payment_date' => ['required', 'string', 'date'],
            'settlement.amount' => ['required', 'string', 'regex:/^\d+(\.\d{1,6})?$/'],
            'settlement.exchange_rate' => ['required', 'string', 'regex:/^\d+(\.\d{1,10})?$/'],
        ];

        if ($this->settlement['mode'] === 'partial' && $paymentCurrency === $this->currency_code) {
            $this->settlement['invoice_amount'] = $this->settlement['amount'];
        }
        if ($this->settlement['mode'] === 'partial') {
            $rules['settlement.invoice_amount'] = ['required', 'string', 'regex:/^\d+(\.\d{1,6})?$/'];
        }

        $isCrossCurrency = $paymentCurrency !== $this->currency_code;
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
        } else {
            $rules['settlement.money_account_id'] = ['required', 'integer', 'min:1'];
        }

        $this->validate($rules, [], collect(array_keys($rules))->mapWithKeys(fn ($key) => [$key => __('fin1.'.str_replace('settlement.', '', $key))])->all());

        $choice = array_intersect_key($this->settlement, array_flip(['mode', 'payment_method', 'amount', 'exchange_rate']));
        $choice['payment_date'] = ($this->settlement['payment_date'] ?? '') ?: Carbon::now($company->timezone)->toDateString();
        if ($this->settlement['mode'] === 'partial') {
            $choice['invoice_amount'] = $this->settlement['invoice_amount'];
        }
        if ($isCrossCurrency && ($this->settlement['payment_currency_amount'] ?? '') !== '') {
            $choice['payment_currency_amount'] = $this->settlement['payment_currency_amount'];
        }
        if ($check) {
            $choice += array_intersect_key($this->settlement, array_flip(['currency_code', 'check_number', 'bank_name', 'drawer', 'due_date']));
        } else {
            $choice['money_account_id'] = (int) $this->settlement['money_account_id'];
        }

        return $choice;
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

    public function legacySettlementDigest(): ?string
    {
        $legacyPayload = $this->computeLegacyPayloadDigest();
        if ($legacyPayload === null) {
            return null;
        }

        return hash('sha256', $legacyPayload.'|'.json_encode($this->settlement, JSON_THROW_ON_ERROR));
    }

    protected function resolveUserErrorMessage(\Throwable $e): string
    {
        if ($e instanceof AuthorizationException
            || $e instanceof NoActiveCompanyException
            || ($e instanceof HttpException && $e->getStatusCode() === 403)) {
            throw $e;
        }

        if ($e instanceof \InvalidArgumentException) {
            $msg = strtolower($e->getMessage());
            if (str_contains($msg, 'token') || str_contains($msg, 'expired') || str_contains($msg, 'stale')) {
                return __('commands.preview_expired');
            }
            if (str_contains($msg, 'warehouse')) {
                return __('commands.code_warehouse_inactive');
            }
            if (str_contains($msg, 'customer')) {
                return __('commands.code_customer_inactive');
            }
            if (str_contains($msg, 'stock') || str_contains($msg, 'insufficient')) {
                return __('commands.code_insufficient_stock');
            }

            return __('commands.code_validation_failed');
        }

        if ($e instanceof ConflictHttpException
            || $e->getCode() === 409
            || ($e instanceof HttpException && $e->getStatusCode() === 409)) {
            return __('commands.conflict_error');
        }

        return __('commands.generic_error');
    }

    public function render(CompanyContext $context): View
    {
        $this->ensureLineIdentities();
        abort_unless(auth()->check() && $context->hasCompany() && $context->companyId() === $this->pageCompanyId, 403);
        $user = auth()->user();
        try {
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
        $cTerm = mb_substr(trim($this->customerSearch), 0, 100);
        if ($cTerm !== '') {
            $customersQuery = Customer::where('company_id', $company->id)->where('status', 'active');
            ArabicSearchNormalizer::applySearchTerms(
                $customersQuery,
                $cTerm,
                ['name_ar', 'name_en', 'business_name_ar', 'business_name_en', 'code', 'phone'],
                ['name_ar', 'business_name_ar']
            );
            $matchingCustomers = $customersQuery->orderByRaw('COALESCE(NULLIF(name_ar, ""), name_en) ASC')->limit(50)->get();
        } else {
            $matchingCustomers = collect();
        }
        if ($this->customer_id) {
            $selectedCustomer = Customer::where('company_id', $company->id)
                ->where('id', $this->customer_id)
                ->where('status', 'active')
                ->first();
            $customers = $selectedCustomer !== null ? $matchingCustomers->push($selectedCustomer)->unique('id') : $matchingCustomers;
        } else {
            $customers = $matchingCustomers;
        }
        $currencies = $company->currencies()->where('enabled', true)->get();
        $warehouses = Warehouse::where('company_id', $company->id)->where('active', true)->get();
        $term = mb_substr(trim($this->productSearch), 0, 160);
        $selectedProductIds = collect($this->lines)->pluck('product_id')->filter()->unique()->values()->all();
        $selectedProducts = $selectedProductIds !== []
            ? Product::with(['productUnits.unit', 'baseUnit'])->where('company_id', $company->id)
                ->whereIn('id', $selectedProductIds)->get()
            : collect();
        abort_unless($selectedProducts->count() === count($selectedProductIds), 404);
        $matchingProducts = collect();
        if ($term !== '') {
            $productsQuery = Product::where('company_id', $company->id)->where('active', true);
            ArabicSearchNormalizer::applySearchTerms(
                $productsQuery,
                $term,
                ['name_ar', 'name_en', 'sku'],
                ['name_ar'],
                fn ($q) => $q->orWhereHas('barcodes', fn ($barcodes) => $barcodes->where('company_id', $company->id)->where('barcode', $term))
            );
            $matchingProducts = $productsQuery->orderByRaw('COALESCE(name_ar, name_en) ASC')->orderBy('id')->limit(50)->get();
        }
        $products = $matchingProducts->merge($selectedProducts)->unique('id');
        $lastCustomerPrices = $this->customer_id !== null && count($selectedProductIds) <= 100
            && app(ReportingGuard::class)->allows($company, ['reports.sales.view', 'sales.invoice.view'], $user)
            ? app(CustomerLastPriceQuery::class)->execute($company, $user, $this->customer_id, array_map('intval', $selectedProductIds)) : [];
        $taxes = TaxRate::where('company_id', $company->id)->where('active', true)->get();
        $selectedCustomer = $customers->firstWhere('id', $this->customer_id);
        $creditLimitWarning = false;
        if ($selectedCustomer !== null && preg_match('/\A\d+(\.\d+)?\z/', $this->exchange_rate)) {
            $projectedBase = BigDecimal::of($this->previewGrandTotal)->multipliedBy($this->exchange_rate);
            $creditLimitWarning = app(CustomerCreditLimitQuery::class)->exceeds($selectedCustomer, $projectedBase);
        }

        return view('livewire.pages.sales.invoice-form', [
            'baseCurrencyCode' => $company->base_currency_code,
            'customers' => $customers,
            'currencies' => $currencies,
            'warehouses' => $warehouses,
            'products' => $products,
            'draftLinesNeedingUnit' => array_filter($this->lines, $this->needsDraftUnitRecovery(...)),
            'productMatchCount' => $matchingProducts->count(),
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
