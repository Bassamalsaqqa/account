<?php

declare(strict_types=1);

namespace Tests\Feature\Phase7;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Sales\CreateMoneyAccountAction;
use App\Exceptions\IdempotencyConflictException;
use App\Models\ExpenseCategory;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use PHPUnit\Framework\Attributes\DataProvider;

final class CrossChannelPaymentTest extends PaymentRetryTestCase
{
    public static function payments(): iterable
    {
        foreach (self::SOURCES as $source) {
            foreach (['cash', 'bank', 'check'] as $method) {
                yield "$source via $method" => [$source, $method];
            }
        }
    }

    #[DataProvider('payments')]
    public function test_only_an_unchanged_retry_can_reuse_a_payment_key(string $source, string $method): void
    {
        $request = $this->paymentRequest($source, $method, 'lost-response');
        $posted = $this->submitPayment(...$request);
        $history = $this->paymentHistory();

        $this->assertTrue($posted->is($this->submitPayment(...$request)));
        $this->assertSame($history, $this->paymentHistory());

        foreach (['cash', 'bank', 'check'] as $retryMethod) {
            $amount = $retryMethod === $method ? '12.51' : '12.50';
            try {
                $this->submitPayment(...$this->paymentRequest($source, $retryMethod, 'lost-response', $amount));
                $this->fail("Duplicate $source accepted via $retryMethod after $method.");
            } catch (IdempotencyConflictException) {
                $this->assertSame($history, $this->paymentHistory());
            }
        }
    }

    public function test_a_check_and_other_source_types_can_share_a_key_in_either_order(): void
    {
        foreach (self::SOURCES as $index => $source) {
            $key = 'independent-'.$source;
            $this->submitPayment(...$this->paymentRequest(self::SOURCES[($index + 1) % 3], 'cash', $key));
            $this->submitPayment(...$this->paymentRequest($source, 'check', $key));
            $this->submitPayment(...$this->paymentRequest(self::SOURCES[($index + 2) % 3], 'bank', $key));
        }
        $this->assertDatabaseCount('checks', 3);
        $this->assertDatabaseCount('expenses', 3);
        $this->assertDatabaseCount('employee_advances', 3);
        $this->assertDatabaseCount('salary_payments', 3);
        $this->assertDatabaseCount('salary_payment_allocations', 3);
    }

    public function test_the_same_expense_keys_are_independent_across_companies(): void
    {
        $this->submitPayment(...$this->paymentRequest('expense', 'cash', 'cash-first'));
        $this->submitPayment(...$this->paymentRequest('expense', 'check', 'check-first'));

        app(CompanyContext::class)->clear();
        $this->owner = User::factory()->create();
        $this->company = app(CreateCompanyAction::class)->execute($this->owner, [
            'name_ar' => 'شركة أخرى', 'base_currency_code' => 'ILS',
        ]);
        $this->activate($this->owner);
        $this->operatingCategory = ExpenseCategory::where('code', 'electricity')->sole();
        foreach (['cash', 'bank'] as $type) {
            $account = app(CreateMoneyAccountAction::class)->execute($this->company, $this->owner, [
                'account_type' => $type, 'currency_code' => 'USD', 'name_ar' => 'حساب '.$type,
            ]);
            if ($type === 'cash') {
                $this->usdCashAccount = $account;
            } else {
                $this->usdBankAccount = $account;
            }
        }

        $this->submitPayment(...$this->paymentRequest('expense', 'check', 'cash-first'));
        $this->submitPayment(...$this->paymentRequest('expense', 'cash', 'check-first'));
        $this->assertDatabaseCount('checks', 2);
        $this->assertDatabaseCount('expenses', 4);
    }
}
