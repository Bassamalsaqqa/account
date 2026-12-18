<?php

declare(strict_types=1);

namespace App\Actions\Sales;

use App\Domain\Inventory\Exceptions\InvalidInventoryMovementException;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\ValueObjects\Quantity;
use App\Models\Company;
use App\Models\CompanyMobileSetting;
use App\Models\Customer;
use App\Models\InventoryBalance;
use App\Models\MobileDevice;
use App\Models\MoneyAccount;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Support\Mobile\Contract\Revision3\OnlineSaleIntentProfile;
use App\Support\Mobile\Contract\Revision3\PaymentSettlementValidator;
use App\Support\Mobile\Offline\OfflineSaleConflict;
use App\Support\Mobile\Offline\OfflineSaleEvent;
use App\Support\Mobile\Receipt\CompositeFinancialExecutionScope;
use App\Support\Mobile\Receipt\Exceptions\IllegalStateException;
use App\Support\Mobile\Receipt\Exceptions\OnlineSaleBusinessRejectionException;
use App\Support\Mobile\Receipt\Exceptions\SecurityException;
use App\Support\Mobile\Receipt\MobileEventReceiptManager;
use App\Support\Mobile\Receipt\NativeFinancialExecutionCapability;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

/**
 * Inseparable canonical action executing an immediate online cash sale on Mobile V2.
 *
 * Atomically binds:
 * - Leg 1: Sales invoice draft creation with lines
 * - Leg 2: Invoice numbering reservation and posting (FEFO lot allocation + GL entries)
 * - Leg 3: Customer payment creation, numbering, and 100% allocation to the invoice
 *
 * Inseparable security invariant:
 * - Requires a valid, unconsumed NativeFinancialExecutionCapability as a mandatory argument.
 * - Single-use consumption is enforced immediately on admission.
 * - Requires root transaction level (DB::transactionLevel() === 1).
 * - Enforces fresh role definition and permission verification under database row locks.
 * - Enforces canonical currency and ascending entity lock ordering.
 * - Enforces strict stock (no negative inventory).
 */
final class ExecuteImmediateOnlineCashSaleAction
{
    /**
     * Constrained throw-only named stage test fault injection mechanism.
     * Cannot execute caller code or callbacks; strictly limited to testing environment only.
     */
    public static ?string $simulatedFaultStage = null;

    public function __construct(
        private readonly CreateSalesInvoiceDraftAction $createDraftAction,
        private readonly PostSalesInvoiceAction $postInvoiceAction,
        private readonly PostCustomerPaymentAction $postPaymentAction,
        private readonly CurrencyMinorUnitsResolver $currencyResolver,
    ) {}

    private function triggerStageFault(string $stage): void
    {
        if (app()->environment('testing') && self::$simulatedFaultStage === $stage) {
            throw new RuntimeException("Simulated fault at stage [{$stage}].");
        }
    }

    private function openCompositePermit(
        NativeFinancialExecutionCapability $capability,
        int $companyId,
        int $actorId
    ): void {
        (Closure::bind(
            static fn () => CompositeFinancialExecutionScope::activatePermit($capability, $companyId, $actorId),
            null,
            CompositeFinancialExecutionScope::class
        ))();
    }

    private function closeCompositePermit(): void
    {
        (Closure::bind(
            static fn () => CompositeFinancialExecutionScope::deactivatePermit(),
            null,
            CompositeFinancialExecutionScope::class
        ))();
    }

    private function consumeCapability(
        NativeFinancialExecutionCapability $capability,
        int $companyId,
        int $actorId,
        string $deviceId,
        string $clientEventId,
        string $eventHash
    ): void {
        (Closure::bind(
            static fn () => MobileEventReceiptManager::verifyAndConsumeCapabilityPrivately(
                $capability,
                $companyId,
                $actorId,
                $deviceId,
                $clientEventId,
                $eventHash
            ),
            null,
            MobileEventReceiptManager::class
        ))();
    }

