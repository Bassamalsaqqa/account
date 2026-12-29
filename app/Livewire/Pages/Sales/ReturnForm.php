<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Sales;

use App\Actions\Sales\CreateSalesReturnDraftAction;
use App\Actions\Sales\PostSalesReturnAction;
use App\Domain\Inventory\Exceptions\InvalidInventoryMovementException;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Livewire\Concerns\SavesReturnOnce;
use App\Models\Company;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\SalesReturn;
use App\Models\SalesReturnLine;
use App\Services\Sales\DocumentDescription;
use App\Services\Sales\SalesActorGuard;
use App\Services\Sales\SalesReturnAmounts;
use App\Support\DocumentIdentity;
use App\Support\QuantityStep;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\Uid\Ulid;

#[Layout('layouts.app')]
class ReturnForm extends Component
{
    use SavesReturnOnce;

    #[Locked]
    public int $pageCompanyId;

    #[Locked]
    public ?string $draftPublicId = null;

    #[Locked]
    public ?string $originInvoice = null;

    #[Locked]
    public ?int $sales_invoice_id = null;

    public string $issue_date = '';

    public ?string $reason = null;

    public ?string $notes = null;

    /**
     * @var list<array{
     *     sales_invoice_line_id: int,
     *     source_line: int,
     *     item_description: string,
     *     product_sku: ?string,
     *     quantity_step: string,
     *     line_total: ?string,
     *     original_quantity: string,
     *     already_returned_quantity: string,
     *     max_returnable: string,
     *     return_quantity: string,
     *     unit_price: string,
     *     unit_name: ?string,
     * }>
     */
    public array $lines = [];

    public string $currencyCode = '';

    public ?string $preReturnTotal = null;

    public ?string $returnSubtotal = null;

    public ?string $returnDiscount = null;

    public ?string $returnTax = null;

    public ?string $returnTotal = null;

    public ?string $postReturnTotal = null;

    public bool $hasReturnQuantities = false;

    public ?string $returnCalculationError = null;

    public function boot(CompanyContext $context): void
    {
        if (isset($this->pageCompanyId)) {
            $this->authorizeReturnAction();
            if ($this->draftPublicId !== null) {
                DB::transaction(function (): void {
                    foreach (['sales.return.view', 'sales.return.manage', 'sales.invoice.view'] as $permission) {
                        app(SalesActorGuard::class)->lockAndAuthorize($this->pageCompanyId, auth()->user(), $permission);
                    }
                });
            }
        }
    }

    public function mount(CompanyContext $context, ?int $invoice_id = null, ?string $publicId = null): void
    {
        $invoice_id ??= request()->integer('invoice_id') ?: null;
        $company = $context->company();
        $this->pageCompanyId = (int) $company->id;
        $user = auth()->user();

        if (! $user->hasPermissionTo('sales.return.create')) {
            abort(403, 'Unauthorized.');
        }

        $this->issue_date = Carbon::now($company->timezone)->toDateString();
        if ($publicId !== null) {
            abort_unless($user->can('sales.return.manage') && $user->can('sales.return.view') && $user->can('sales.invoice.view'), 403);
            $draft = SalesReturn::where('company_id', $company->id)->where('public_id', $publicId)->firstOrFail();
            abort_unless($draft->isDraft(), 422);
            $this->beginReturnRequest($draft);
            $this->draftPublicId = $draft->public_id;
            $this->sales_invoice_id = $draft->sales_invoice_id;
            $quantities = $draft->lines->pluck('quantity', 'sales_invoice_line_id');
            $this->loadInvoiceLines($quantities->keys()->all());
            $this->issue_date = $draft->issue_date->format('Y-m-d');
            $this->reason = $draft->reason;
            $this->notes = $draft->notes;
            foreach ($this->lines as &$line) {
                $line['return_quantity'] = (string) ($quantities[$line['sales_invoice_line_id']] ?? '0');
            }
            unset($line);
            $this->recalculateTotals();

            return;
        }

        $this->beginReturnRequest();
        if ($invoice_id !== null) {
            $this->sales_invoice_id = $invoice_id;
            $this->loadInvoiceLines(rememberOrigin: $user->can('sales.invoice.view'));
        }
    }

