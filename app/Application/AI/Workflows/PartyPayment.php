<?php

declare(strict_types=1);

namespace App\Application\AI\Workflows;

use App\Actions\Purchasing\PostVendorPaymentAction;
use App\Actions\Sales\PostCustomerPaymentAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\Reporting\Security\ReportingGuard;
use App\Models\CompanyCurrency;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\MoneyAccount;
use App\Models\Purchase;
use App\Models\SalesInvoice;
use App\Models\Vendor;
use App\Models\VendorPayment;
use App\Services\Money\CustomerPaymentHistory;
use App\Services\Purchasing\VendorFinancialRead;
use App\Services\Purchasing\VendorPaymentPostedIntegrityValidator;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class PartyPayment
{
    private const RECEIPT = 'customer.receipt';

    private const PAYMENT = 'vendor.payment';

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if ((! $viewOnly && $who->company->base_currency_code !== 'ILS') || ! in_array('money.cash.view', $permissions, true)) {
            return [];
        }
        $has = static fn (string $name): bool => in_array($name, $permissions, true);
        $kinds = [];
        if ($has('customers.view') && $has('money.receipt.view') && ($viewOnly || $has('money.receipt.create'))) {
            $kinds[] = self::RECEIPT;
        }
        if ($has('vendors.view') && VendorFinancialRead::matchesPermissions($has) && ($viewOnly || $has('money.vendor_payment.create'))) {
            $kinds[] = self::PAYMENT;
        }

        return $kinds;
    }

    private function authorize(AssistantIdentity $who, string $kind, bool $allocated, bool $viewOnly): void
    {
        if (! DB::transactionLevel()) {
            throw new AuthorizationException;
        }
        $required = [];
        if ($allocated) {
            $required[] = $kind === self::RECEIPT ? 'sales.invoice.view' : 'purchasing.purchase.view';
            if (! $viewOnly) {
                $required[] = $kind === self::RECEIPT ? 'money.receipt.allocate' : 'money.vendor_payment.allocate';
            }
        }
        $permissions = app(ReportingGuard::class)->readPermissions($who->company, $who->actor, $required);
        if (! in_array($kind, $this->available($who, $permissions, $viewOnly), true)) {
            throw new AuthorizationException;
        }
    }

    /** @return array<string, mixed>|null */
    public function prepare(AssistantIdentity $who, string $text): ?array
    {
        $input = PartyPaymentInput::parse($text);
        if (! $input) {
            return null;
        }
        $this->authorize($who, $input->kind, $input->invoice !== null, false);
        $receipt = $input->kind === self::RECEIPT;
        $company = $who->company;
        $date = now($company->timezone)->toDateString();
        $partyKey = $receipt ? 'customer_id' : 'vendor_id';
        $parties = ($receipt ? Customer::query() : Vendor::query())->where('company_id', $company->id)
            ->where(fn ($q) => $q->where('name_en', $input->party)->orWhere('name_ar', $input->party))
            ->limit(2)->lockForUpdate()->get();
        $party = $parties->first();
        if ($parties->count() !== 1 || ! $party || ! $party->active
            || ! in_array($input->party, [$party->name_en, $party->name_ar], true)) {
            throw new InvalidArgumentException;
        }
        $accounts = MoneyAccount::where('company_id', $company->id)->where('account_type', 'cash')
            ->where('currency_code', 'ILS')
            ->where(fn ($q) => $q->where('name_en', $input->account)->orWhere('name_ar', $input->account))
            ->limit(2)->lockForUpdate()->get();
        $account = $accounts->first();
        if ($accounts->count() !== 1 || ! $account || ! $account->is_active
            || ! in_array($input->account, [$account->name_en, $account->name_ar], true)
            || ! CompanyCurrency::where('company_id', $company->id)->where('currency_code', 'ILS')
                ->where('enabled', true)->lockForUpdate()->first()) {
            throw new InvalidArgumentException;
        }
        $allocations = [];
        $command = [
            $partyKey => $party->id, 'money_account_id' => $account->id, 'payment_date' => $date,
            'payment_method' => 'cash', 'amount' => $input->amount, 'exchange_rate' => '1', 'allocations' => [],
        ];
        if ($input->invoice !== null) {
            $number = $receipt ? 'invoice_number' : 'purchase_number';
            $invoices = ($receipt ? SalesInvoice::query() : Purchase::query())
                ->where('company_id', $company->id)->where($partyKey, $party->id)
                ->where($number, $input->invoice)->where('currency_code', 'ILS')
                ->whereDate($receipt ? 'issue_date' : 'purchase_date', '<=', $date)
                ->limit(2)->lockForUpdate()->get();
            $invoice = $invoices->first();
            if ($invoices->count() !== 1 || ! $invoice || ! $invoice->isPosted()
                || $invoice->getAttribute($number) !== $input->invoice) {
                throw new InvalidArgumentException;
            }
            $due = $invoice->calculateOutstanding();
            if ($due->isLessThan($input->amount) || $due->stripTrailingZeros()->getScale() > 2) {
                throw new InvalidArgumentException;
            }
            $allocations[] = ['id' => $invoice->public_id, 'label' => $input->invoice,
                'amount' => $input->amount, 'outstanding' => (string) $due->toScale(2)];
            $command['allocations'][] = [
                ($receipt ? 'sales_invoice_id' : 'purchase_id') => $invoice->id, 'allocated_amount' => $input->amount,
            ];
        }

        return [
            'kind' => $input->kind,
            'terms' => [
                'direction' => $receipt ? 'in' : 'out', 'amount' => $input->amount, 'currency' => 'ILS', 'date' => $date,
                'account' => ['id' => $account->public_id, 'label' => $input->account],
                'counterparty' => ['id' => $party->public_id, 'label' => $input->party],
                'description' => $input->arabic ? ($receipt ? 'قبض نقدي من عميل' : 'دفع نقدي لمورد')
                    : ($receipt ? 'Cash receipt from customer' : 'Cash payment to supplier'),
                'allocations' => $allocations, 'unallocated' => $allocations === [] ? $input->amount : '0.00',
            ],
            'private' => ['command' => $command, 'ledger' => $account->ledger_account_id,
                'party_revision' => $party->getRawOriginal('updated_at'), 'account_revision' => $account->getRawOriginal('updated_at')],
        ];
    }

    /**
     * @param  array<string, mixed>  $quote
     * @return array{id:string, number:string}
     */
    public function post(AssistantIdentity $who, array $quote, string $key, WorkflowApproval $approval): array
    {
        $approval->consume($who, $quote, $key);
        $this->authorize($who, $quote['kind'], $quote['terms']['allocations'] !== [], false);
        $scope = ['company_id' => $who->company->id, 'idempotency_key' => $key];
        if (CustomerPayment::where($scope)->lockForUpdate()->first() || VendorPayment::where($scope)->lockForUpdate()->first()) {
            throw new InvalidArgumentException;
        }
        $data = ['idempotency_key' => $key] + $quote['private']['command'];
        $payment = $quote['kind'] === self::RECEIPT
            ? app(PostCustomerPaymentAction::class)->execute($who->company, $who->actor, $data)
            : app(PostVendorPaymentAction::class)->execute($who->company, $who->actor, $data);
        $document = ['id' => $payment->public_id, 'number' => $payment->payment_number];
        $this->verify($who, $quote['kind'], $quote['terms'], $document, $key);

        return $document;
    }

    /**
     * @param  array<string, mixed>  $terms
     * @param  array<string, string>  $document
     */
    public function verify(AssistantIdentity $who, string $kind, array $terms, array $document, string $key): string
    {
        $this->authorize($who, $kind, $terms['allocations'] !== [], true);
        $receipt = $kind === self::RECEIPT;
        $companyId = $who->company->id;
        $payment = ($receipt ? CustomerPayment::query() : VendorPayment::query())
            ->where('company_id', $companyId)->where('idempotency_key', $key)->lockForUpdate()->first();
        if (! $payment || $payment->idempotency_key !== $key || $payment->created_by !== $who->actor->id
            || $payment->public_id !== $document['id'] || $payment->payment_number !== $document['number']
            || trim($document['number']) === '' || mb_strlen($document['number']) > 120
            || ! $payment->posting_batch_id || $payment->payment_method !== 'cash'
            || $payment->getRawOriginal('payment_date') !== $terms['date'] || $terms['direction'] !== ($receipt ? 'in' : 'out')
            || $payment->currency_code !== 'ILS' || $terms['currency'] !== 'ILS'
            || ! BigDecimal::of($payment->amount)->isEqualTo($terms['amount'])
            || ! BigDecimal::of($payment->exchange_rate)->isEqualTo(1)
            || ! MoneyAccount::withTrashed()->where('company_id', $companyId)->whereKey($payment->money_account_id)
                ->where('public_id', $terms['account']['id'])->exists()
            || ! ($receipt ? Customer::withTrashed() : Vendor::withTrashed())->where('company_id', $companyId)
                ->whereKey($payment->getAttribute($receipt ? 'customer_id' : 'vendor_id'))
                ->where('public_id', $terms['counterparty']['id'])->exists()) {
            throw new InvalidArgumentException;
        }
        if ($payment instanceof CustomerPayment) {
            app(CustomerPaymentHistory::class)->validate($payment);
        } else {
            app(VendorPaymentPostedIntegrityValidator::class)->validate($payment);
        }

        // Later applications of on-account credit do not change the original instruction.
        $rows = $payment->allocations()->whereNull('application_event_id')->get();
        if ($rows->count() !== count($terms['allocations']) || $rows->count() > 1
            || $terms['unallocated'] !== ($rows->isEmpty() ? $terms['amount'] : '0.00')) {
            throw new InvalidArgumentException;
        }
        foreach ($rows as $row) {
            $allocation = $terms['allocations'][0];
            if ($allocation['amount'] !== $terms['amount'] || ! BigDecimal::of($row->allocated_amount)->isEqualTo($allocation['amount'])
                || ! ($receipt ? SalesInvoice::query() : Purchase::query())->where('company_id', $companyId)
                    ->whereKey($row->getAttribute($receipt ? 'sales_invoice_id' : 'purchase_id'))
                    ->where('public_id', $allocation['id'])->where($receipt ? 'invoice_number' : 'purchase_number', $allocation['label'])->exists()) {
                throw new InvalidArgumentException;
            }
        }

        return $payment->is_reversed ? 'reversed' : 'posted';
    }
}
