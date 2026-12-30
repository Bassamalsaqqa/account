<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\Commands\SalesInvoiceCommands;
use App\Application\Platform\SupportViewContext;
use App\Application\Platform\TenantWriteAccess;
use App\Models\CommandReceipt;
use App\Models\CompanyMobileSetting;
use App\Models\InventoryBalance;
use App\Models\InventoryCostState;
use App\Models\InventoryLotBalance;
use App\Models\InventoryOperation;
use App\Models\LedgerAccount;
use App\Models\PlatformOperatorGrant;
use App\Models\PostingBatch;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\TaxRate;
use App\Services\Money\CurrencyMinorUnitsResolver;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final class InvoicePosting implements PostedRecord
{
    public const ACTIONS = ['sale.post_credit'];

    private ?string $executionHash = null;

    private ?string $proof = null;

    public function __construct(
        private readonly ExistingDrafts $sources,
        private readonly SalesDrafts $drafts,
        private readonly SalesInvoiceCommands $commands,
    ) {}

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (! in_array('sale.edit', $this->sources->available($who, $permissions, $viewOnly), true)
            || app(SupportViewContext::class)->active()
            || ($who->channel === 'native' && config('mobile.merchant_api_enabled') !== true)
            || PlatformOperatorGrant::where('user_id', $who->actor->id)->lockForUpdate()->value('active')
            || (! $viewOnly && (! RecordProfile::Posting->enabled() || ! in_array('sales.invoice.post', $permissions, true)))) {
            return [];
        }

        return self::ACTIONS;
    }

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): void
    {
        if (! in_array($action, $this->available($who, $who->lock(! $viewOnly), $viewOnly), true)) {
            throw new AuthorizationException;
        }
        if (! $viewOnly) {
            app(TenantWriteAccess::class)->assertWritable($who->company->id);
        }
    }

    public static function hasEvidence(int $company, string $key): bool
    {
        return CommandReceipt::where('company_id', $company)->where('idempotency_key', $key)->lockForUpdate()->first() !== null;
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    public function prepare(AssistantIdentity $who, string $action, array $form): array
    {
        if (count($form) !== 1 || ! is_string($form['source'] ?? null)) {
            throw new InvalidArgumentException;
        }

        return $this->preview($who, $action, $form['source'])[0];
    }

    /** Only deterministic evidence survives review. The token belongs to this transaction alone.
     *
     * @return array{array<string,mixed>,SalesInvoice,string}
     */
    private function preview(AssistantIdentity $who, string $action, string $source): array
    {
        $this->authorize($who, $action);
        $company = $who->company->id;
        $saved = $this->sources->forPosting($who, $source);
        $terms = $saved['terms'];
        $invoice = SalesInvoice::where('company_id', $company)->where('created_by', $who->actor->id)
            ->whereKey($saved['target_id'])->lockForUpdate()->first();
        if (! $invoice || $invoice->public_id !== $saved['record']['id'] || ! $invoice->isDraft()
            || $invoice->invoice_number !== null || $invoice->posted_at !== null || $invoice->posted_by !== null
            || ! BigDecimal::of($terms['total'])->isPositive()
            || CompanyMobileSetting::where('company_id', $company)->lockForUpdate()->value('walk_in_customer_id') === $invoice->customer_id
            || app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($who->company, 'ILS', lockForUpdate: true) !== 2
            || $invoice->paymentAllocations()->lockForUpdate()->first() || $invoice->returns()->lockForUpdate()->first()) {
            throw new InvalidArgumentException;
        }

        // Refuse partial history instead of replaying an existing stock or journal key.
        if ($invoice->lotAllocations()->lockForUpdate()->first()
            || InventoryOperation::where('company_id', $company)->where('idempotency_key', "sales_invoice_{$invoice->id}_stock")
                ->lockForUpdate()->first()
            || CommandReceipt::where('company_id', $company)->where('action', 'sales_invoice.execute')
                ->where(fn ($query) => $query->where('sales_invoice_id', $invoice->id)->orWhere('target_invoice_id', $invoice->id))
                ->lockForUpdate()->first()) {
            throw AssistantFault::unavailable();
        }
        foreach ([StockMovement::class => 'stock', PostingBatch::class => 'posting'] as $model => $suffix) {
            if ($model::where('company_id', $company)
                ->where(fn ($query) => $query->where(['source_type' => 'sales_invoice', 'source_id' => $invoice->id])
                    ->orWhere('idempotency_key', "sales_invoice_{$invoice->id}_{$suffix}"))->lockForUpdate()->first()) {
                throw AssistantFault::unavailable();
            }
        }

        $current = $this->drafts->prepare($who, 'sale.draft', $terms['form']);
        if ($current['terms'] !== $terms || SalesDrafts::receiptEvidence($current) !== $saved['evidence']) {
            throw AssistantFault::stale();
        }
        $lines = $current['private']['data']['lines'];
        $products = array_unique(array_column($lines, 'product_id'));
        $invoice->load(['lines.product', 'lines.productUnit.unit']);
        foreach ($invoice->lines as $line) {
            $product = $line->product;
            $unit = $line->productUnit?->unit;
            if (! $product?->track_stock || ! $unit || $product->sku !== $line->product_sku
                || $product->name_en !== $line->product_name_en || $product->name_ar !== $line->product_name_ar
                || $unit->name_en !== $line->unit_name_en || $unit->name_ar !== $line->unit_name_ar) {
                throw AssistantFault::stale();
            }
        }
        $stock = [];
        foreach ([InventoryBalance::class, InventoryLotBalance::class] as $model) {
            $stock[] = $model::where('company_id', $company)->where('warehouse_id', $invoice->warehouse_id)
                ->whereIn('product_id', $products)->orderBy('id')->lockForUpdate()->get()->map->getRawOriginal()->all();
        }
        $stock[] = InventoryCostState::where('company_id', $company)->whereIn('product_id', $products)
            ->orderBy('id')->lockForUpdate()->get()->map->getRawOriginal()->all();
        $accounts = $this->accounts($company, array_column($lines, 'tax_rate_id'));
        $preview = $this->commands->preview($invoice, $who->actor, $saved['draft_revision']);
        if (! $preview['can_execute'] || $preview['blockers'] !== [] || $preview['draft_revision'] !== $saved['draft_revision']
            || $preview['invoice']['public_id'] !== $invoice->public_id
            || ! BigDecimal::of($preview['totals']['grand_total_currency'])->isEqualTo($terms['total'])
            || count($preview['stock_availability']['products']) !== count($products)) {
            throw new InvalidArgumentException;
        }
        $warnings = array_column($preview['warnings'], 'code');
        $expected = match ($warnings[0] ?? null) {
            'credit_limit_exceeded', 'credit_limit_check_unavailable' => [$warnings[0]],
            default => [],
        };
        if ($terms['form']['due_date'] === null) {
            $expected[] = 'no_due_date';
        }
        if ($warnings !== $expected || count($warnings) !== count($preview['warnings'])) {
            throw new InvalidArgumentException;
        }

        $quote = ['action' => $action, 'terms' => [
            'source' => $saved['record'] + ['operation_ref' => $source],
            'invoice' => $terms, 'settlement' => 'deferred', 'paid' => '0.00', 'amount_due' => $terms['total'],
            'warnings' => $warnings,
        ], 'private' => [
            'source_receipt_digest' => $saved['receipt_digest'], 'source_revision' => $saved['source_revision'],
            'draft_revision' => $preview['draft_revision'], 'preview_revision' => $preview['preview_revision'],
            'dependencies' => hash('sha256', json_encode([$current['private']['dependencies'], $accounts, $stock], JSON_THROW_ON_ERROR)),
        ]];

        return [$quote, $invoice, $preview['confirmation_token']];
    }

    /** @param array<int,?int> $taxes */
    private function accounts(int $company, array $taxes): string
    {
        $keys = ['accounts_receivable', 'sales_revenue', 'tax_output', 'cogs', 'inventory'];
        $custom = TaxRate::where('company_id', $company)->whereIn('id', array_filter($taxes))
            ->whereNotNull('sales_tax_account_id')->lockForUpdate()->pluck('sales_tax_account_id')->unique();
        $rows = LedgerAccount::where('company_id', $company)->where('active', true)
            ->where(fn ($query) => $query->whereIn('system_key', $keys)->orWhereIn('id', $custom))
            ->orderBy('id')->lockForUpdate()->get();
        if (array_diff($keys, $rows->pluck('system_key')->all())
            || $custom->diff($rows->where('is_control', false)->pluck('id'))->isNotEmpty()) {
            throw new InvalidArgumentException;
        }

        return hash('sha256', json_encode($rows->map->getRawOriginal()->all(), JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,number:string}
     */
    public function post(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        $approval->consumePost($who, $quote, $key, RecordProfile::Posting);
        $this->proof = null;
        $this->executionHash = null;
        [$fresh, $invoice, $token] = $this->preview($who, $quote['action'], $quote['terms']['source']['operation_ref']);
        if ($fresh !== $quote || self::hasEvidence($who->company->id, $key)) {
            throw AssistantFault::stale();
        }
        $posted = $this->commands->execute($invoice, $who->actor, $token, $key);
        if (! $posted->is($invoice) || $posted->public_id !== $invoice->public_id || $posted->invoice_number === null
            || $this->commands->draftRevision($posted) !== $fresh['private']['draft_revision']
            || $posted->paymentAllocations()->lockForUpdate()->first() || $posted->returns()->lockForUpdate()->first()) {
            throw AssistantFault::unavailable();
        }
        $this->executionHash = hash('sha256', $invoice->id.'|'.$token);

        return ['id' => $posted->public_id, 'number' => $posted->invoice_number];
    }

    /** Seal in the private receipt after lifecycle has verified the command and all its effects.
     *
     * @return list<string>
     */
    public function receiptEvidence(): array
    {
        return [$this->proof ?? throw AssistantFault::unavailable()];
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     * @param  array<mixed>  $evidence
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, string $key, array $evidence = []): string
    {
        $executionHash = $this->executionHash;
        $this->executionHash = null;
        $this->proof = null;
        $this->authorize($who, $action, true);
        try {
            $source = $this->sources->postedSource($who, $terms['source']['operation_ref']);
            $proof = PostedInvoiceMatch::verify($who, $source, $terms, $record, $key, $executionHash);
            if ($executionHash === null && $evidence !== [$proof]) {
                throw AssistantFault::unavailable();
            }
            if ($executionHash !== null) {
                $this->proof = $proof;
            }

            return 'posted';
        } catch (InvalidArgumentException|AuthorizationException) {
            throw AssistantFault::unavailable();
        }
    }
}