    public function selectSource(string $source): void
    {
        abort_if($this->draftPublicId !== null, 403);
        if ($source !== '' && (! ctype_digit($source) || (int) $source < 1 || (string) (int) $source !== $source)) {
            $this->addError('sales_invoice_id', __('return_workflow.unavailable'));

            return;
        }

        $id = $source === '' ? null : (int) $source;
        if ($this->sales_invoice_id === $id) {
            return;
        }

        $this->sales_invoice_id = $id;
        $this->loadInvoiceLines();
    }

    public function updated(string $property): void
    {
        if (str_starts_with($property, 'lines.') && str_ends_with($property, '.return_quantity')) {
            $this->recalculateTotals();
        }
    }

    /** @param  list<int>  $draftLineIds */
    private function loadInvoiceLines(array $draftLineIds = [], bool $rememberOrigin = false): void
    {
        $this->resetErrorBag();
        if ($this->sales_invoice_id === null) {
            $this->lines = [];
            $this->resetTotals();

            return;
        }

        $company = app(CompanyContext::class)->company();
        $invoice = SalesInvoice::with('lines.productUnit.unit')
            ->where('company_id', $company->id)
            ->where('id', $this->sales_invoice_id)
            ->first();

        if ($invoice === null || ! $invoice->isPosted()) {
            $this->addError('sales_invoice_id', __('return_workflow.unavailable'));
            $this->lines = [];
            $this->resetTotals();

            return;
        }

        if ($rememberOrigin) {
            $this->originInvoice = $invoice->public_id;
        }
        $this->lines = [];

        $lineIds = $invoice->lines->pluck('id')->all();
        $priorReturnsByLine = empty($lineIds) ? collect() : DB::table('sales_return_lines')
            ->join('sales_returns', 'sales_return_lines.sales_return_id', '=', 'sales_returns.id')
            ->where('sales_returns.company_id', $company->id)
            ->where('sales_returns.status', SalesReturn::STATUS_POSTED)
            ->whereIn('sales_return_lines.sales_invoice_line_id', $lineIds)
            ->select('sales_return_lines.sales_invoice_line_id', DB::raw('SUM(sales_return_lines.quantity) as total_returned'))
            ->groupBy('sales_return_lines.sales_invoice_line_id')
            ->pluck('total_returned', 'sales_invoice_line_id');

        foreach ($invoice->lines as $line) {
            $alreadyReturned = (string) ($priorReturnsByLine[$line->id] ?? '0');
            $lineQty = BigDecimal::of((string) $line->quantity);
            $priorQty = BigDecimal::of($alreadyReturned);
            $maxReturnable = $lineQty->minus($priorQty);

            if ($maxReturnable->isPositive() || in_array($line->id, $draftLineIds, true)) {
                $this->lines[] = [
                    'sales_invoice_line_id' => $line->id,
                    'source_line' => $line->line_number,
                    'item_description' => DocumentDescription::choose($line->item_description, $line->product_name_ar, $line->product_name_en, app()->getLocale()),
                    'product_sku' => $line->product_sku,
                    'line_total' => null,
                    'original_quantity' => (string) $lineQty,
                    'already_returned_quantity' => (string) $priorQty,
                    'max_returnable' => (string) $maxReturnable,
                    'return_quantity' => '0',
                    'quantity_step' => QuantityStep::forUnit($line->productUnit?->unit, [(string) $lineQty, (string) $maxReturnable]),
                    'unit_price' => (string) $line->unit_price,
                    'unit_name' => app()->getLocale() === 'en' ? ($line->unit_name_en ?: $line->unit_name_ar) : ($line->unit_name_ar ?: $line->unit_name_en),
                ];
            }
        }

        $this->recalculateTotals();
    }

