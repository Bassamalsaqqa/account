<?php

declare(strict_types=1);

namespace App\Application\AI\Sales;

use App\Application\AI\Operations\SaleConfirmation;
use App\Application\Commands\ImmediateSaleCommands;
use App\Application\Commands\SalesInvoiceCommands;
use App\Domain\Inventory\Exceptions\InvalidQuantityException;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Models\Company;
use App\Models\User;
use App\Support\Mobile\Contract\CanonicalJsonSerializer;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class SaleQuote
{
    public function __construct(private SalePricing $pricing) {}

    /** @return array<string,mixed> */
    public function start(Company $company, User $actor, string $text): array
    {
        $input = app(PartialSaleText::class)->parse($text);

        return DB::transaction(fn () => $this->pricing->build($company, $actor, $input));
    }

    /** @param array<string,mixed> $quote
     * @param  array<string,mixed>  $change
     * @return array<string,mixed>
     */
    public function revise(Company $company, User $actor, array $quote, array $change): array
    {
        return DB::transaction(function () use ($company, $actor, $quote, $change) {
            $input = $quote['private']['input'];
            $kind = $change['kind'] ?? null;
            if ($kind !== 'refresh' && isset($quote['terms'])) {
                $this->recheck($company, $actor, $quote);
            }
            if (isset($quote['choice'])) {
                if ($kind !== 'refresh') {
                    $id = $input['choices'][$change['choice_ref'] ?? ''] ?? null;
                    if ($kind !== 'choose' || ! $id) {
                        throw new InvalidArgumentException('Choose a current option.');
                    }
                    $input['selected'][$input['pending']] = $id;
                    unset($input['pending'], $input['choices']);
                }
            } elseif ($kind === 'set_cash_received') {
                $input['cash'] = $this->amount($change['cash_received'] ?? null);
            } elseif ($kind !== 'refresh') {
                $this->editLine($quote, $input, $change);
            }
            foreach ($input['lines'] as $i => $line) {
                unset($input['lines'][$i]['token']);
            }
            $next = $this->pricing->build($company, $actor, $input, $kind === 'refresh');
            if (isset($quote['terms'], $next['terms'])) {
                $next['changes'] = $this->changes($quote, $next);
            }

            return $next;
        });
    }

    /** @param array<string,mixed> $quote
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $change
     */
    private function editLine(array $quote, array &$input, array $change): void
    {
        foreach ($quote['terms']['lines'] as $i => $line) {
            if (($change['kind'] ?? null) === 'choose' && isset($line['offer'])
                && $line['offer']['choice_ref'] === ($change['choice_ref'] ?? null)) {
                $input['lines'][$i]['basis'] = ['kind' => 'selected_prior'];
                $input['lines'][$i]['source_id'] = $quote['private']['lines'][$i]['source_id'];

                return;
            }
            if ($line['line_ref'] !== ($change['line_ref'] ?? null)) {
                continue;
            }
            if ($change['kind'] === 'set_unit_price') {
                $input['lines'][$i]['basis'] = ['kind' => 'manual'];
                $input['lines'][$i]['price'] = $this->amount($change['unit_price'] ?? null);

                return;
            }
            if ($change['kind'] === 'set_quantity' && is_string($change['quantity'] ?? null)
                && preg_match('/^(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,6})?$/D', $change['quantity'])) {
                $input['lines'][$i]['quantity'] = $change['quantity'];

                return;
            }
        }
        throw new InvalidArgumentException('Choose a current line and a supported change.');
    }

    private function amount(mixed $amount): string
    {
        if (! is_string($amount) || ! preg_match('/^(?:0|[1-9][0-9]{0,13})\.[0-9]{2}$/D', $amount)) {
            throw new InvalidArgumentException('Specify a two-place amount.');
        }

        return $amount;
    }

    /** @param array<string,mixed> $old
     * @param  array<string,mixed>  $new
     * @return list<string>
     */
    private function changes(array $old, array $new): array
    {
        $changed = [];
        foreach ($new['terms']['lines'] as $i => $line) {
            $prior = $old['terms']['lines'][$i];
            foreach (['unit_price', 'quantity'] as $field) {
                if ($line[$field] !== $prior[$field]) {
                    $changed[] = $field;
                }
            }
            if ($line['basis'] != $prior['basis'] || ($line['offer']['source'] ?? null) != ($prior['offer']['source'] ?? null)) {
                $changed[] = 'source';
            }
        }
        foreach (['cash_received', 'total', 'due'] as $field) {
            if ($old['terms'][$field] !== $new['terms'][$field]) {
                $changed[] = $field;
            }
        }
        if ($old['private']['availability'] !== $new['private']['availability']
            || $old['private']['allocations'] != $new['private']['allocations']) {
            $changed[] = 'availability';
        }

        foreach (['company', 'actor', 'customer', 'warehouse', 'cash_account', 'business_date'] as $field) {
            if ($old['terms'][$field] != $new['terms'][$field]) {
                $changed[] = 'terms';
            }
        }

        return array_values(array_unique($changed));
    }

    /** @param array<string,mixed> $quote */
    public function recheck(Company $company, User $actor, array $quote): void
    {
        if (DB::transactionLevel() < 1 || ! isset($quote['terms'])) {
            throw new LogicException('A locked review is required.');
        }
        try {
            $fresh = $this->pricing->build($company, $actor, $quote['private']['input']);
        } catch (InvalidArgumentException|InvalidQuantityException|InvalidUnitConversionException|ModelNotFoundException $e) {
            throw new StaleQuote(previous: $e);
        }
        unset($fresh['changes'], $quote['changes']);
        if (CanonicalJsonSerializer::serialize($fresh) !== CanonicalJsonSerializer::serialize($quote)) {
            throw new StaleQuote;
        }
    }

    /** @param array<string,mixed> $quote
     * @return array<string,string>
     */
    public function post(Company $company, User $actor, array $quote, string $requestKey, SaleConfirmation $approval): array
    {
        $approval->consume($company, $actor, $quote, $requestKey);
        $this->recheck($company, $actor, $quote);
        $private = $quote['private'];
        $terms = $quote['terms'];
        $lines = [];
        foreach ($terms['lines'] as $index => $line) {
            $detail = $private['lines'][$index];
            $lines[] = ['product_id' => $detail['product_id'], 'product_unit_id' => $detail['product_unit_id'],
                'item_description' => $line['product']['label'], 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price']];
        }
        $draft = app(SalesInvoiceCommands::class)->create($company, $actor, [
            'customer_id' => $private['customer_id'], 'warehouse_id' => $private['warehouse_id'], 'currency_code' => $terms['currency'],
            'exchange_rate' => '1', 'issue_date' => $private['issue_date'], 'document_locale' => $private['document_locale'], 'lines' => $lines,
        ], 'assistant-draft:'.$requestKey);
        $command = app(ImmediateSaleCommands::class);
        $review = $command->preview($draft, $actor, [
            'mode' => 'partial', 'payment_method' => 'cash', 'money_account_id' => $private['money_account_id'],
            'payment_date' => $private['payment_date'], 'exchange_rate' => '1', 'amount' => $terms['cash_received'],
            'invoice_amount' => $terms['cash_received'],
        ]);
        if (! $review['can_execute'] || ! BigDecimal::of($draft->grand_total_currency)->isEqualTo($terms['total'])
            || ! BigDecimal::of($review['settlement']['outstanding_invoice_amount'])->isEqualTo($terms['due'])) {
            throw new StaleQuote;
        }
        $result = $command->execute($draft, $actor, $review['confirmation_token'], 'assistant-sale:'.$requestKey);
        $invoice = $result['invoice'];
        $payment = $result['payment'] ?? throw new LogicException('Missing canonical payment.');

        return ['invoice_id' => $invoice->public_id, 'invoice_number' => $invoice->invoice_number,
            'payment_id' => $payment->public_id, 'payment_receipt_number' => $payment->payment_number,
            'posted_at' => $invoice->posted_at->utc()->format('Y-m-d\TH:i:s\Z')];
    }
}
