<?php

declare(strict_types=1);

namespace Tests\Feature\Ux0;

use App\Actions\Company\CreateCompanyAction;
use App\Livewire\Pages\Expenses\ExpenseForm;
use App\Models\Check;
use App\Models\Expense;
use App\Models\PostingBatch;
use App\Models\User;
use App\Services\Purchasing\VendorCatalogService;
use App\Support\Tenancy\CompanyContext;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase7\Phase7TestCase;

final class ExpenseVendorSelectionTest extends Phase7TestCase
{
    public static function unavailableSelections(): array
    {
        $cases = [];
        foreach (['ar', 'en'] as $locale) {
            foreach (['inactive', 'deleted', 'missing', 'foreign'] as $state) {
                $cases[] = [$locale, $state];
            }
        }

        return $cases;
    }

    #[DataProvider('unavailableSelections')]
    public function test_unavailable_vendor_opens_a_field_error_without_posting(string $locale, string $state): void
    {
        $this->useLocale($locale);
        $form = $this->expenseForm()->set('vendorId', $this->vendor->id);
        if ($state === 'inactive') {
            $this->vendor->update(['status' => 'inactive']);
        } elseif ($state === 'deleted') {
            $this->vendor->delete();
        } elseif ($state === 'missing') {
            $form->set('vendorId', $this->vendor->id + 100000);
        } else {
            app(CompanyContext::class)->clear();
            $otherOwner = User::factory()->create();
            $otherCompany = app(CreateCompanyAction::class)->execute($otherOwner, ['name_ar' => 'شركة أخرى', 'base_currency_code' => 'ILS']);
            $this->actingAs($otherOwner);
            app(CompanyContext::class)->setCompany($otherCompany, $otherOwner);
            $otherVendor = app(VendorCatalogService::class)->save($otherCompany, $otherOwner, ['name_ar' => 'مورد آخر']);
            $this->activate($this->owner);
            $form->set('vendorId', $otherVendor->id);
        }
        $before = $this->financialState();
        $form->call('save')->assertHasErrors(['vendorId'])->assertHasNoErrors(['payment']);
        $this->assertSame($before, $this->financialState());

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$form->html(false));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $this->assertSame(1, $xpath->query("//details[@id='expense-optional-details' and @open and @data-auto-open='1']")->length);
        $this->assertSame(1, $xpath->query("//select[@id='expense-vendor' and @aria-invalid='true' and @aria-describedby='expense-vendor-error']")->length);
        $this->assertSame(1, $xpath->query("//*[@id='expense-vendor-error' and @role='alert']")->length);
    }

    public static function replayMethods(): array
    {
        return [['ar', 'cash'], ['en', 'cash'], ['ar', 'check'], ['en', 'check']];
    }

    #[DataProvider('replayMethods')]
    public function test_recorded_request_recovers_after_vendor_becomes_unavailable(string $locale, string $method): void
    {
        $this->useLocale($locale);
        $form = $this->expenseForm()->set('vendorId', $this->vendor->id);
        if ($method === 'check') {
            $form->set('currencyCode', 'USD')->set('exchangeRate', '3.5000000000')
                ->set('paymentMethod', 'check')->set('drawnMoneyAccountId', $this->usdBankAccount->id)
                ->set('checkNumber', 'EXPENSE-RETRY')->set('dueDate', '2026-10-03');
        }
        $form->call('save')->assertHasNoErrors();
        $expense = Expense::where('company_id', $this->company->id)->where('description', 'Vendor selection regression')->sole();
        $original = $expense->getRawOriginal();
        $before = $this->financialState();
        $this->vendor->delete();
        $form->call('save')->assertHasNoErrors();
        $this->assertSame($before, $this->financialState());
        $this->assertSame($original, $expense->fresh()->getRawOriginal());
    }

    #[DataProvider('replayMethods')]
    public function test_changed_recorded_request_after_vendor_archival_is_recoverable(string $locale, string $method): void
    {
        $this->useLocale($locale);
        $form = $this->expenseForm()->set('vendorId', $this->vendor->id);
        if ($method === 'check') {
            $form->set('currencyCode', 'USD')->set('exchangeRate', '3.5000000000')
                ->set('paymentMethod', 'check')->set('drawnMoneyAccountId', $this->usdBankAccount->id)
                ->set('checkNumber', 'CHANGED-REPLAY')->set('dueDate', '2026-10-30');
        }
        $form->call('save')->assertHasNoErrors();
        $before = $this->financialState();
        $this->vendor->delete();
        $form->set('amount', '76.50')->call('save')->assertHasErrors(['payment'])->assertHasNoErrors(['vendorId']);
        $this->assertSame($before, $this->financialState());
        $form->set('amount', '75.50')->call('save')->assertHasNoErrors();
        $this->assertSame($before, $this->financialState());
    }

    public function test_replacement_upload_clears_only_its_stale_error_without_posting(): void
    {
        Storage::fake('local');
        $before = $this->financialState();
        $form = $this->expenseForm()->set('attachment', UploadedFile::fake()->create('invalid.txt', 1, 'text/plain'))
            ->set('amount', '')->call('save')->assertHasErrors(['attachment', 'amount']);
        $form->set('attachment', UploadedFile::fake()->create('receipt.png', 1, 'image/png'))
            ->assertHasNoErrors(['attachment'])->assertHasErrors(['amount']);
        $this->assertSame($before, $this->financialState());
    }

    public function test_discard_attachment_acknowledges_reset_without_clearing_other_errors_or_posting(): void
    {
        Storage::fake('local');
        $before = $this->financialState();
        $form = $this->expenseForm()->set('attachment', UploadedFile::fake()->create('invalid.txt', 1, 'text/plain'))
            ->set('amount', '')->call('save')->assertHasErrors(['attachment', 'amount']);
        $form->call('discardAttachment')->assertReturned(true)->assertSet('attachment', null)
            ->assertHasNoErrors(['attachment'])->assertHasErrors(['amount']);
        $this->assertSame($before, $this->financialState());

        DB::table('company_user')->where('company_id', $this->company->id)
            ->where('user_id', $this->owner->id)->update(['status' => 'suspended']);
        $form->call('discardAttachment')->assertForbidden();
        $this->assertSame($before, $this->financialState());
    }

    private function expenseForm(): Testable
    {
        return Livewire::test(ExpenseForm::class)
            ->set('categoryId', $this->operatingCategory->id)
            ->set('classification', 'operating')->set('description', 'Vendor selection regression')
            ->set('expenseDate', '2026-10-02')->set('amount', '75.50')
            ->set('currencyCode', 'ILS')->set('exchangeRate', '1.0000000000')
            ->set('paymentMethod', 'cash')->set('moneyAccountId', $this->cashAccount->id);
    }

    private function useLocale(string $locale): void
    {
        $this->owner->update(['locale' => $locale]);
        $this->activate($this->owner);
        app()->setLocale($locale);
    }

    /** @return array<string, mixed> */
    private function financialState(): array
    {
        return [
            'expenses' => Expense::where('company_id', $this->company->id)->count(),
            'checks' => Check::where('company_id', $this->company->id)->count(),
            'batches' => PostingBatch::where('company_id', $this->company->id)->count(),
            'numbering' => DB::table('document_sequences')->where('company_id', $this->company->id)->orderBy('id')->get()->toJson(),
        ];
    }
}
