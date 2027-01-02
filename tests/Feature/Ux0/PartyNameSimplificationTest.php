<?php

declare(strict_types=1);

namespace Tests\Feature\Ux0;

use App\Livewire\Pages\Customers\CustomerForm;
use App\Livewire\Pages\Purchasing\PurchaseForm;
use App\Livewire\Pages\Purchasing\VendorForm;
use App\Livewire\Pages\Sales\InvoiceForm;
use App\Livewire\Pages\Sales\QuotationForm;
use App\Models\Customer;
use App\Models\Vendor;
use App\Services\Purchasing\VendorCatalogService;
use App\Services\Sales\CustomerCatalogService;
use DOMDocument;
use DOMXPath;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase5E\Phase5ETestCase;

final class PartyNameSimplificationTest extends Phase5ETestCase
{
    /** @return list<array{string}> */
    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    #[DataProvider('locales')]
    public function test_create_forms_render_primary_name_first_with_collapsed_translation_and_visible_preferences(string $locale): void
    {
        $this->setUiLocale($locale);
        $primarySuffix = $locale === 'en' ? 'en' : 'ar';
        $secondarySuffix = $locale === 'en' ? 'ar' : 'en';

        $customerForm = Livewire::test(CustomerForm::class);
        $customerHtml = $customerForm->html(false);
        $customerXpath = $this->xpath($customerHtml);

        $this->assertSame(1, $customerXpath->query("//input[@id='customer-name-{$primarySuffix}' and not(ancestor::details)]")->length);
        $this->assertSame(0, $customerXpath->query("//input[@id='customer-name-{$secondarySuffix}' and not(ancestor::details)]")->length);
        $this->assertSame(1, $customerXpath->query("//details[@id='customer-name-translation' and not(@open)]//input[@id='customer-name-{$secondarySuffix}']")->length);
        $this->assertSame(1, $customerXpath->query("//input[@id='customer-name-ar' and @dir='rtl']")->length);
        $this->assertSame(1, $customerXpath->query("//input[@id='customer-name-en' and @dir='ltr']")->length);
        $this->assertSame(1, $customerXpath->query("//details[@id='customer-name-translation']/summary[contains(@class,'min-h-11')]")->length);
        $this->assertSame(1, $customerXpath->query("//select[@id='customer-default-currency-code' and not(ancestor::*[@id='customer-form-details'])]")->length);
        $this->assertSame(1, $customerXpath->query("//select[@id='customer-preferred-locale' and not(ancestor::*[@id='customer-form-details'])]")->length);
        $customerForm->assertSee('showAdvanced: false', false);

        $vendorForm = Livewire::test(VendorForm::class);
        $vendorHtml = $vendorForm->html(false);
        $vendorXpath = $this->xpath($vendorHtml);

        $this->assertSame(1, $vendorXpath->query("//input[@id='vendor-name_{$primarySuffix}' and not(ancestor::details)]")->length);
        $this->assertSame(0, $vendorXpath->query("//input[@id='vendor-name_{$secondarySuffix}' and not(ancestor::details)]")->length);
        $this->assertSame(1, $vendorXpath->query("//details[@id='vendor-name-translation' and not(@open)]//input[@id='vendor-name_{$secondarySuffix}']")->length);
        $this->assertSame(1, $vendorXpath->query("//input[@id='vendor-name_ar' and @dir='rtl']")->length);
        $this->assertSame(1, $vendorXpath->query("//input[@id='vendor-name_en' and @dir='ltr']")->length);
        $this->assertSame(1, $vendorXpath->query("//details[@id='vendor-name-translation']/summary[contains(@class,'min-h-11')]")->length);
        $this->assertSame(1, $vendorXpath->query("//select[@id='vendorCurrency' and not(ancestor::*[@id='vendor-form-details'])]")->length);
        $this->assertSame(1, $vendorXpath->query("//select[@id='vendorLocale' and not(ancestor::*[@id='vendor-form-details'])]")->length);
        $vendorForm->assertSee('showAdvanced: false', false);
    }