    /**
     * Authorize fresh company and actor context for sales return operations.
     */
    protected function authorizeReturnAction(): Company
    {
        $context = app(CompanyContext::class);
        abort_unless(isset($this->pageCompanyId) && $context->hasCompany()
            && (int) $context->companyId() === $this->pageCompanyId, 403);
        try {
            return DB::transaction(fn () => app(SalesActorGuard::class)
                ->lockAndAuthorize($this->pageCompanyId, auth()->user(), 'sales.return.create'));
        } catch (AuthorizationException) {
            abort(403);
        }
    }

    /**
     * Batch step return quantity for a line within 0..currentremaining DB cap.
     *
     * @param  array<string, mixed>  $expectedIdentity
     * @param  array<int, string>  $directions
     * @return array{ok: bool, quantity?: string, minimumReached?: bool, message?: string}
     */
    public function batchStepQuantity(int $index, mixed $expectedQuantity, array $expectedIdentity, array $directions, string $field = 'return_quantity'): array
    {
        $company = $this->authorizeReturnAction();

        $refuse = function (string $message) use ($index): array {
            $this->addError("lines.{$index}.return_quantity", $message);

            return ['ok' => false, 'message' => $message];
        };

        if ($field !== 'return_quantity') {
            return $refuse(__('mobile.quantity_stale'));
        }

        if ($directions === [] || count($directions) > 100 || ! array_is_list($directions)) {
            return $refuse(__('refinement.invalid_direction'));
        }

        foreach ($directions as $direction) {
            if (! in_array($direction, ['up', 'down', '+', '-', 'increment', 'decrement'], true)) {
                return $refuse(__('refinement.invalid_direction'));
            }
        }

        if ($index < 0 || ! isset($this->lines[$index])) {
            return $refuse(__('mobile.line_not_found'));
        }

        $lineData = $this->lines[$index];

        $identity = [];
        foreach (DocumentIdentity::FIELDS as $idField) {
            $identity[$idField] = $lineData[$idField] ?? null;
        }
        if (count($expectedIdentity) !== count($identity)) {
            return $refuse(__('mobile.quantity_stale'));
        }
        foreach ($identity as $idField => $val) {
            if (! array_key_exists($idField, $expectedIdentity) || $expectedIdentity[$idField] !== $val) {
                return $refuse(__('mobile.quantity_stale'));
            }
        }

        $trimmedExpected = is_string($expectedQuantity) ? trim($expectedQuantity) : null;
        if ($trimmedExpected === null || ($trimmedExpected !== '' && preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D', $trimmedExpected) !== 1)) {
            return $refuse(__('mobile.quantity_stale'));
        }

        $currentQtyStr = trim((string) $lineData['return_quantity']);
        $expectedQtyStr = trim($expectedQuantity);
        if (str_contains($currentQtyStr, '.')) {
            $currentQtyStr = rtrim(rtrim($currentQtyStr, '0'), '.');
        }
        if (str_contains($expectedQtyStr, '.')) {
            $expectedQtyStr = rtrim(rtrim($expectedQtyStr, '0'), '.');
        }
        if ($currentQtyStr === '') {
            $currentQtyStr = '0';
        }
        if ($expectedQtyStr === '') {
            $expectedQtyStr = '0';
        }
        if ($currentQtyStr !== $expectedQtyStr) {
            return $refuse(__('mobile.quantity_stale'));
        }

        $salesInvoiceLineId = (int) $lineData['sales_invoice_line_id'];

        /** @var SalesInvoiceLine|null $sourceLine */
        $sourceLine = SalesInvoiceLine::where('id', $salesInvoiceLineId)
            ->where('company_id', $company->id)
            ->where('sales_invoice_id', $this->sales_invoice_id)
            ->whereHas('salesInvoice', function ($q) use ($company) {
                $q->where('company_id', $company->id)
                    ->where('status', SalesInvoice::STATUS_POSTED);
            })
            ->with(['productUnit.unit'])
            ->first();

        if ($sourceLine === null) {
            return $refuse(__('refinement.source_line_not_found'));
        }

        // Recalculate fresh authorized returnable DB cap - do not trust client max_returnable
        $alreadyReturned = (string) DB::table('sales_return_lines')
            ->join('sales_returns', 'sales_return_lines.sales_return_id', '=', 'sales_returns.id')
            ->where('sales_returns.company_id', $company->id)
            ->where('sales_returns.status', SalesReturn::STATUS_POSTED)
            ->where('sales_return_lines.sales_invoice_line_id', $sourceLine->id)
            ->sum('sales_return_lines.quantity');

        $origQty = BigDecimal::of((string) $sourceLine->quantity);
        $priorQty = BigDecimal::of($alreadyReturned ?: '0');
        $freshMaxReturnable = $origQty->minus($priorQty);
        if ($freshMaxReturnable->isNegative()) {
            $freshMaxReturnable = BigDecimal::zero();
        }

        $this->lines[$index]['max_returnable'] = (string) $freshMaxReturnable;
        $this->lines[$index]['already_returned_quantity'] = (string) $priorQty;

        // Resolve unit precision
        $unit = $sourceLine->productUnit?->unit;
        $allowsFraction = $unit ? (bool) $unit->allows_fraction : false;
        $maxDecimals = $allowsFraction ? min(max(0, (int) $unit->decimal_places), 6) : 0;
        foreach ([(string) $sourceLine->quantity, (string) $freshMaxReturnable] as $historicalQuantity) {
            $decPart = explode('.', $historicalQuantity)[1] ?? '';
            $maxDecimals = max($maxDecimals, min(strlen(rtrim($decPart, '0')), 6));
        }

        $stepValue = $maxDecimals > 0
            ? '0.'.str_repeat('0', $maxDecimals - 1).'1'
            : '1';
        $stepBd = BigDecimal::of($stepValue);

        $rawCurrent = trim((string) $lineData['return_quantity']);
        if ($rawCurrent === '') {
            $rawCurrent = '0';
        }

        if (preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D', $rawCurrent) !== 1) {
            return $refuse(__('refinement.exact_string_required'));
        }

        try {
            $currentBd = BigDecimal::of($rawCurrent);
        } catch (\Throwable) {
            return $refuse(__('refinement.exact_string_required'));
        }

        if ($currentBd->isNegative()) {
            $currentBd = BigDecimal::zero();
        }

        foreach ($directions as $dir) {
            $isIncrement = in_array(strtolower(trim($dir)), ['up', '+', 'increment'], true);
            if ($isIncrement) {
                $currentBd = $currentBd->plus($stepBd);
                if ($currentBd->isGreaterThan($freshMaxReturnable)) {
                    $currentBd = $freshMaxReturnable;
                }
            } else {
                $currentBd = $currentBd->minus($stepBd);
                if ($currentBd->isNegative()) {
                    $currentBd = BigDecimal::zero();
                }
                if ($currentBd->isGreaterThan($freshMaxReturnable)) {
                    $currentBd = $freshMaxReturnable;
                }
            }
        }

        $formatted = $maxDecimals > 0 ? (string) $currentBd : (string) $currentBd->toBigInteger();
        $this->lines[$index]['return_quantity'] = $formatted;
        $this->resetErrorBag("lines.{$index}.return_quantity");
        $this->recalculateTotals();

        return ['ok' => true, 'quantity' => $formatted, 'minimumReached' => $currentBd->isZero()];
    }

    /**
     * Step return quantity for a line within 0..currentremaining DB cap.
     */
    public function stepReturnQuantity(int|string $index, string $direction): void
    {
        $idx = (int) $index;
        $line = $this->lines[$idx] ?? null;
        if ($line === null) {
            return;
        }
        $identity = [];
        foreach (DocumentIdentity::FIELDS as $idField) {
            $identity[$idField] = $line[$idField] ?? null;
        }
        $this->batchStepQuantity($idx, $line['return_quantity'], $identity, [$direction], 'return_quantity');
    }

    /**
     * Set return quantity for a line directly to full fresh returnable DB cap.
     */
    public function returnFullRemaining(int|string $index): void
    {
        $company = $this->authorizeReturnAction();

        if (! array_key_exists($index, $this->lines)) {
            return;
        }

        $lineData = $this->lines[$index];
        $salesInvoiceLineId = (int) $lineData['sales_invoice_line_id'];

        /** @var SalesInvoiceLine|null $sourceLine */
        $sourceLine = SalesInvoiceLine::where('id', $salesInvoiceLineId)
            ->where('company_id', $company->id)
            ->where('sales_invoice_id', $this->sales_invoice_id)
            ->whereHas('salesInvoice', function ($q) use ($company) {
                $q->where('company_id', $company->id)
                    ->where('status', SalesInvoice::STATUS_POSTED);
            })
            ->with(['productUnit.unit'])
            ->first();

        if ($sourceLine === null) {
            $this->addError("lines.{$index}.return_quantity", __('refinement.source_line_not_found'));

            return;
        }

        $alreadyReturned = (string) DB::table('sales_return_lines')
            ->join('sales_returns', 'sales_return_lines.sales_return_id', '=', 'sales_returns.id')
            ->where('sales_returns.company_id', $company->id)
            ->where('sales_returns.status', SalesReturn::STATUS_POSTED)
            ->where('sales_return_lines.sales_invoice_line_id', $sourceLine->id)
            ->sum('sales_return_lines.quantity');

        $origQty = BigDecimal::of((string) $sourceLine->quantity);
        $priorQty = BigDecimal::of($alreadyReturned ?: '0');
        $freshMaxReturnable = $origQty->minus($priorQty);
        if ($freshMaxReturnable->isNegative()) {
            $freshMaxReturnable = BigDecimal::zero();
        }

        $this->lines[$index]['max_returnable'] = (string) $freshMaxReturnable;
        $this->lines[$index]['already_returned_quantity'] = (string) $priorQty;

        $unit = $sourceLine->productUnit?->unit;
        $allowsFraction = $unit ? (bool) $unit->allows_fraction : false;
        $maxDecimals = $allowsFraction ? min(max(0, (int) $unit->decimal_places), 6) : 0;
        foreach ([(string) $sourceLine->quantity, (string) $freshMaxReturnable] as $historicalQuantity) {
            $decPart = explode('.', $historicalQuantity)[1] ?? '';
            $maxDecimals = max($maxDecimals, min(strlen(rtrim($decPart, '0')), 6));
        }
        $allowsFraction = $maxDecimals > 0;

        $formatted = $maxDecimals > 0 ? (string) $freshMaxReturnable : (string) $freshMaxReturnable->toBigInteger();
        $this->lines[$index]['return_quantity'] = $formatted;
        $this->resetErrorBag("lines.{$index}.return_quantity");
        $this->recalculateTotals();
    }

    public function recalculate(): void
    {
        $this->recalculateTotals();
    }

    public function recalculateTotals(): void
    {
        if ($this->sales_invoice_id === null) {
            $this->resetTotals();

            return;
        }

        $company = app(CompanyContext::class)->company();
        /** @var SalesInvoice|null $invoice */
        $invoice = SalesInvoice::where('company_id', $company->id)
            ->where('id', $this->sales_invoice_id)
            ->where('status', SalesInvoice::STATUS_POSTED)
            ->first();

        if ($invoice === null) {
            $this->addError('sales_invoice_id', __('return_workflow.unavailable'));
            $this->resetTotals();

            return;
        }

        $this->currencyCode = (string) $invoice->currency_code;

        $priorReturnsQuery = DB::table('sales_returns')
            ->where('company_id', $company->id)
            ->where('sales_invoice_id', $this->sales_invoice_id)
            ->where('status', SalesReturn::STATUS_POSTED);

        if ($this->draftPublicId !== null) {
            $priorReturnsQuery->where('public_id', '!=', $this->draftPublicId);
        }

        $priorReturnsTotal = (string) $priorReturnsQuery->sum('grand_total_currency');

        $origInvoiceTotal = BigDecimal::of((string) $invoice->grand_total_currency);
        $preReturn = $origInvoiceTotal->minus(BigDecimal::of($priorReturnsTotal ?: '0'));
        $this->preReturnTotal = (string) $preReturn->toScale(6);

        $this->resetErrorBag('lines');
        $sourceLineIds = [];
        foreach ($this->lines as $line) {
            $sourceLineIds[] = (int) $line['sales_invoice_line_id'];
        }

        if (empty($sourceLineIds)) {
            $this->resetCalculatedTotals();

            return;
        }

        $salesReturnAmounts = app(SalesReturnAmounts::class);
        $sourceLines = SalesInvoiceLine::where('company_id', $company->id)
            ->where('sales_invoice_id', $this->sales_invoice_id)
            ->whereIn('id', $sourceLineIds)
            ->get()
            ->keyBy('id');

        $allPriorReturnLines = SalesReturnLine::where('company_id', $company->id)
            ->whereIn('sales_invoice_line_id', $sourceLines->keys())
            ->when($this->draftPublicId !== null, fn ($q) => $q->whereHas('salesReturn', fn ($r) => $r->where('public_id', '!=', $this->draftPublicId)))
            ->whereHas('salesReturn', fn ($q) => $q->where('company_id', $company->id)->where('status', SalesReturn::STATUS_POSTED))
            ->get()
            ->groupBy('sales_invoice_line_id');

        $returnSubtotal = BigDecimal::zero();
        $returnDiscount = BigDecimal::zero();
        $returnTax = BigDecimal::zero();
        $returnTotal = BigDecimal::zero();
        $hasPositiveReturn = false;
        $firstError = null;

        foreach ($this->lines as $idx => $line) {
            $this->resetErrorBag("lines.{$idx}.return_quantity");
            $this->lines[$idx]['line_total'] = null;
            $sourceLine = $sourceLines->get((int) $line['sales_invoice_line_id']);
            if ($sourceLine === null) {
                $message = __('refinement.source_line_not_found');
                $this->addError("lines.{$idx}.return_quantity", $message);
                $firstError ??= $message;

                continue;
            }

            $priorLinesForLine = $allPriorReturnLines->get($sourceLine->id, collect());
            $priorQty = BigDecimal::zero();
            foreach ($priorLinesForLine as $prev) {
                $priorQty = $priorQty->plus($prev->quantity);
            }
            $serverMaxReturnable = BigDecimal::max('0', BigDecimal::of($sourceLine->quantity)->minus($priorQty));
            $this->lines[$idx]['already_returned_quantity'] = (string) $priorQty;
            $this->lines[$idx]['max_returnable'] = (string) $serverMaxReturnable->toScale(6);
            $qtyStr = trim((string) $line['return_quantity']);
            if ($qtyStr === '' || $qtyStr === '0') {
                continue;
            }

            if (preg_match('/^\d{1,12}(?:\.\d{1,6})?$/D', $qtyStr) !== 1) {
                $message = __('sales.invalid_return_quantity');
                $this->addError("lines.{$idx}.return_quantity", $message);
                $firstError ??= $message;

                continue;
            }

            try {
                $qty = BigDecimal::of($qtyStr);
            } catch (\Throwable) {
                $message = __('sales.invalid_return_quantity');
                $this->addError("lines.{$idx}.return_quantity", $message);
                $firstError ??= $message;

                continue;
            }

            if (! $qty->isPositive()) {
                continue;
            }

            if ($qty->isGreaterThan($serverMaxReturnable)) {
                $message = __('sales.return_quantity_exceeds_remaining');
                $this->addError("lines.{$idx}.return_quantity", $message);
                $firstError ??= $message;

                continue;
            }

            if ($firstError !== null) {
                continue;
            }

            try {
                $lineAmounts = $salesReturnAmounts->calculateLine(
                    $sourceLine,
                    $qty,
                    $priorLinesForLine,
                    $invoice
                );
                $this->lines[$idx]['line_total'] = (string) $lineAmounts['total'];
                $returnSubtotal = $returnSubtotal->plus($lineAmounts['subtotal']);
                $returnDiscount = $returnDiscount->plus($lineAmounts['discount']);
                $returnTax = $returnTax->plus($lineAmounts['tax']);
                $returnTotal = $returnTotal->plus($lineAmounts['total']);
                $hasPositiveReturn = true;
            } catch (\Throwable) {
                $message = __('sales.return_calculation_failed');
                $this->addError("lines.{$idx}.return_quantity", $message);
                $firstError = $message;
            }
        }

        if ($firstError !== null) {
            $this->returnCalculationError = $firstError;
            $this->resetCalculatedTotals();

            return;
        }

        if (! $hasPositiveReturn) {
            $this->returnCalculationError = null;
            $this->resetCalculatedTotals();

            return;
        }

        $this->returnCalculationError = null;
        $this->hasReturnQuantities = $hasPositiveReturn;
        $this->returnSubtotal = (string) $returnSubtotal->toScale(6);
        $this->returnDiscount = (string) $returnDiscount->toScale(6);
        $this->returnTax = (string) $returnTax->toScale(6);
        $this->returnTotal = (string) $returnTotal->toScale(6);
        $this->postReturnTotal = (string) $preReturn->minus($returnTotal)->toScale(6);
    }

    private function resetCalculatedTotals(): void
    {
        $this->returnSubtotal = null;
        $this->returnDiscount = null;
        $this->returnTax = null;
        $this->returnTotal = null;
        $this->postReturnTotal = null;
        $this->hasReturnQuantities = false;
    }

    private function resetTotals(): void
    {
        $this->currencyCode = '';
        $this->preReturnTotal = null;
        $this->returnCalculationError = null;
        $this->resetCalculatedTotals();
    }

    public function save(
        bool $andPost,
        CreateSalesReturnDraftAction $createAction,
        PostSalesReturnAction $postAction
    ): mixed {
        $company = app(CompanyContext::class)->company();
        $user = auth()->user();

        if (! $user->hasPermissionTo('sales.return.create')) {
            abort(403, 'Unauthorized.');
        }

        if ($andPost && ! $user->hasPermissionTo('sales.return.post')) {
            abort(403, 'Unauthorized to post returns.');
        }

        $this->resetErrorBag();
        $this->validate([
            'sales_invoice_id' => ['required', 'integer', Rule::exists('sales_invoices', 'id')->where('company_id', $company->id)],
            'issue_date' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'lines' => ['exclude_if:sales_invoice_id,null', 'required', 'array', 'min:1'],
        ], [
            'sales_invoice_id.required' => __('sales.select_return_invoice'),
            'sales_invoice_id.exists' => __('return_workflow.unavailable'),
            'issue_date.required' => __('purchasing.return_date_required'),
            'lines.required' => __('sales.all_items_returned'),
        ], ['reason' => __('sales.return_reason'), 'issue_date' => __('sales.date')]);

        $return = $this->saveReturnOnce(SalesReturn::class, $this->draftPublicId, $andPost,
            [$this->sales_invoice_id, $this->issue_date, $this->reason, $this->notes],
            fn () => $this->persistReturn($company, $andPost, $createAction, $postAction));
        if ($return === null) {
            return null;
        }

        $destination = $user->can('sales.return.view')
            ? route('returns.show', $return->public_id)
            : $this->backUrl();
        if ($andPost && $return->isDraft()) {
            if (! $user->can('sales.return.view') || ! $user->can('sales.return.manage') || ! $user->can('sales.invoice.view')) {
                return redirect()->to($destination)->with('error', __('return_workflow.confirm_failed'));
            }
            $this->draftPublicId = $return->public_id;
            $this->recalculateTotals();
            $this->addError('lines', __('return_workflow.confirm_failed'));

            return null;
        }

        session()->flash('success', __($andPost ? 'return_workflow.confirmed' : 'return_workflow.saved'));

        return redirect()->to($destination);
    }

    private function persistReturn(Company $company, bool $andPost, CreateSalesReturnDraftAction $createAction, PostSalesReturnAction $postAction): ?SalesReturn
    {
        $user = auth()->user();
        $this->recalculateTotals();
        if ($this->getErrorBag()->isNotEmpty()) {
            return null;
        }

        $dtoLines = [];
        foreach ($this->lines as $idx => $line) {
            $qtyStr = trim((string) $line['return_quantity']);
            $qty = BigDecimal::of($qtyStr === '' ? '0' : $qtyStr);
            if ($qty->isPositive()) {
                $dtoLines[] = [
                    'sales_invoice_line_id' => (int) $line['sales_invoice_line_id'],
                    'quantity' => (string) $qty,
                ];
            }
        }

        if (empty($dtoLines)) {
            $this->addError('lines.0.return_quantity', __('return_workflow.enter_quantity'));

            return null;
        }

        $payload = [
            'sales_invoice_id' => (int) $this->sales_invoice_id,
            'issue_date' => $this->issue_date,
            'reason' => $this->reason,
            'notes' => $this->notes,
            'lines' => $dtoLines,
        ];

        $existing = $this->draftPublicId === null ? null : SalesReturn::where('company_id', $company->id)->where('public_id', $this->draftPublicId)->firstOrFail();
        try {
            $return = $createAction->execute($company, $user, $payload, $existing, new Ulid($this->returnRequestId));
        } catch (\InvalidArgumentException|InvalidQuantityException|ModelNotFoundException $e) {
            $this->recalculateTotals();
            if ($this->getErrorBag()->isEmpty()) {
                $this->addError('lines', __('return_workflow.save_failed'));
            }

            return null;
        }

        if ($andPost) {
            try {
                return $postAction->execute($return, $user);
            } catch (\InvalidArgumentException|\DomainException|ModelNotFoundException|InvalidInventoryMovementException|InvalidQuantityException|InvalidUnitConversionException) {
                return $return;
            }
        }

        return $return;
    }

    private function backUrl(): string
    {
        $user = auth()->user();
        if ($this->draftPublicId && $user->can('sales.return.view')) {
            return route('returns.show', $this->draftPublicId);
        }
        if ($this->originInvoice && $user->can('sales.invoice.view')) {
            return route('invoices.show', $this->originInvoice);
        }

        return route($user->can('sales.return.view') ? 'returns.index' : ($user->can('sales.invoice.view') ? 'invoices.index' : 'dashboard'));
    }

    public function render(CompanyContext $context): View
    {
        $company = $context->company();
        $user = auth()->user();

        $canPost = $user->hasPermissionTo('sales.return.post');

        $invoices = SalesInvoice::with('customer')
            ->where('company_id', $company->id)
            ->where('status', SalesInvoice::STATUS_POSTED)
            ->when($this->draftPublicId !== null, fn ($query) => $query->whereKey($this->sales_invoice_id))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get(['id', 'invoice_number', 'customer_id', 'issue_date', 'currency_code', 'grand_total_currency']);

        return view('livewire.pages.sales.return-form', [
            'invoices' => $invoices,
            'canPost' => $canPost,
            'backUrl' => $this->backUrl(),
        ]);
    }
}
