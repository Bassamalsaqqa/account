<?php

declare(strict_types=1);

namespace Tests\Feature\Phase9;

use App\Actions\Sales\CreateQuotationAction;
use App\Actions\Sales\PostCustomerPaymentAction;
use App\Actions\Sales\UpdateQuotationAction;
use App\Livewire\FinancialShareManager;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\PublicShare;
use App\Models\Quotation;
use App\Services\Sales\IssuedFinancialShares;
use App\Services\Sales\PublicShareService;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase5E\Phase5ETestCase;

final class ReviewedDisclosureTest extends Phase5ETestCase
{
    private function customer(): Customer
    {
        return Customer::create([
            'company_id' => $this->company->id, 'created_by' => $this->owner->id, 'active' => true,
            'name_ar' => 'عميل الكشف', 'name_en' => 'Statement customer',
        ]);
    }

    /** @return array{subjectType:string,subjectId:int,initialFrom:string,initialTo:string} */
    private function statement(Customer $customer): array
    {
        return [
            'subjectType' => PublicShare::SUBJECT_CUSTOMER_STATEMENT, 'subjectId' => $customer->id,
            'initialFrom' => '2026-03-01', 'initialTo' => '2026-03-31',
        ];
    }

    private function receipt(Customer $customer): CustomerPayment
    {
        return app(PostCustomerPaymentAction::class)->execute($this->company, auth()->user(), [
            'customer_id' => $customer->id, 'money_account_id' => $this->ilsCashAccount->id,
            'payment_date' => '2026-03-20', 'payment_method' => 'cash', 'amount' => '19.35',
            'exchange_rate' => '1', 'idempotency_key' => 'receipt-after-review',
        ]);
    }

    private function assertIssuances(int $count): void
    {
        $this->assertSame($count, PublicShare::count());
        $this->assertSame($count, DB::table('audit_events')->where('event_key', 'share.issued')->count());
    }

    /** @return list<array{string}> */
    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    #[DataProvider('locales')]
    public function test_receipt_between_review_and_issuance_requires_a_fresh_review_before_any_link_is_created(string $locale): void
    {
        app()->setLocale($locale);
        $this->owner->update(['locale' => $locale]);
        $this->activate($this->owner);
        $customer = $this->customer();
        $cashier = $this->customActor(['money.receipt.create']);
        $page = Livewire::test(FinancialShareManager::class, $this->statement($customer))
            ->set('locale', $locale)->set('password', 'statement-secret')
            ->call('toggleReview')->assertSeeHtml('sandbox=""')->assertDontSee('19.35 ILS');
        $key = $page->get('requestKey');

        // Interleave the cashier after component validation, immediately before the real issuance service.
        $receipt = null;
        $this->app->beforeResolving(PublicShareService::class, function () use ($customer, $cashier, &$receipt): void {
            if ($receipt === null) {
                $this->activate($cashier);
                try {
                    $receipt = $this->receipt($customer);
                } finally {
                    $this->activate($this->owner);
                }
            }
        });

        $page->call('create')->assertHasErrors('share')->assertSet('url', null)
            ->assertSet('requestKey', $key)->assertSet('password', 'statement-secret')
            ->assertSee(__('financial_documents.review_changed', [], $locale))
            ->assertViewHas('reviewHtml', null);
        $this->assertInstanceOf(CustomerPayment::class, $receipt);
        $this->assertIssuances(0);
        $numbers = DB::table('document_sequences')->orderBy('id')->get()->toJson();

        $page->call('loadHistory')->call('create')->assertHasErrors('share')->assertSet('url', null);
        $this->assertIssuances(0);
        $page->call('toggleReview')->assertHasNoErrors()
            ->assertViewHas('reviewHtml', fn ($html) => str_contains($html, $receipt->payment_number))
            ->call('create')->assertHasNoErrors()->assertSet('password', null);
        $this->assertIssuances(1);
        $share = PublicShare::sole();
        $this->assertSame($key, $share->request_key);
        $document = app(IssuedFinancialShares::class)->content($share);
        $this->assertSame($locale, $document->locale);
        $this->assertSame('2026-03-31', $document->document['to_date']);
        $this->assertSame('-19.35', $document->statement['currencies']['ILS']['closing_balance']);
        $this->assertSame($receipt->payment_number, $document->statement['currencies']['ILS']['entries'][0]['number']);
        $this->assertSame($numbers, DB::table('document_sequences')->orderBy('id')->get()->toJson());
    }

    public static function previewInterruptions(): array
    {
        return ['direct issue' => [false], 'draft then history' => [true]];
    }

    #[DataProvider('previewInterruptions')]
    public function test_changed_quotation_lines_with_the_same_total_block_issuance_and_an_unchanged_copy_can_be_reissued(bool $interrupted): void
    {
        $quote = app(CreateQuotationAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer()->id, 'issue_date' => '2026-03-15',
            'currency_code' => 'ILS', 'exchange_rate' => '1',
            'lines' => [['item_description' => 'Original line', 'quantity' => '1', 'unit_price' => '100']],
        ]);
        $quote->transition(Quotation::STATUS_SENT, $this->owner);
        $page = Livewire::test(FinancialShareManager::class, [
            'subjectType' => PublicShare::SUBJECT_QUOTATION, 'subjectId' => $quote->id,
        ])->call('toggleReview')->assertViewHas('reviewHtml', fn ($html) => str_contains($html, 'Original line'));

