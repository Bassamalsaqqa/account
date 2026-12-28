<?php

declare(strict_types=1);

namespace Tests\Unit\ProductExperience;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ExpenseEntryViewTest extends TestCase
{
    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    #[DataProvider('locales')]
    public function test_expense_back_link_respects_list_access(string $locale): void
    {
        app()->setLocale($locale);
        foreach ([false, true] as $canView) {
            $xpath = $this->renderExpense(['canViewExpenses' => $canView]);
            $links = $xpath->query('//*[@data-entry-form]/header/a');
            $this->assertSame(1, $links->length);
            $this->assertSame(route($canView ? 'expenses.index' : 'dashboard'), $links->item(0)->getAttribute('href'));
            $this->assertSame(__($canView ? 'expenses.expenses' : 'dashboard.home'), trim($links->item(0)->textContent));
        }
    }

    #[DataProvider('locales')]
    public function test_empty_optional_details_collapse_while_required_facts_remain_visible(string $locale): void
    {
        app()->setLocale($locale);
        $xpath = $this->renderExpense();
        $this->assertSame(1, $xpath->query('//*[@data-entry-form]//form[@novalidate]')->length);
        foreach (['expense-category', 'expense-date', 'expense-description', 'expense-amount', 'expense-currency', 'expense-money-account'] as $id) {
            $this->assertSame(1, $xpath->query("//*[@id='$id' and not(ancestor::details)]")->length, $id);
        }
        $this->assertSame(1, $xpath->query("//details[@id='expense-optional-details' and @data-entry-disclosure and @data-auto-open='0' and not(@open)]")->length);
        foreach (['expense-vendor', 'expense-payee-name', 'expense-attachment', 'expense-notes'] as $id) {
            $this->assertSame(1, $xpath->query("//details[@id='expense-optional-details']//*[@id='$id']")->length);
        }
        $this->assertSame(1, $xpath->query("//input[@name='expense-classification' and @value='operating' and not(ancestor::details)]")->length);
        $this->assertSame(0, $xpath->query("//input[@name='expense-classification' and @value='landed_cost']")->length);
    }

    public static function optionalValues(): array
    {
        $cases = [];
        foreach (['ar', 'en'] as $locale) {
            foreach (['vendorId' => 42, 'payeeName' => 'Payee', 'notes' => 'Keep original invoice', 'attachment' => new \stdClass] as $field => $value) {
                $cases[] = [$locale, $field, $value];
            }
        }

        return $cases;
    }

    #[DataProvider('optionalValues')]
    public function test_populated_optional_data_is_exposed(string $locale, string $field, mixed $value): void
    {
        app()->setLocale($locale);
        $xpath = $this->renderExpense([$field => $value]);
        $this->assertSame(1, $xpath->query("//details[@id='expense-optional-details' and @data-auto-open='1' and @open]")->length);
    }

    public static function optionalErrors(): array
    {
        $cases = [];
        foreach (['ar', 'en'] as $locale) {
            foreach (['vendorId' => 'expense-vendor', 'payeeName' => 'expense-payee-name', 'attachment' => 'expense-attachment', 'notes' => 'expense-notes'] as $field => $id) {
                $cases[] = [$locale, $field, $id];
            }
        }

        return $cases;
    }

    #[DataProvider('optionalErrors')]
    public function test_optional_errors_open_details_and_link_the_invalid_control(string $locale, string $field, string $id): void
    {
        app()->setLocale($locale);
        $xpath = $this->renderExpense([], [$field => 'Invalid supplied value']);
        $this->assertSame(1, $xpath->query("//details[@id='expense-optional-details' and @open]")->length);
        $control = $xpath->query("//*[@id='$id' and @aria-invalid='true']")->item(0);
        $this->assertNotNull($control);
        $this->assertSame(1, $xpath->query("//*[@id='$id-error' and @role='alert']")->length);
        $this->assertStringContainsString($id.'-error', $control->attributes->getNamedItem('aria-describedby')->nodeValue);
        $this->assertSame(1, $xpath->query('//*[@data-form-attention and @role="alert"]')->length);
    }

    #[DataProvider('locales')]
    public function test_foreign_currency_and_required_check_details_are_never_collapsed(string $locale): void
    {
        app()->setLocale($locale);
        $xpath = $this->renderExpense(['currencyCode' => 'JOD', 'paymentMethod' => 'check']);
        foreach (['expense-exchange-rate', 'expense-check-number', 'expense-check-due-date', 'expense-drawn-money-account'] as $id) {
            $this->assertSame(1, $xpath->query("//*[@id='$id' and not(ancestor::details)]")->length);
        }
        $this->assertSame(0, $xpath->query("//*[@id='expense-money-account']")->length);
    }

    /** @param array<string, mixed> $overrides
     * @param  array<string, string>  $errors
     */
    private function renderExpense(array $overrides = [], array $errors = []): DOMXPath
    {
        $bag = new ViewErrorBag;
        $bag->put('default', new MessageBag($errors));
        $previous = view()->shared('errors');
        view()->share('errors', $bag);
        try {
            $html = view('livewire.pages.expenses.expense-form', array_replace([
                'paymentMethods' => ['cash', 'bank', 'check'],
                'classification' => 'operating', 'canLandedCost' => false, 'canViewExpenses' => false,
                'currencyChanged' => false, 'checkReviewRequired' => false, 'drawnMoneyAccountId' => null,
                'categories' => collect(), 'currencies' => collect(), 'accounts' => collect(), 'vendors' => collect(),
                'currencyCode' => 'ILS', 'baseCurrency' => 'ILS', 'paymentMethod' => 'cash',
                'vendorId' => null, 'payeeName' => '', 'attachment' => null, 'notes' => '',
            ], $overrides))->render();
        } finally {
            view()->share('errors', $previous);
        }
        $document = new DOMDocument;
        $previousErrors = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }

        return new DOMXPath($document);
    }
}