    public function test_edit_forms_promote_sole_populated_name_and_auto_expose_existing_translation(): void
    {
        $englishCustomer = app(CustomerCatalogService::class)->save($this->company, $this->owner, [
            'name_ar' => null,
            'name_en' => 'English Only Client',
        ]);
        $englishVendor = app(VendorCatalogService::class)->save($this->company, $this->owner, [
            'name_ar' => null,
            'name_en' => 'English Only Supplier',
        ]);

        // In Arabic UI, single English-only party puts English name first and keeps empty Arabic translation collapsed.
        $this->setUiLocale('ar');

        $custXpath = $this->xpath(Livewire::test(CustomerForm::class, ['publicId' => $englishCustomer->public_id])->html(false));
        $this->assertSame(1, $custXpath->query("//input[@id='customer-name-en' and not(ancestor::details)]")->length);
        $this->assertSame(1, $custXpath->query("//details[@id='customer-name-translation' and not(@open)]//input[@id='customer-name-ar']")->length);

        // Clearing the pinned sole English name on edit in Arabic UI keeps the error on visible primary name_en.
        $pinnedCustomerEdit = Livewire::test(CustomerForm::class, ['publicId' => $englishCustomer->public_id])
            ->set('name_en', '')
            ->call('save')
            ->assertHasErrors(['name_en']);
        $pinnedCustErrXpath = $this->xpath($pinnedCustomerEdit->html(false));
        $this->assertSame(1, $pinnedCustErrXpath->query("//input[@id='customer-name-en' and @aria-invalid='true' and not(ancestor::details)]")->length);
        $this->assertSame(1, $pinnedCustErrXpath->query("//details[@id='customer-name-translation' and not(@open)]")->length);

        $vendXpath = $this->xpath(Livewire::test(VendorForm::class, ['publicId' => $englishVendor->public_id])->html(false));
        $this->assertSame(1, $vendXpath->query("//input[@id='vendor-name_en' and not(ancestor::details)]")->length);
        $this->assertSame(1, $vendXpath->query("//details[@id='vendor-name-translation' and not(@open)]//input[@id='vendor-name_ar']")->length);

        $pinnedVendorEdit = Livewire::test(VendorForm::class, ['publicId' => $englishVendor->public_id])
            ->set('name_en', '')
            ->call('save')
            ->assertHasErrors(['name_en']);
        $pinnedVendErrXpath = $this->xpath($pinnedVendorEdit->html(false));
        $this->assertSame(1, $pinnedVendErrXpath->query("//input[@id='vendor-name_en' and @aria-invalid='true' and not(ancestor::details)]")->length);
        $this->assertSame(1, $pinnedVendErrXpath->query("//details[@id='vendor-name-translation' and not(@open)]")->length);

        // In English UI, single Arabic-only party (including "0") puts Arabic name first and keeps English collapsed.
        $zeroArabicCustomer = app(CustomerCatalogService::class)->save($this->company, $this->owner, [
            'name_ar' => '0',
            'name_en' => null,
        ]);
        $this->setUiLocale('en');
        $zeroXpath = $this->xpath(Livewire::test(CustomerForm::class, ['publicId' => $zeroArabicCustomer->public_id])->html(false));
        $this->assertSame(1, $zeroXpath->query("//input[@id='customer-name-ar' and not(ancestor::details)]")->length);
        $this->assertSame(1, $zeroXpath->query("//details[@id='customer-name-translation' and not(@open)]//input[@id='customer-name-en']")->length);

        // Bilingual party auto-exposes existing translation in both UI locales with UI locale primary.
        $bilingualCustomer = app(CustomerCatalogService::class)->save($this->company, $this->owner, [
            'name_ar' => 'شركة النور',
            'name_en' => 'Al-Noor Trading',
        ]);
        $bilingualVendor = app(VendorCatalogService::class)->save($this->company, $this->owner, [
            'name_ar' => 'مورد الشرق',
            'name_en' => 'East Supplies',
        ]);

        foreach (['ar', 'en'] as $locale) {
            $this->setUiLocale($locale);
            $primary = $locale === 'en' ? 'en' : 'ar';
            $secondary = $locale === 'en' ? 'ar' : 'en';

            $biCustXpath = $this->xpath(Livewire::test(CustomerForm::class, ['publicId' => $bilingualCustomer->public_id])->html(false));
            $this->assertSame(1, $biCustXpath->query("//input[@id='customer-name-{$primary}' and not(ancestor::details)]")->length);
            $this->assertSame(1, $biCustXpath->query("//details[@id='customer-name-translation' and @open]//input[@id='customer-name-{$secondary}']")->length);

            $biVendXpath = $this->xpath(Livewire::test(VendorForm::class, ['publicId' => $bilingualVendor->public_id])->html(false));
            $this->assertSame(1, $biVendXpath->query("//input[@id='vendor-name_{$primary}' and not(ancestor::details)]")->length);
            $this->assertSame(1, $biVendXpath->query("//details[@id='vendor-name-translation' and @open]//input[@id='vendor-name_{$secondary}']")->length);
        }
    }