        $quote->transition(Quotation::STATUS_DRAFT, $this->owner);
        if ($interrupted) {
            $page->call('$refresh')->assertViewHas('preview', null)->assertSet('reviewing', false);
        }
        app(UpdateQuotationAction::class)->execute($quote, $this->owner, [
            'lines' => [['item_description' => 'Replacement line', 'quantity' => '2', 'unit_price' => '50']],
        ]);
        $quote->transition(Quotation::STATUS_SENT, $this->owner);

        if ($interrupted) {
            $page->call('loadHistory')->assertViewHas('reviewHtml', null);
        }
        $page->call('create')->assertHasErrors('share')->assertSee('100.00 ILS')->assertSet('url', null);
        $this->assertIssuances(0);
        $page->call('toggleReview')->assertViewHas('reviewHtml', fn ($html) => str_contains($html, 'Replacement line'))
            ->call('create')->assertHasNoErrors();
        $first = PublicShare::sole();
        $this->assertSame('Replacement line', app(IssuedFinancialShares::class)->content($first)->lines[0]['item_description']);
        $page->call('create')->assertHasNoErrors();
        $this->assertNotSame($first->public_id, $page->get('selectedShareId'));
        $this->assertTrue($first->fresh()->is_active);
        $this->assertIssuances(2);
    }

    public function test_password_entry_and_history_refresh_cannot_silently_accept_a_changed_party(): void
    {
        $customer = $this->customer();
        $page = Livewire::test(FinancialShareManager::class, $this->statement($customer))
            ->set('locale', 'en')->assertSee('Statement customer');
        $customer->update(['name_en' => 'Different party']);

        $page->set('password', 'statement-secret')->call('loadHistory')->call('create')
            ->assertHasErrors('share')->assertSet('url', null);
        $this->assertIssuances(0);
        $page->call('toggleReview')->assertViewHas('reviewHtml', fn ($html) => str_contains($html, 'Different party'))
            ->call('create')->assertHasNoErrors();
        $this->assertIssuances(1);
    }

    public function test_lost_acknowledgement_recovers_the_original_snapshot_but_it_cannot_approve_a_changed_reissue(): void
    {
        $customer = $this->customer();
        $page = Livewire::test(FinancialShareManager::class, $this->statement($customer))
            ->set('password', 'statement-secret')->call('toggleReview');
        $saved = app(PublicShareService::class)->createShare(
            $this->company, $this->owner, PublicShare::SUBJECT_CUSTOMER_STATEMENT, $customer->id,
            password: 'statement-secret', requestKey: $page->get('requestKey'),
            scope: ['locale' => $page->get('locale'), 'from' => '2026-03-01', 'to' => '2026-03-31'],
            lifetimeDays: $page->get('expiryDays'),
        );
        $receipt = $this->receipt($customer);
        $page->call('create')->assertHasNoErrors()->assertSet('url', $saved['url'])
            ->assertSet('selectedShareId', $saved['share']->public_id)->assertDontSee('19.35 ILS');
        $this->assertIssuances(1);

        $page->set('password', 'second-secret')->call('recover', $saved['share']->public_id)
            ->call('toggleReview')->assertViewHas('reviewHtml', fn ($html) => ! str_contains($html, $receipt->payment_number))
            ->call('create')->assertHasErrors('share')->assertSet('url', null);
        $this->assertIssuances(1);
        $page->call('toggleReview')->assertViewHas('reviewHtml', fn ($html) => str_contains($html, $receipt->payment_number))
            ->call('create')->assertHasNoErrors();
        $this->assertIssuances(2);
        $this->assertNotSame($saved['url'], $page->get('url'));
        $this->assertSame($saved['share']->encrypted_snapshot, $saved['share']->fresh()->encrypted_snapshot);
    }

    public function test_a_bundled_range_or_language_change_cannot_use_the_previous_preview(): void
    {
        $customer = $this->customer();
        foreach (['to' => '2026-04-01', 'locale' => 'en'] as $field => $value) {
            $manager = Livewire::test(FinancialShareManager::class, $this->statement($customer))
                ->set('locale', 'ar')->set('password', 'statement-secret')->instance();
            // Submit the new settings without an intervening render of that scope.
            $manager->{$field} = $value;
            $manager->create();
            $this->assertTrue($manager->getErrorBag()->has('share'));
            $this->assertIssuances(0);
        }
    }

    public function test_client_cannot_replace_the_server_review_proof(): void
    {
        $page = Livewire::test(FinancialShareManager::class, $this->statement($this->customer()));
        $this->assertNotEmpty($page->get('reviewProof'));
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('reviewProof', str_repeat('a', 64));
    }

    public function test_a_new_request_without_a_rendered_preview_fails_closed(): void
    {
        $manager = new FinancialShareManager;
        $manager->mount(PublicShare::SUBJECT_CUSTOMER_STATEMENT, $this->customer()->id);
        $manager->password = 'statement-secret';
        $manager->create();
        $this->assertTrue($manager->getErrorBag()->has('share'));
        $this->assertNull($manager->url);
        $this->assertIssuances(0);
    }
}
