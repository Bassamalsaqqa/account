<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\Commands\ImmediatePurchaseCommands;
use App\Application\Platform\SupportViewContext;
use App\Models\InventoryBalance;
use App\Models\InventoryCostState;
use App\Models\LedgerAccount;
use App\Models\PlatformOperatorGrant;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\TaxRate;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Purchasing\PurchaseDraftBuilder;
use Brick\Math\BigDecimal;
use InvalidArgumentException;

final class PurchaseReceiving extends DocumentPosting
{
    public const ACTIONS = ['purchase.receive_unpaid'];

    public function __construct(
        private readonly PurchaseEdits $sources,
        private readonly ImmediatePurchaseCommands $commands,
    ) {}

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (! $this->sources->available($who, $permissions, $viewOnly)
            || app(SupportViewContext::class)->active()
            || PlatformOperatorGrant::where('user_id', $who->actor->id)->lockForUpdate()->value('active')
            || (! $viewOnly && (! RecordProfile::Receiving->enabled() || ! in_array('purchasing.purchase.post', $permissions, true)))) {
            return [];
        }

        return self::ACTIONS;
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array<string,mixed>
     */
    public function prepare(AssistantIdentity $who, string $action, array $form): array
    {
        if (count($form) !== 2 || ! is_string($form['source'] ?? null) || ($form['received_in_full'] ?? null) !== true) {
            throw new InvalidArgumentException;
        }

        return $this->preview($who, $action, $form['source'])[0];
    }

    /** @return array{array<string,mixed>,Purchase,string} */
    private function preview(AssistantIdentity $who, string $action, string $source): array
    {
        $this->authorize($who, $action);
        $loaded = $this->sources->forReceiving($who, $source);
        $purchase = $loaded['purchase'];
        $invoice = $loaded['original']['terms'];
        $total = BigDecimal::of($invoice['total']);
        if ($total->isNegative() || $purchase->getRawOriginal('idempotency_key') !== null
            || $purchase->getRawOriginal('request_hash') !== null || $purchase->returns()->lockForUpdate()->first()
            || app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($who->company, 'ILS', lockForUpdate: true) !== 2) {
            throw new InvalidArgumentException;
        }
        PostedPurchaseMatch::assertUnposted($purchase);
        $purchase->load(['landedCostAllocations' => fn ($query) => $query->lockForUpdate()]);
        $revision = app(PurchaseDraftBuilder::class)->revision($purchase);
        $dependencies = $this->dependencies($purchase, $loaded['original']['private']);
        $preview = $this->commands->preview($purchase, $who->actor, ['mode' => 'unpaid'], $revision);
        if (! $preview['can_execute'] || $preview['blockers'] !== [] || ! $preview['purchase']->is($purchase)
            || $preview['settlement'] !== ['mode' => 'unpaid', 'outstanding_purchase_amount' => (string) $total->toScale(6)]) {
            throw new InvalidArgumentException;
        }

        return [['action' => $action, 'terms' => [
            'source' => $loaded['source'], 'invoice' => $invoice, 'received_in_full' => true,
            'settlement' => 'unpaid', 'paid' => '0.00', 'amount_due' => $invoice['total'],
        ], 'private' => ['source_receipt_digest' => $loaded['receipt_hash'], 'draft_revision' => $revision,
            'dependencies' => $dependencies]], $purchase, $preview['confirmation_token']];
    }

    /** @param array<string,mixed> $original */
    private function dependencies(Purchase $purchase, array $original): string
    {
        $company = $purchase->company_id;
        $products = $purchase->lines->pluck('product_id')->unique();
        $eligible = Product::where('company_id', $company)->whereKey($products->all())->where('track_stock', true)
            ->where('track_expiry', false)->lockForUpdate()->pluck('id');
        if ($products->diff($eligible)->isNotEmpty()) {
            throw new InvalidArgumentException;
        }
        $balances = InventoryBalance::where('company_id', $company)->where('warehouse_id', $purchase->warehouse_id)
            ->whereIn('product_id', $products)->orderBy('id')->lockForUpdate()->get();
        $costs = InventoryCostState::where('company_id', $company)->whereIn('product_id', $products)
            ->orderBy('id')->lockForUpdate()->get();
        $custom = TaxRate::where('company_id', $company)->whereIn('id', $purchase->lines->pluck('tax_rate_id')->filter())
            ->whereNotNull('purchase_tax_account_id')->lockForUpdate()->pluck('purchase_tax_account_id')->unique();
        $keys = ['inventory', 'accounts_payable'];
        if ($custom->isNotEmpty()) {
            $keys[] = 'tax_input';
        }
        $accounts = LedgerAccount::where('company_id', $company)->where('active', true)
            ->where(fn ($query) => $query->whereIn('system_key', $keys)->orWhereIn('id', $custom))
            ->orderBy('id')->lockForUpdate()->get();
        if (array_diff($keys, $accounts->pluck('system_key')->all()) || $custom->diff($accounts->modelKeys())->isNotEmpty()) {
            throw new InvalidArgumentException;
        }

        return hash('sha256', json_encode([$original, $purchase->getRawOriginal(), $purchase->lines->map->getRawOriginal(),
            $balances->map->getRawOriginal(), $costs->map->getRawOriginal(), $accounts->map->getRawOriginal()], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{array{id:string,number:string}, string}
     */
    protected function issue(AssistantIdentity $who, array $quote, string $key): array
    {
        [$fresh, $purchase, $token] = $this->preview($who, $quote['action'], $quote['terms']['source']['operation_ref']);
        if ($fresh !== $quote || self::hasEvidence($who->company->id, $key) || StockEvidence::exists($who->company->id, $key)) {
            throw AssistantFault::stale();
        }
        $result = $this->commands->execute($purchase, $who->actor, $token, $key);
        $posted = $result['purchase'];
        if ($result['payment'] !== null || ! $posted->is($purchase) || $posted->public_id !== $purchase->public_id
            || $posted->purchase_number === null || $posted->paymentAllocations()->lockForUpdate()->first()
            || $posted->returns()->lockForUpdate()->first()) {
            throw AssistantFault::unavailable();
        }

        return [['id' => $posted->public_id, 'number' => $posted->purchase_number], hash('sha256', $purchase->id.'|'.$token)];
    }

    protected function verify(AssistantIdentity $who, string $source, array $terms, array $record, string $key, ?string $executionHash): PostingProof
    {
        return PostedPurchaseMatch::verify($who, $this->sources->postedSource($who, $source), $terms, $record, $key, $executionHash);
    }
}