    #[DataProvider('locales')]
    public function test_blank_vendor_name_uses_primary_error_without_hiding_other_errors(string $locale): void
    {
        $this->setUiLocale($locale);
        $primary = $locale === 'en' ? 'en' : 'ar';
        $form = Livewire::test(VendorForm::class)
            ->set('email', 'invalid-email')
            ->call('save')
            ->assertHasErrors(['name_'.$primary, 'email'])
            ->assertSee(__('purchasing.at_least_one_name_required'));
        $xpath = $this->xpath($form->html(false));
        $this->assertSame(1, $xpath->query("//details[@id='vendor-name-translation' and not(@open)]")->length);
        $this->assertSame(1, $xpath->query("//input[@id='vendor-name_{$primary}' and @aria-invalid='true']")->length);
    }

    public function test_errors_inside_optional_translation_auto_expose_and_preserve_entered_values(): void
    {
        // In English UI, blank submission marks the visible primary name without requiring a translation.
        $this->setUiLocale('en');

        $customerBlank = Livewire::test(CustomerForm::class)
            ->call('save')
            ->assertHasErrors(['name_en']);
        $custBlankXpath = $this->xpath($customerBlank->html(false));
        $this->assertSame(1, $custBlankXpath->query("//details[@id='customer-name-translation' and not(@open)]")->length);
        $this->assertSame(1, $custBlankXpath->query("//input[@id='customer-name-en' and @aria-invalid='true']")->length);
        $this->assertSame(1, $custBlankXpath->query("//span[@id='customer-name-en-error' and @role='alert']")->length);

        $vendorBlank = Livewire::test(VendorForm::class)
            ->call('save')
            ->assertHasErrors(['name_en']);
        $vendBlankXpath = $this->xpath($vendorBlank->html(false));
        $this->assertSame(1, $vendBlankXpath->query("//details[@id='vendor-name-translation' and not(@open)]")->length);
        $this->assertSame(1, $vendBlankXpath->query("//input[@id='vendor-name_en' and @aria-invalid='true']")->length);
        $this->assertSame(1, $vendBlankXpath->query("//p[@id='vendor-name_en-error' and @role='alert']")->length);

        // In Arabic UI, overlong secondary name_en keeps primary name_ar intact and auto-exposes translation error.
        $this->setUiLocale('ar');

        $customerForm = Livewire::test(CustomerForm::class)
            ->set('name_ar', 'اسم محفوظ')
            ->set('name_en', str_repeat('E', 256))
            ->call('save')
            ->assertHasErrors(['name_en'])
            ->assertSet('name_ar', 'اسم محفوظ');
        $custErrXpath = $this->xpath($customerForm->html(false));
        $this->assertSame(1, $custErrXpath->query("//details[@id='customer-name-translation' and @open]//span[@id='customer-name-en-error' and @role='alert']")->length);

        // Fixing the overlong translation preserves primary name_ar; saving and reopening in English UI preserves both values and exposes translation.
        $customerForm->set('name_en', 'Saved English Name')
            ->set('phone', '0599123456')
            ->assertSet('name_ar', 'اسم محفوظ')
            ->assertSet('name_en', 'Saved English Name')
            ->call('save')
            ->assertHasNoErrors();

        $savedCustomer = Customer::where('company_id', $this->company->id)
            ->where('name_en', 'Saved English Name')
            ->firstOrFail();
        $this->assertSame('اسم محفوظ', $savedCustomer->name_ar);

        $this->setUiLocale('en');
        $reopened = Livewire::test(CustomerForm::class, ['publicId' => $savedCustomer->public_id])
            ->assertSet('name_ar', 'اسم محفوظ')
            ->assertSet('name_en', 'Saved English Name');
        $switchedXpath = $this->xpath($reopened->html(false));
        $this->assertSame(1, $switchedXpath->query("//input[@id='customer-name-en' and not(ancestor::details)]")->length);
        $this->assertSame(1, $switchedXpath->query("//details[@id='customer-name-translation' and @open]//input[@id='customer-name-ar']")->length);
    }