    private function recordClosedCompositeCompletion(
        NativeFinancialExecutionCapability $capability,
        int $companyId,
        int $actorId,
        int $invoiceId,
        ?int $paymentId
    ): void {
        (Closure::bind(
            static fn () => MobileEventReceiptManager::markCompositeCompletedPrivately(
                $capability,
                $companyId,
                $actorId,
                $invoiceId,
                $paymentId
            ),
            null,
            MobileEventReceiptManager::class
        ))();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     sales_invoice_id: int,
     *     sales_invoice_public_id: string,
     *     customer_payment_id: int|null,
     *     customer_payment_public_id: string|null,
     *     command_receipt_id: null,
     *     terminal_canonical_result: array<string, mixed>
     * }
     */
    public function execute(
        NativeFinancialExecutionCapability $capability,
        Company $company,
        User $actor,
        MobileDevice $device,
        array $payload,
        string $idempotencySuffix
    ): array {
        $offlineSale = $capability->offlineSale ? OfflineSaleEvent::fromEvent($payload) : null;

        // 1. Resolve minor units and normative canonical profile from executed payload
        $minorUnits = isset($payload['currency_minor_units']) && is_int($payload['currency_minor_units'])
            ? $payload['currency_minor_units']
            : $capability->currencyMinorUnits;

        $serverContext = [
            'actor_id' => (string) $actor->public_id,
            'company_id' => (string) $company->public_id,
            'currency_minor_units' => $minorUnits,
        ];

        /** @var array<string, mixed> $canonicalProfile */
        $canonicalProfile = $offlineSale !== null
            ? $offlineSale->cashProfile($capability->currencyMinorUnits)
            : (isset($payload['actor_id']) ? $payload : OnlineSaleIntentProfile::construct($serverContext, $payload));

        OnlineSaleIntentProfile::validateNormativeProfile($canonicalProfile);

        // Compare bound context before consume
        if ((string) $canonicalProfile['actor_id'] !== (string) $actor->public_id) {
            throw new SecurityException('Bound actor mismatch.');
        }
        if ((string) $canonicalProfile['company_id'] !== (string) $company->public_id) {
            throw new SecurityException('Bound company mismatch.');
        }
        if ((string) $canonicalProfile['device_id'] !== (string) $device->device_id) {
            throw new SecurityException('Bound device mismatch.');
        }

        // Compute actual canonical profile bytes & SHA-256 event hash from executed payload
        $canonicalBytes = $offlineSale !== null
            ? $offlineSale->canonicalBytes()
            : OnlineSaleIntentProfile::serialize($canonicalProfile);
        $computedEventHash = hash('sha256', $canonicalBytes);

        // 2. Inseparable capability consumption: validates opaque identity against private scoped registry
        $this->consumeCapability(
            $capability,
            (int) $company->id,
            (int) $actor->id,
            (string) $device->device_id,
            (string) $canonicalProfile['client_event_id'],
            $computedEventHash
        );

        // 3. Strict root transaction level assertion
        if (DB::transactionLevel() !== 1) {
            throw new IllegalStateException('Immediate online cash sale requires root database transaction level.');
        }

        // 4. Fresh cooperative role definition & permission verification under lock
        setPermissionsTeamId($company->id);
        app(PermissionRegistrar::class)->setPermissionsTeamId($company->id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $settlementMode = $capability->settlementMode;
        $requiredPermissions = [
            'sales.invoice.create',
            'sales.invoice.post',
        ];
        if ($settlementMode !== 'unpaid') {
            $requiredPermissions[] = 'money.receipt.create';
            $requiredPermissions[] = 'money.receipt.allocate';
        }
        foreach ($requiredPermissions as $perm) {
            if (! $actor->hasPermissionTo($perm)) {
                throw new AuthorizationException("Actor missing required permission [{$perm}] for immediate cash sale.");
            }
        }

        // 5. Currency lock ordering and base currency validation
        $currency = (string) ($canonicalProfile['currency'] ?? '');
        if ($currency === '' || $currency !== $company->base_currency_code) {
            throw new InvalidArgumentException("Immediate cash sale is restricted to company base currency [{$company->base_currency_code}].");
        }

        $this->currencyResolver->resolveCurrenciesForCompanyWrite((int) $company->id, [$currency], lockForUpdate: true);
        $authoritativeMinorUnits = $this->currencyResolver->resolveForCompany((int) $company->id, $currency);
        if ((int) $canonicalProfile['currency_minor_units'] !== (int) $authoritativeMinorUnits) {
            throw new InvalidArgumentException('Admitted currency minor units mismatch authoritative resolver.');
        }

        $payload = $canonicalProfile;

        // 5. Canonical entity locking in acyclic order:
        // Scoped Company-Root Serialization Invariant:
        // All mutating financial operations for a tenant execute within TenantWriteAccess::transaction()
        // which acquires an exclusive row lock on the Company root (Company::whereKey($companyId)->lockForUpdate()),
        // serializing concurrent mutating writers within the tenant boundary.
        // Within this serialized scope, row locks are acquired in canonical sequence:
        // Warehouse -> Customer -> Products (ordered ascending by ID) -> ProductUnits -> TaxRates -> MoneyAccount.
        // Because concurrent mutations within the company are serialized at the Company root,
        // line-ordered ProductUnit and TaxRate acquisitions cannot interleave to form cross-transaction
        // deadlock cycles. Across distinct companies, strict company_id partitioning prevents any overlap.
        // This establishes bounded concurrency safety without speculative global DAG claims.
        $warehouseId = $payload['warehouse_id'] ?? null;
        /** @var Warehouse|null $warehouse */
        $warehouse = Warehouse::where('company_id', $company->id)->where('public_id', (string) $warehouseId)->lockForUpdate()->first();
        if ($warehouse === null) {
            if ($offlineSale === null) {
                throw OnlineSaleBusinessRejectionException::entityUnavailable();
            }

            throw (new ModelNotFoundException)->setModel(Warehouse::class);
        }

        if (! $warehouse->active || $warehouse->is_transit) {
            if ($offlineSale === null) {
                throw OnlineSaleBusinessRejectionException::inactiveEntity();
            }

            throw new InvalidArgumentException("In-transit warehouse [{$warehouse->id}] cannot be used for cash sales.");
        }

        // A walk-in designation can change after bootstrap. Completed events replay before this action.
        $walkInId = $settlementMode === 'partial'
            ? CompanyMobileSetting::where('company_id', $company->id)->lockForUpdate()->value('walk_in_customer_id')
            : null;
        $customerId = $payload['customer_id'] ?? null;
        /** @var Customer|null $customer */
        $customer = Customer::where('company_id', $company->id)->where('public_id', (string) $customerId)->lockForUpdate()->first();
        if ($customer === null || ($walkInId !== null && (int) $walkInId === (int) $customer->id)) {
            if ($offlineSale === null) {
                throw OnlineSaleBusinessRejectionException::entityUnavailable();
            }

            throw (new ModelNotFoundException)->setModel(Customer::class);
        }

        if (! $customer->active) {
            if ($offlineSale === null) {
                throw OnlineSaleBusinessRejectionException::inactiveEntity();
            }

            throw new InvalidArgumentException("Cannot execute sale for inactive customer [{$customer->id}].");
        }

        $lines = (array) ($payload['lines'] ?? []);
        if (empty($lines)) {
            throw new InvalidArgumentException('Immediate sale requires at least one line item.');
        }

        // Collect and order product IDs ascending to prevent deadlock cycles
        $productLookups = [];
        foreach ($lines as $line) {
            $productLookups[] = (string) ($line['product_id'] ?? '');
        }

        $lockedProducts = Product::where('company_id', $company->id)
            ->whereIn('public_id', $productLookups)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('public_id');

        // Payment intent pre-validation
        $paymentIntent = (array) ($payload['payment'] ?? []);
        $intentSettlementMode = (string) ($paymentIntent['settlement_mode'] ?? '');
        if ($intentSettlementMode !== $settlementMode) {
            throw new InvalidArgumentException("Payment settlement mode [{$intentSettlementMode}] does not match admitted capability mode [{$settlementMode}].");
        }
        if (! in_array($settlementMode, ['full', 'partial', 'unpaid'], true)) {
            throw new InvalidArgumentException("Unsupported settlement mode [{$settlementMode}].");
        }
        if ($settlementMode !== 'unpaid' && ($paymentIntent['payment_method'] ?? null) !== 'cash') {
            throw new InvalidArgumentException("Payment method must be 'cash'.");
        }

        // 6. Strict stock check and draft lines preparation
        $draftLines = [];
        $requiredBaseByProduct = [];
        foreach ($lines as $lineIndex => $line) {
            $prodLookup = (string) ($line['product_id'] ?? '');
            /** @var Product|null $product */
            $product = $lockedProducts->get($prodLookup);
            if ($product === null) {
                if ($offlineSale === null) {
                    throw OnlineSaleBusinessRejectionException::entityUnavailable();
                }

                throw new InvalidArgumentException("Product [{$prodLookup}] not found or inactive.");
            }
            if (! $product->active) {
                if ($offlineSale === null) {
                    throw OnlineSaleBusinessRejectionException::inactiveEntity();
                }

                throw new InvalidArgumentException("Product [{$prodLookup}] not found or inactive.");
            }

            $unitLookup = $line['product_unit_id'] ?? null;
            /** @var ProductUnit|null $unit */
            $unit = ProductUnit::join('units', 'units.id', '=', 'product_units.unit_id')
                ->where('product_units.company_id', $company->id)
                ->where('units.company_id', $company->id)
                ->where('product_units.product_id', $product->id)
                ->where('units.public_id', (string) $unitLookup)
                ->select('product_units.*')
                ->lockForUpdate()
                ->first();

            if ($unit === null) {
                if ($offlineSale === null) {
                    throw OnlineSaleBusinessRejectionException::entityUnavailable();
                }

                throw (new ModelNotFoundException)->setModel(ProductUnit::class);
            }

            /** @var Unit|null $unitModel */
            $unitModel = Unit::where('company_id', $company->id)
                ->where('id', $unit->unit_id)
                ->lockForUpdate()
                ->first();

            if ($unitModel === null) {
                if ($offlineSale === null) {
                    throw OnlineSaleBusinessRejectionException::entityUnavailable();
                }

                throw (new ModelNotFoundException)->setModel(ProductUnit::class);
            }

            if (! $unitModel->active) {
                if ($offlineSale === null) {
                    throw OnlineSaleBusinessRejectionException::inactiveEntity();
                }

                throw (new ModelNotFoundException)->setModel(ProductUnit::class);
            }

            if (! $unit->active) {
                if ($offlineSale === null) {
                    throw OnlineSaleBusinessRejectionException::inactiveEntity();
                }

                throw new InvalidArgumentException("Product unit [{$unitLookup}] is inactive.");
            }

            // Compare authoritative conversion_to_base against exact admitted snapshot
            $admittedConversion = (string) ($line['conversion_to_base'] ?? '');
            if ($admittedConversion === '' || ! BigDecimal::of((string) $unit->conversion_to_base)->isEqualTo($admittedConversion)) {
                throw new InvalidArgumentException("Admitted conversion_to_base [{$admittedConversion}] does not match authoritative unit definition [{$unit->conversion_to_base}] at line {$lineIndex}.");
            }

            $qtyStr = (string) ($line['quantity'] ?? '');
            $qty = BigDecimal::of($qtyStr);
            if (! $qty->isPositive()) {
                throw new InvalidArgumentException("Line quantity must be positive at index {$lineIndex}.");
            }

            if ($offlineSale !== null) {
                if ($qty->multipliedBy($unit->conversion_to_base)->strippedOfTrailingZeros()->getScale() > 6) {
                    throw new OfflineSaleConflict('UNREPRESENTABLE_QUANTITY', 'The saved quantity cannot be represented in the stock unit.');
                }
                $price = $unit->default_sale_price_base !== null
                    ? BigDecimal::of((string) $unit->default_sale_price_base)
                    : ($product->default_sale_price_base !== null
                        ? BigDecimal::of((string) $product->default_sale_price_base)->multipliedBy($unit->conversion_to_base)
                        : null);
                if ($price === null || ! $price->isEqualTo($line['unit_price'])) {
                    throw new OfflineSaleConflict('STALE_PRICE', 'A saved unit price no longer matches the approved catalog.');
                }
            } else {
                /** @var Unit|null $baseUnitModel */
                $baseUnitModel = Unit::where('company_id', $company->id)
                    ->where('id', $product->base_unit_id)
                    ->lockForUpdate()
                    ->first();

                if ($baseUnitModel === null) {
                    throw OnlineSaleBusinessRejectionException::entityUnavailable();
                }

                if (! $baseUnitModel->active) {
                    throw OnlineSaleBusinessRejectionException::inactiveEntity();
                }

                $baseProductUnits = ProductUnit::where('company_id', $company->id)
                    ->where('product_id', $product->id)
                    ->where('is_base', true)
                    ->lockForUpdate()
                    ->get();
                if ($baseProductUnits->count() !== 1 || ! $baseProductUnits->first()->active) {
                    throw OnlineSaleBusinessRejectionException::unitConversionConflict();
                }

                $defaultSaleCount = ProductUnit::where('company_id', $company->id)
                    ->where('product_id', $product->id)
                    ->where('active', true)
                    ->where('is_default_sale', true)
                    ->lockForUpdate()
                    ->count();
                if ($defaultSaleCount !== 1) {
                    throw OnlineSaleBusinessRejectionException::unitConversionConflict();
                }

                try {
                    $qtyObj = Quantity::of($qtyStr);
                    $qtyObj->validateUnitConstraints($unitModel);
                    $baseQtyObj = $qtyObj->multiply((string) $unit->conversion_to_base);
                    $baseQtyObj->validateUnitConstraints($baseUnitModel);
                } catch (InvalidQuantityException) {
                    throw OnlineSaleBusinessRejectionException::quantityInvalid();
                }
            }

            // Strict stock enforcement: no negative stock (cumulative across repeated product/unit lines)
            if ($product->track_stock) {
                $baseQty = $qty->multipliedBy($unit->conversion_to_base);
                $baseQty = ($requiredBaseByProduct[$product->id] ?? BigDecimal::zero())->plus($baseQty);
                $requiredBaseByProduct[$product->id] = $baseQty;

                $availableBase = BigDecimal::of((string) InventoryBalance::where('company_id', $company->id)
                    ->where('warehouse_id', $warehouse->id)
                    ->where('product_id', $product->id)
                    ->sum('quantity_base'));

                if ($availableBase->isLessThan($baseQty)) {
                    if ($offlineSale === null) {
                        throw OnlineSaleBusinessRejectionException::insufficientStock();
                    }

                    throw new InvalidInventoryMovementException("Insufficient stock for product [{$product->id}] in warehouse [{$warehouse->id}]. Available: {$availableBase}, required: {$baseQty}.");
                }
            }

            // Compare authoritative tax rate and calculation against exact admitted snapshot
            $taxRateId = $line['tax_rate_id'] ?? null;
            $admittedTaxRate = (string) ($line['tax_rate'] ?? '0');
            $admittedInclusive = (bool) ($line['tax_inclusive'] ?? false);
            $resolvedTaxId = null;

            if ($taxRateId !== null) {
                /** @var TaxRate|null $taxRate */
                $taxRate = TaxRate::where('company_id', $company->id)->where('public_id', (string) $taxRateId)->lockForUpdate()->first();
                if ($taxRate === null) {
                    if ($offlineSale === null) {
                        throw OnlineSaleBusinessRejectionException::entityUnavailable();
                    }

                    throw (new ModelNotFoundException)->setModel(TaxRate::class);
                }

                if (! $taxRate->active) {
                    if ($offlineSale === null) {
                        throw OnlineSaleBusinessRejectionException::inactiveEntity();
                    }

                    throw new InvalidArgumentException("Tax rate [{$taxRateId}] is inactive.");
                }

                if (! BigDecimal::of((string) $taxRate->rate)->isEqualTo($admittedTaxRate)) {
                    throw new InvalidArgumentException("Admitted tax_rate [{$admittedTaxRate}] does not match authoritative tax rate [{$taxRate->rate}] at line {$lineIndex}.");
                }

                $expectedCalculation = $admittedInclusive ? 'inclusive' : 'exclusive';
                if ($taxRate->calculation !== $expectedCalculation) {
                    throw new InvalidArgumentException("Admitted tax_inclusive does not match authoritative tax calculation [{$taxRate->calculation}] at line {$lineIndex}.");
                }

                $resolvedTaxId = (int) $taxRate->id;
            } else {
                if (! BigDecimal::of($admittedTaxRate)->isZero()) {
                    throw new InvalidArgumentException("Line has no tax rate ID but specifies non-zero tax_rate [{$admittedTaxRate}] at line {$lineIndex}.");
                }
                if ($admittedInclusive) {
                    throw new InvalidArgumentException("Line has no tax rate ID but specifies tax_inclusive true at line {$lineIndex}.");
                }
            }

            $draftLines[] = [
                'product_id' => (int) $product->id,
                'product_unit_id' => (int) $unit->id,
                'item_description' => $product->displayName(),
                'quantity' => $qtyStr,
                'unit_price' => (string) ($line['unit_price'] ?? '0'),
                'tax_rate_id' => $resolvedTaxId,
                'discount_type' => null,
                'discount_value' => '0',
            ];
        }

        // 7. Canonical cash money account locking (strictly after Products, Units, and Tax Rates)
        /** @var MoneyAccount|null $cashAccount */
        $cashAccount = null;
        if ($settlementMode !== 'unpaid') {
            $cashAccountId = $paymentIntent['cash_account_id'] ?? null;
            $cashAccount = MoneyAccount::where('company_id', $company->id)->where('public_id', (string) $cashAccountId)->lockForUpdate()->first();
            if ($cashAccount === null) {
                if ($offlineSale === null) {
                    throw OnlineSaleBusinessRejectionException::entityUnavailable();
                }

                throw (new ModelNotFoundException)->setModel(MoneyAccount::class);
            }

            if (! $cashAccount->is_active) {
                if ($offlineSale === null) {
                    throw OnlineSaleBusinessRejectionException::inactiveEntity();
                }

                throw new InvalidArgumentException("Cash account [{$cashAccount->id}] is inactive.");
            }
            if ($cashAccount->currency_code !== $currency) {
                throw new InvalidArgumentException("Cash account currency [{$cashAccount->currency_code}] must match sale currency [{$currency}].");
            }
        }

        // 8. Execute all financial legs under closed composite-scope permit
        $this->openCompositePermit($capability, (int) $company->id, (int) $actor->id);
        try {
            // Use one company-local business date for all legs of this event.
            $businessDate = now($company->timezone ?: config('app.timezone'))->toDateString();
            // Leg 1: Create sales invoice draft
            $draftData = [
                'customer_id' => (int) $customer->id,
                'warehouse_id' => (int) $warehouse->id,
                'currency_code' => $currency,
                'exchange_rate' => '1.0000000000',
                'issue_date' => $businessDate,
                'due_date' => $businessDate,
                'document_locale' => $customer->preferred_locale ?? 'ar',
                'lines' => $draftLines,
            ];

            $draft = $this->createDraftAction->execute($company, $actor, $draftData);
            $this->triggerStageFault('after_draft');

            // Leg 2: Post sales invoice (sequence reservation, FEFO lot allocation, GL posting batch)
            $postedInvoice = $this->postInvoiceAction->execute($draft, $actor);
            $this->triggerStageFault('after_posting');

            if ($offlineSale !== null) {
                $capturedLines = $offlineSale->event['lines'];
                if (count($postedInvoice->lines) !== count($capturedLines)) {
                    throw new OfflineSaleConflict('CAPTURED_TOTAL_MISMATCH', 'The saved sale lines differ from canonical posting.');
                }
                foreach ($postedInvoice->lines as $postedLine) {
                    $capturedLine = $capturedLines[$postedLine->line_number - 1];
                    if (! BigDecimal::of($postedLine->line_tax)->isEqualTo($capturedLine['tax_amount'])
                        || ! BigDecimal::of($postedLine->line_total)->isEqualTo($capturedLine['line_total'])) {
                        throw new OfflineSaleConflict('CAPTURED_TOTAL_MISMATCH', 'A saved line total or tax amount differs from canonical posting.');
                    }
                }
            }

            // Verify payment amount matches posted grand total according to settlement mode
            $expectedGrandTotal = (string) $postedInvoice->grand_total_currency;
            $paymentAmountStr = (string) ($paymentIntent['amount'] ?? '0');
            $paymentBigDecimal = BigDecimal::of($paymentAmountStr);

            if ($settlementMode === 'full') {
                if (! $paymentBigDecimal->isEqualTo($expectedGrandTotal)) {
                    throw new InvalidArgumentException("Payment amount [{$paymentAmountStr}] does not match invoice grand total [{$expectedGrandTotal}].");
                }
            } elseif ($settlementMode === 'partial') {
                if (! $paymentBigDecimal->isPositive() || ! $paymentBigDecimal->isLessThan($expectedGrandTotal)) {
                    throw new InvalidArgumentException("Partial payment amount [{$paymentAmountStr}] must be strictly positive and less than invoice grand total [{$expectedGrandTotal}].");
                }
            } elseif ($settlementMode === 'unpaid') {
                if (! $paymentBigDecimal->isZero()) {
                    throw new InvalidArgumentException("Unpaid sale requires zero payment amount, got [{$paymentAmountStr}].");
                }
            }

            if (! PaymentSettlementValidator::verifyPaymentDecimalConsistency($paymentIntent, $expectedGrandTotal, $minorUnits)) {
                throw new InvalidArgumentException('Payment intent violates decimal consistency with grand total.');
            }

            // Leg 3: Post customer payment with allocation to posted sales invoice (if not unpaid)
            $customerPayment = null;
            if ($settlementMode !== 'unpaid') {
                $effectivePaymentAmount = $paymentBigDecimal->toScale($minorUnits, RoundingMode::UNNECESSARY)->__toString();
                $paymentData = [
                    'customer_id' => (int) $customer->id,
                    'money_account_id' => (int) $cashAccount->id,
                    'payment_date' => $draftData['issue_date'],
                    'payment_method' => 'cash',
                    'document_locale' => $postedInvoice->document_locale ?? 'ar',
                    'amount' => $effectivePaymentAmount,
                    'exchange_rate' => '1.0000000000',
                    'reference_number' => null,
                    'notes' => $offlineSale !== null ? 'Mobile offline cash sale settlement' : 'Mobile online cash sale settlement',
                    'idempotency_key' => 'fin1-payment:'.$idempotencySuffix,
                    'allocations' => [
                        [
                            'sales_invoice_id' => (int) $postedInvoice->id,
                            'allocated_amount' => $effectivePaymentAmount,
                        ],
                    ],
                ];

                $customerPayment = $this->postPaymentAction->execute(
                    $company,
                    $actor,
                    $paymentData
                );
                $this->triggerStageFault('after_payment');
            }

            // Mark closed composite completion in MobileEventReceiptManager registry
            $this->recordClosedCompositeCompletion(
                $capability,
                (int) $company->id,
                (int) $actor->id,
                (int) $postedInvoice->id,
                $customerPayment !== null ? (int) $customerPayment->id : null
            );

            $this->triggerStageFault('after_composite_completion');

            $postedAt = $postedInvoice->created_at?->toIso8601ZuluString() ?? now()->toIso8601ZuluString();
            $paymentReceiptNumber = $customerPayment !== null && ! empty($customerPayment->payment_number) ? (string) $customerPayment->payment_number : null;

            $amountPaidStr = $customerPayment !== null
                ? (string) $customerPayment->amount
                : BigDecimal::zero()->toScale($minorUnits, RoundingMode::UNNECESSARY)->__toString();

            // Assemble and return terminal canonical result
            $terminalResult = [
                'status' => 'posted',
                'sales_invoice_id' => (int) $postedInvoice->id,
                'sales_invoice_public_id' => (string) $postedInvoice->public_id,
                'invoice_id' => (string) $postedInvoice->public_id,
                'invoice_public_id' => (string) $postedInvoice->public_id,
                'invoice_number' => (string) $postedInvoice->invoice_number,
                'customer_payment_id' => $customerPayment !== null ? (int) $customerPayment->id : null,
                'customer_payment_public_id' => $customerPayment !== null ? (string) $customerPayment->public_id : null,
                'payment_id' => $customerPayment !== null ? (string) $customerPayment->public_id : null,
                'payment_public_id' => $customerPayment !== null ? (string) $customerPayment->public_id : null,
                'payment_receipt_number' => $paymentReceiptNumber,
                'command_receipt_id' => null,
                'customer_id' => (int) $postedInvoice->customer_id,
                'customer_public_id' => (string) $customer->public_id,
                'currency' => (string) $postedInvoice->currency_code,
                'total_amount' => (string) $postedInvoice->grand_total_currency,
                'grand_total' => (string) $postedInvoice->grand_total_currency,
                'paid_amount' => $amountPaidStr,
                'amount' => $amountPaidStr,
                'amount_paid' => $amountPaidStr,
                'change_returned' => $offlineSale !== null ? $offlineSale->event['payment']['change_returned'] : '0.000000',
                'posted_at' => $postedAt,
                'lines_count' => count($postedInvoice->lines),
            ];

            return [
                'sales_invoice_id' => (int) $postedInvoice->id,
                'sales_invoice_public_id' => (string) $postedInvoice->public_id,
                'customer_payment_id' => $customerPayment !== null ? (int) $customerPayment->id : null,
                'customer_payment_public_id' => $customerPayment !== null ? (string) $customerPayment->public_id : null,
                'command_receipt_id' => null,
                'terminal_canonical_result' => $terminalResult,
            ];
        } finally {
            $this->closeCompositePermit();
        }
    }
}
