<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Actions\Sales\CreateQuotationAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Records\QuotationStatus;
use App\Application\Platform\SupportViewContext;
use App\Models\ProductUnit;
use App\Models\Quotation;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AssistantWebFixture;
use Tests\TestCase;

final class AssistantQuotationStatusTest extends TestCase
{
    use AssistantWebFixture;
    use RefreshDatabase;

    private AssistantIdentity $who;

    private QuotationStatus $service;

    private Quotation $quotation;

    /** @var array{quotation_number:string} */
    private array $form;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWebAssistant();
        $this->actingAs($this->owner);
        request()->setUserResolver(fn () => $this->owner);
        request()->setLaravelSession(session()->driver());
        $this->who = AssistantIdentity::http(request());
        $this->service = app(QuotationStatus::class);
        $today = today($this->company->timezone)->toDateString();
        $this->quotation = app(CreateQuotationAction::class)->execute($this->company, $this->owner, [
            'customer_id' => $this->customer->id, 'currency_code' => 'ILS', 'exchange_rate' => '1',
            'issue_date' => $today, 'expiry_date' => $today, 'document_locale' => 'en',
            'include_product_images' => false,
            'lines' => [[
                'product_id' => $this->products[0]->id,
                'product_unit_id' => ProductUnit::where('company_id', $this->company->id)
                    ->where('product_id', $this->products[0]->id)->where('is_default_sale', true)->value('id'),
                'item_description' => 'A4 paper', 'quantity' => '2', 'unit_price' => '25.00',
            ]],
        ]);
        $this->form = ['quotation_number' => $this->quotation->quotation_number];
    }

    /** @return array<string,mixed> */
    private function review(string $action): array
    {
        return $this->service->prepare($this->who, $action, $this->form);
    }

    private function invalid(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('Unexpectedly allowed this quotation review.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_exact_selector_and_only_valid_source_states(): void
    {
        $this->freezeTime();
        foreach (['00042', 'Qt-00105', str_repeat('Q', 64)] as $selector) {
            self::assertSame(['quotation_number' => $selector], QuotationStatus::normalize(['quotation_number' => $selector]));
        }
        $number = $this->form['quotation_number'];
        foreach ([[], ['quotation_number' => 42], ['quotation_number' => ' '.$number], ['quotation_number' => $number."\u{202e}"],
            ['quotation_number' => str_repeat('a', 65)], $this->form + ['status' => 'sent']] as $form) {
            $this->invalid(fn () => QuotationStatus::normalize($form));
        }
        $this->invalid(fn () => $this->service->prepare($this->who, 'quotation.mark_sent', ['quotation_number' => strtolower($number)]));
        foreach (['quotation.reopen', 'quotation.accept', 'quotation.reject'] as $action) {
            $this->invalid(fn () => $this->review($action));
        }
        $this->quotation->transition('sent', $this->owner);
        $this->invalid(fn () => $this->review('quotation.mark_sent'));
        $review = $this->review('quotation.accept');
        $this->quotation->transition('draft', $this->owner);
        $this->quotation->transition('sent', $this->owner);
        $again = $this->review('quotation.accept');
        self::assertNotSame($review['private']['revision'], $again['private']['revision']);
        self::assertSame(QuotationStatus::receiptEvidence($review), QuotationStatus::receiptEvidence($again));
        $this->quotation->transition('accepted', $this->owner);
        foreach (QuotationStatus::ACTIONS as $action) {
            $this->invalid(fn () => $this->review($action));
        }
    }

    public function test_expiry_allows_correction_and_rejection_only(): void
    {
        $this->travel(2)->days();
        $this->invalid(fn () => $this->review('quotation.mark_sent'));
        $this->quotation->transition('sent', $this->owner);
        $this->invalid(fn () => $this->review('quotation.accept'));
        self::assertSame('draft', $this->review('quotation.reopen')['terms']['after_status']);
        self::assertSame('rejected', $this->review('quotation.reject')['terms']['after_status']);
    }

    public function test_separate_grants_and_current_authority(): void
    {
        $view = ['customers.view', 'sales.quote.view'];
        $work = [...$view, 'ai.assistant.use', 'ai.sales.use'];
        self::assertSame(QuotationStatus::ACTIONS, $this->service->available($this->who, $view, true));
        self::assertSame([], $this->service->available($this->who, $work));
        self::assertSame(['quotation.mark_sent'], $this->service->available($this->who, [...$work, 'sales.quote.send']));
        self::assertSame(['quotation.reopen', 'quotation.accept', 'quotation.reject'], $this->service->available($this->who, [...$work, 'sales.quote.edit']));
        $this->owner->roles()->firstOrFail()->revokePermissionTo('sales.quote.send');
        $this->expectException(AuthorizationException::class);
        $this->review('quotation.mark_sent');
    }

    public function test_identity_without_current_company_is_denied(): void
    {
        app(CompanyContext::class)->clear();
        $this->expectException(AuthorizationException::class);
        $this->review('quotation.mark_sent');
    }

    public function test_support_view_cannot_discover_or_prepare_even_with_a_prior_identity(): void
    {
        app(SupportViewContext::class)->activate([]);
        self::assertSame([], $this->service->available($this->who, ['customers.view', 'sales.quote.view'], true));
        $this->expectException(AuthorizationException::class);
        $this->review('quotation.mark_sent');
    }

    public function test_receipt_retains_snapshot_and_detects_private_changes(): void
    {
        $this->customer->update(['name_en' => 'New name']);
        $review = $this->review('quotation.mark_sent');
        $terms = $review['terms'];
        self::assertSame('Al Nada Books', $terms['customer']['label']);
        self::assertSame('50.00', $terms['total']);
        self::assertSame('status_only_no_contact', $terms['effect']);
        self::assertSame('draft', $terms['before_status']);
        self::assertSame('sent', $terms['after_status']);
        $record = ['id' => $this->quotation->public_id, 'number' => $this->quotation->quotation_number];
        $evidence = QuotationStatus::receiptEvidence($review);
        $status = fn () => $this->service->lifecycle($this->who, 'quotation.mark_sent', $terms, $record, $evidence);
        $this->quotation->transition('sent', $this->owner);
        self::assertSame('sent', $status());
        self::assertSame('changed', $this->service->lifecycle($this->who, 'quotation.mark_sent', $terms, $record, []));
        $this->quotation->transition('draft', $this->owner);
        self::assertSame('draft', $status());
        self::assertSame($evidence, QuotationStatus::receiptEvidence($this->review('quotation.mark_sent')));
        $row = DB::table('quotations')->where('id', $this->quotation->id);
        foreach (['exchange_rate' => '1.0000000001', 'company_snapshot' => '{}', 'grand_total_currency' => '50.000001'] as $key => $value) {
            $original = $row->value($key);
            $row->update([$key => $value]);
            self::assertSame('changed', $status());
            $row->update([$key => $original]);
        }
        self::assertSame('draft', $status());
        DB::table('quotation_lines')->where('quotation_id', $this->quotation->id)->update(['item_description' => 'Different']);
        self::assertSame('changed', $status());
        self::assertNotSame($review['private'], $this->review('quotation.mark_sent')['private']);
    }
}
