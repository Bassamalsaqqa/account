<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Models\LedgerAccount;
use App\Models\OpeningTradeItem;
use App\Models\PostingBatch;
use App\Models\PostingLine;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

final class TradeOpeningMatch
{
    public static function source(string $channel, string $key): string
    {
        return 'ai-'.$channel.':'.Str::after($key, 'assistant-record:');
    }

    /** @return Builder<OpeningTradeItem> */
    public static function items(int $company, string $key): Builder
    {
        return OpeningTradeItem::where('company_id', $company)->where(fn ($query) => $query
            ->where('idempotency_key', $key)->orWhere('idempotency_key', 'like', $key.':%')
            ->orWhereIn('source_identity', [self::source('web', $key), self::source('native', $key)]));
    }

    /** @param array<string,mixed> $terms */
    public static function verify(AssistantIdentity $who, string $action, array $terms, string $id, string $key, int $party, string $today): string
    {
        $company = $who->company->id;
        $items = self::items($company, $key)->limit(2)->lockForUpdate()->get();
        $item = $items->first();
        if (! $item || $items->count() !== 1 || $item->public_id !== $id || $item->idempotency_key !== $key
            || $item->source_identity !== self::source($who->channel, $key) || $item->created_by !== $who->actor->id
            || StockEvidence::exists($company, $key) || ! is_array($terms['form'] ?? null)) {
            throw AssistantFault::unavailable();
        }
        $form = TradeOpeningForm::normalize($action, $terms['form']);
        $customer = $action === 'customer.opening';
        $side = $customer ? 'customer' : 'vendor';
        $amount = (string) BigDecimal::of($form['amount'])->toScale(6);
        $payload = ['company_id' => $company, 'side' => $side, 'party_id' => $party, 'opening_date' => $form['opening_date'],
            'currency_code' => 'ILS', 'amount_currency' => $amount, 'exchange_rate' => '1.0000000000',
            'original_reference' => $form['original_reference'], 'due_date' => $form['due_date']];
        $snapshot = $item->party_snapshot;
        if (count($terms) !== 5 || ($terms['side'] ?? null) !== $side || ($terms['currency'] ?? null) !== 'ILS'
            || ($terms['direction'] ?? null) !== ($customer ? 'receivable' : 'payable')
            || count($terms['party']) !== 3 || ($terms['party']['code'] ?? null) !== $form['party_code']
            || $item->side !== $side || $item->customer_id !== ($customer ? $party : null) || $item->vendor_id !== ($customer ? null : $party)
            || $item->getRawOriginal('opening_date') !== $form['opening_date'] || $item->getRawOriginal('due_date') !== $form['due_date']
            || $item->original_reference !== $form['original_reference'] || $item->notes !== null || $item->currency_code !== 'ILS'
            || $item->amount_currency !== $amount || $item->carrying_value_base !== $amount || $item->exchange_rate !== '1.0000000000'
            || $item->idempotency_payload_hash !== hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR))
            || ($item->company_snapshot['id'] ?? null) !== $company || ($item->company_snapshot['base_currency_code'] ?? null) !== 'ILS'
            || ($snapshot['id'] ?? null) !== $party || ($snapshot['code'] ?? null) !== $form['party_code']
            || ! self::matchesLabel($snapshot, $terms['party']['label'] ?? null)) {
            throw AssistantFault::unavailable();
        }

        return self::journal($item, $today);
    }

    /** @param array<string,mixed> $snapshot */
    private static function matchesLabel(array $snapshot, mixed $label): bool
    {
        foreach (['name_ar', 'name_en'] as $field) {
            if (! array_key_exists($field, $snapshot) || ($snapshot[$field] !== null && ! is_string($snapshot[$field]))) {
                return false;
            }
        }
        foreach (['ar', 'en'] as $locale) {
            $name = $snapshot['name_'.$locale];
            if ($name !== null && $name !== '' && $label === $name) {
                return true;
            }
        }

        return ($snapshot['name_ar'] ?? '') === '' && ($snapshot['name_en'] ?? '') === '' && $label === $snapshot['code'];
    }

    public static function reversed(OpeningTradeItem $item, string $today): bool
    {
        // A reciprocal pair of IDs is insufficient evidence of an offset.
        return $item->isReversed() && $item->currency_code === 'ILS' && $item->exchange_rate === '1.0000000000'
            && $item->carrying_value_base === $item->amount_currency && self::journal($item, $today) === 'reversed';
    }

    private static function journal(OpeningTradeItem $item, string $today): string
    {
        $company = $item->company_id;
        $key = 'oti-gl:'.$item->id;
        $originals = PostingBatch::where('company_id', $company)->where(fn ($query) => $query
            ->where('idempotency_key', $key)->orWhere(fn ($source) => $source
            ->where('source_type', 'opening_trade_item')->where('source_id', $item->id)))
            ->limit(2)->lockForUpdate()->get();
        $original = $originals->first();
        if (! $original || $originals->count() !== 1 || $original->id !== $item->posting_batch_id
            || $original->idempotency_key !== $key || $original->source_type !== 'opening_trade_item' || $original->source_id !== $item->id
            || $original->posted_by !== $item->created_by || $original->reversal_of_id !== null || $original->status !== $item->status
            || $original->getRawOriginal('posting_date') > $today
            || $original->getRawOriginal('posting_date') !== $item->getRawOriginal('opening_date')) {
            throw AssistantFault::unavailable();
        }
        $control = $item->isCustomerSide() ? 'accounts_receivable' : 'accounts_payable';
        $offset = 'opening_balance_equity';
        $accounts = LedgerAccount::where('company_id', $company)->whereIn('system_key', [$control, $offset])
            ->lockForUpdate()->pluck('id', 'system_key');
        $route = $item->getAttribute('control_route');
        if (! $accounts->has([$control, $offset]) || ! is_array($route) || count($route) !== 4
            || ($route['control_account_key'] ?? null) !== $control || ($route['control_account_id'] ?? null) !== $accounts[$control]
            || ($route['offset_account_key'] ?? null) !== $offset || ($route['offset_account_id'] ?? null) !== $accounts[$offset]) {
            throw AssistantFault::unavailable();
        }
        $ids = $item->isCustomerSide() ? [$accounts[$control], $accounts[$offset]] : [$accounts[$offset], $accounts[$control]];
        self::lines($original, $ids, $item->amount_currency, false);

        $reverseKey = 'reversal-batch-'.$original->public_id;
        $reversals = PostingBatch::where('company_id', $company)->where(fn ($query) => $query
            ->where('reversal_of_id', $original->id)->orWhere('idempotency_key', $reverseKey)
            ->orWhere(fn ($source) => $source->where('source_type', 'reversal')->where('source_id', $original->id)))
            ->limit(2)->lockForUpdate()->get();
        if ($item->isPosted() && $reversals->isEmpty() && $original->reversed_by_batch_id === null
            && $item->reversal_posting_batch_id === null && $item->reversed_at === null
            && $item->reversed_by === null && $item->correction_reason === null) {
            return 'posted';
        }
        $reverse = $reversals->first();
        $item->setRelation('postingBatch', $original)->setRelation('reversalPostingBatch', $reverse);
        if (! $reverse || $reversals->count() !== 1 || ! $item->hasCanonicalReversal() || $reverse->id !== $item->reversal_posting_batch_id
            || $reverse->getRawOriginal('posting_date') > $today
            || $reverse->idempotency_key !== $reverseKey || $reverse->reversed_by_batch_id !== null
            || $item->reversed_at === null || $item->reversed_by === null || $item->reversed_by !== $reverse->posted_by
            || trim((string) $item->correction_reason) === ''
            || $reverse->description !== mb_substr('Reversal: Opening balance reversal: '.$item->correction_reason, 0, 512)) {
            throw AssistantFault::unavailable();
        }
        self::lines($reverse, $ids, $item->amount_currency, true);

        return 'reversed';
    }

    /** @param list<int> $accounts */
    private static function lines(PostingBatch $batch, array $accounts, string $amount, bool $reverse): void
    {
        $lines = PostingLine::where('company_id', $batch->company_id)->where('posting_batch_id', $batch->id)
            ->orderBy('line_number')->limit(3)->lockForUpdate()->get();
        if ($lines->count() !== 2 || $batch->posted_at === null || $batch->base_currency_code !== 'ILS'
            || $batch->transaction_currency_code !== 'ILS' || $batch->exchange_rate !== '1.0000000000') {
            throw AssistantFault::unavailable();
        }
        foreach ($lines as $index => $line) {
            $debit = ($index === 0) !== $reverse;
            if ($line->line_number !== $index + 1 || $line->ledger_account_id !== $accounts[$index]
                || $line->debit_base !== ($debit ? $amount : '0.000000') || $line->credit_base !== ($debit ? '0.000000' : $amount)
                || $line->transaction_currency_code !== 'ILS' || $line->transaction_amount !== $amount || $line->exchange_rate !== '1.0000000000') {
                throw AssistantFault::unavailable();
            }
        }
    }
}
