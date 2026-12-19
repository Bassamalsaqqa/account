<?php

declare(strict_types=1);

namespace Tests\Feature\Phase6;

use App\Livewire\Pages\Purchasing\PaymentForm as VendorPayment;
use App\Livewire\Pages\Sales\PaymentForm as CustomerReceipt;
use Livewire\Livewire;

final class PaymentCurrencyFeedbackTest extends Phase6TestCase
{
    public function test_only_a_cleared_amount_prompts_for_reentry_in_the_new_currency(): void
    {
        $this->assertSame($this->usdCashAccount->sort_order, $this->usdBankAccount->sort_order);

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $this->withSession(['locale' => $locale]);
            $notice = $locale === 'ar' ? 'تغيّرت العملة' : 'Currency changed';
            foreach ([VendorPayment::class, CustomerReceipt::class] as $form) {
                Livewire::test($form)
                    ->set('money_account_id', $this->ilsCashAccount->id)
                    ->assertDontSee($notice)
                    ->assertSeeHtml('wire:model.live.blur="amount"')
                    ->set('amount', '75.21')
                    ->set('money_account_id', $this->usdBankAccount->id)
                    ->assertSet('amount', '')
                    ->assertSet('currency_code', 'USD')
                    ->assertSet('exchange_rate', '')
                    ->assertSet('payment_method', 'bank_transfer')
                    ->assertSeeHtml('value="bank_transfer" selected')
                    ->assertSeeHtml('wire:model.live.blur="exchange_rate"')
                    ->assertSee($notice)
                    ->assertSeeHtml('role="status"')
                    ->set('amount', '19.55')
                    ->assertDontSee($notice)
                    ->assertSet('unallocatedAmount', '19.55')
                    ->assertSet('money_account_id', $this->usdBankAccount->id)
                    ->assertSeeHtml('-money_account_id-'.$this->usdBankAccount->id.'" selected')
                    ->set('exchange_rate', '3.6451234567')
                    ->set('money_account_id', $this->usdCashAccount->id)
                    ->assertSet('money_account_id', $this->usdCashAccount->id)
                    ->assertSeeHtml('-money_account_id-'.$this->usdCashAccount->id.'" selected')
                    ->assertSet('payment_method', 'cash')
                    ->assertSeeHtml('value="cash" selected')
                    ->assertSet('amount', '19.55')
                    ->assertSet('exchange_rate', '')
                    ->assertDontSee($notice);
            }
        }
    }
}