    #[DataProvider('locales')]
    public function test_quick_party_modals_focus_primary_input_auto_expose_errors_and_preserve_draft(string $locale): void
    {
        $this->setUiLocale($locale);
        $primarySuffix = $locale === 'en' ? 'en' : 'ar';
        $secondarySuffix = $locale === 'en' ? 'ar' : 'en';

        foreach ([InvoiceForm::class, QuotationForm::class] as $salesFormClass) {
            $form = Livewire::test($salesFormClass)
                ->set('lines.0.item_description', 'Preserved Line')
                ->set('lines.0.quantity', '3')
                ->set('lines.0.unit_price', '15.00')
                ->call('openQuickCustomerModal');

            $xpath = $this->xpath($form->html(false));
            $dialog = "//*[@role='dialog' and not(ancestor::template) and @aria-labelledby='quick-customer-modal-title']";
            $this->assertSame(1, $xpath->query("{$dialog}//*[@x-ref='firstInput']")->length);
            $this->assertSame(1, $xpath->query("{$dialog}//input[@id='quick-customer-name-{$primarySuffix}' and @x-ref='firstInput' and not(ancestor::details)]")->length);
            $this->assertSame(1, $xpath->query("//details[@id='quick-customer-name-translation' and not(@open)]//input[@id='quick-customer-name-{$secondarySuffix}']")->length);
            $this->assertSame(1, $xpath->query("//input[@id='quick-customer-name-ar' and @dir='rtl']")->length);
            $this->assertSame(1, $xpath->query("//input[@id='quick-customer-name-en' and @dir='ltr']")->length);
            $this->assertSame(1, $xpath->query("//details[@id='quick-customer-name-translation']/summary[contains(@class,'min-h-11')]")->length);

            if ($locale === 'en') {
                $form->call('saveQuickCustomer')->assertHasErrors(['quick_customer_name_en']);
                $errXpath = $this->xpath($form->html(false));
                $this->assertSame(1, $errXpath->query("//details[@id='quick-customer-name-translation' and not(@open)]")->length);
                $this->assertSame(1, $errXpath->query("//span[@id='quick-customer-name-en-error' and @role='alert']")->length);
            }

            $customerLabel = 'Quick Alt Customer '.class_basename($salesFormClass);
            $form->set('quick_customer_name_ar', '')
                ->set('quick_customer_name_en', $customerLabel)
                ->call('saveQuickCustomer')
                ->assertHasNoErrors()
                ->assertSet('showQuickCustomerModal', false)
                ->assertSet('lines.0.item_description', 'Preserved Line')
                ->assertSet('lines.0.quantity', '3')
                ->assertSet('lines.0.unit_price', '15.00');

            $created = Customer::where('company_id', $this->company->id)
                ->where('name_en', $customerLabel)
                ->firstOrFail();
            $this->assertNull($created->name_ar);
            $form->assertSet('customer_id', $created->id);
        }

        $purchaseForm = Livewire::test(PurchaseForm::class)
            ->set('lines.0.item_description', 'Preserved Purchase Line')
            ->set('lines.0.quantity', '4')
            ->set('lines.0.unit_cost', '12.50')
            ->call('openQuickVendorModal');

        $vendXpath = $this->xpath($purchaseForm->html(false));
        $dialog = "//*[@role='dialog' and not(ancestor::template) and @aria-labelledby='quick-vendor-modal-title']";
        $this->assertSame(1, $vendXpath->query("{$dialog}//*[@x-ref='firstInput']")->length);
        $this->assertSame(1, $vendXpath->query("{$dialog}//input[@id='quick-vendor-name-{$primarySuffix}' and @x-ref='firstInput' and not(ancestor::details)]")->length);
        $this->assertSame(1, $vendXpath->query("//details[@id='quick-vendor-name-translation' and not(@open)]//input[@id='quick-vendor-name-{$secondarySuffix}']")->length);
        $this->assertSame(1, $vendXpath->query("//input[@id='quick-vendor-name-ar' and @dir='rtl']")->length);
        $this->assertSame(1, $vendXpath->query("//input[@id='quick-vendor-name-en' and @dir='ltr']")->length);

        if ($locale === 'en') {
            $purchaseForm->call('saveQuickVendor')->assertHasErrors(['quick_vendor_name_en']);
            $vendErrXpath = $this->xpath($purchaseForm->html(false));
            $this->assertSame(1, $vendErrXpath->query("//details[@id='quick-vendor-name-translation' and not(@open)]")->length);
            $this->assertSame(1, $vendErrXpath->query("//span[@id='quick-vendor-name-en-error' and @role='alert']")->length);
        }

        $purchaseForm->set('quick_vendor_name_ar', '')
            ->set('quick_vendor_name_en', 'Quick Alt Vendor')
            ->call('saveQuickVendor')
            ->assertHasNoErrors()
            ->assertSet('showQuickVendorModal', false)
            ->assertSet('lines.0.item_description', 'Preserved Purchase Line')
            ->assertSet('lines.0.quantity', '4')
            ->assertSet('lines.0.unit_cost', '12.50');

        $createdVendor = Vendor::where('company_id', $this->company->id)
            ->where('name_en', 'Quick Alt Vendor')
            ->firstOrFail();
        $this->assertNull($createdVendor->name_ar);
        $purchaseForm->assertSet('vendor_id', $createdVendor->id);
    }

    private function setUiLocale(string $locale): void
    {
        $this->owner->update(['locale' => $locale]);
        session()->put('locale', $locale);
        app()->setLocale($locale);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}
