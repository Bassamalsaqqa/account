<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class SearchableComboboxComponentRenderTest extends TestCase
{
    public function test_combobox_renders_accessible_aria_attributes(): void
    {
        $html = Blade::render(
            '<x-searchable-combobox
                id="test-customer-selector"
                type="customer"
                context="sales"
                placeholder="ابحث عن العميل..."
                aria-label="العميل"
                :options="[
                    [\'id\' => \'1\', \'label\' => \'شركة الأمل\', \'sublabel\' => \'CUST-001\'],
                    [\'id\' => \'2\', \'label\' => \'مؤسسة النور\', \'sublabel\' => \'CUST-002\']
                ]"
            />'
        );

        // Combobox input accessibility
        $this->assertStringContainsString('role="combobox"', $html);
        $this->assertStringContainsString('aria-autocomplete="list"', $html);
        $this->assertStringContainsString(':aria-expanded="open.toString()"', $html);
        $this->assertStringContainsString(':aria-controls="listboxId"', $html);
        $this->assertStringContainsString(':aria-activedescendant="activeId"', $html);

        // Listbox popup accessibility
        $this->assertStringContainsString('role="listbox"', $html);
        $this->assertStringContainsString(':id="listboxId"', $html);
        $this->assertStringContainsString('role="option"', $html);
    }

    public function test_combobox_ensures_44px_touch_targets_for_mobile(): void
    {
        $html = Blade::render(
            '<x-searchable-combobox
                id="touch-target-check"
                type="product"
                context="sales"
                aria-label="المنتج"
                :options="[
                    [\'id\' => \'10\', \'label\' => \'صنف رقم 10\', \'sublabel\' => \'SKU-10\']
                ]"
            />'
        );

        // min-h-[44px] corresponds to 44px touch targets
        $this->assertStringContainsString('min-h-[44px]', $html);
    }

    public function test_combobox_renders_bidi_isolation_tag_for_sku_and_codes(): void
    {
        $html = Blade::render(
            '<x-searchable-combobox
                id="bidi-check"
                type="product"
                context="sales"
                aria-label="المنتج"
                :options="[
                    [\'id\' => \'10\', \'label\' => \'مشروب غازي\', \'sublabel\' => \'COLA-CAN-330ML\']
                ]"
            />'
        );

        // Secondary text such as SKU or code must be wrapped in <bdi dir="ltr"> to prevent Arabic punctuation inversion
        $this->assertStringContainsString('<bdi dir="ltr"', $html);
    }

    public function test_combobox_includes_clear_button_and_loading_states(): void
    {
        $html = Blade::render(
            '<x-searchable-combobox
                id="clear-btn-check"
                type="customer"
                context="sales"
                selected-id="12"
                selected-label="عميل محدد مسبقا"
                aria-label="العميل"
                :options="[]"
            />'
        );

        // Clear action button
        $this->assertStringContainsString('@click.stop="clear()"', $html);
        // Loading indicator includes idle debounce phase before async search
        $this->assertStringContainsString('x-show="pendingDebounce || searching || syncing"', $html);
        // Empty state announcement
        $this->assertStringContainsString('role="status"', $html);
    }

    public function test_combobox_supports_reset_after_select_for_quick_product_add(): void
    {
        $html = Blade::render(
            '<x-searchable-combobox
                id="quick-add-check"
                type="product"
                context="purchasing"
                on-select="quickAddProduct"
                :reset-after-select="true"
                aria-label="بحث الأصناف"
            />'
        );

        $this->assertStringContainsString('resetAfterSelect: true', $html);
        $this->assertStringContainsString('data-reset-after-select="1"', $html);
        $this->assertStringContainsString(':readonly="syncing"', $html);
    }

    public function test_combobox_renders_search_failed_separation_and_sublabel_bidi_clamp(): void
    {
        $html = Blade::render(
            '<x-searchable-combobox
                id="party-sublabel-check"
                type="customer"
                context="sales"
                aria-label="العميل"
            />'
        );

        $this->assertStringContainsString('searchFailed', $html);
        $this->assertStringContainsString('max-w-[45%]', $html);
        $this->assertStringContainsString('item.meta?.business_name', $html);
        $this->assertStringContainsString('dir="auto"', $html);
        $this->assertStringContainsString('<bdi dir="ltr"', $html);
    }

    public function test_combobox_clear_button_separates_x_show_wrapper_from_disabled_binding(): void
    {
        $html = Blade::render(
            '<x-searchable-combobox
                id="line-clear-morph-check"
                type="product"
                context="sales"
                on-select="selectProduct"
                :extra-args="[\'rk-1\']"
                aria-label="المنتج 1"
            />'
        );

        $dom = new \DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);
        $buttons = $xpath->query('//button[contains(@aria-label, "'.__('search.clear_search').'")]');
        $this->assertNotFalse($buttons);
        $this->assertSame(2, $buttons->length);

        // Inline trigger clear button (first occurrence, outside <template x-teleport>)
        $inlineBtn = $buttons->item(0);
        $this->assertInstanceOf(\DOMElement::class, $inlineBtn);
        $this->assertFalse($inlineBtn->hasAttribute('x-show'), 'Inline clear button must not carry x-show directly so morph patchAttributes clears temporary row locks.');
        $this->assertFalse($inlineBtn->hasAttribute('disabled'));
        $this->assertSame(
            'disabled || (typeof saving !== \'undefined\' && saving) || (typeof documentBusy !== \'undefined\' && documentBusy)',
            $inlineBtn->getAttribute(':disabled')
        );

        $parent = $inlineBtn->parentNode;
        $this->assertInstanceOf(\DOMElement::class, $parent);
        $this->assertSame('span', $parent->tagName);
        $this->assertSame(
            'isSelected && !pendingDebounce && !searching && !syncing',
            $parent->getAttribute('x-show')
        );
        $this->assertTrue($parent->hasAttribute('x-cloak'));
    }

    public function test_combobox_inline_clear_button_uses_44x44_mobile_target_and_preserves_desktop_sizing(): void
    {
        foreach ([false, true] as $compact) {
            $html = Blade::render(
                '<x-searchable-combobox
                    id="clear-size-check"
                    type="product"
                    context="sales"
                    :compact="$compact"
                    aria-label="المنتج"
                />',
                ['compact' => $compact]
            );

            $dom = new \DOMDocument;
            libxml_use_internal_errors(true);
            $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
            libxml_clear_errors();

            $xpath = new \DOMXPath($dom);
            $input = $xpath->query('//input[@role="combobox"]')->item(0);
            $this->assertInstanceOf(\DOMElement::class, $input);
            $inputClasses = preg_split('/\s+/', trim($input->getAttribute('class'))) ?: [];
            $this->assertSame('auto', $input->getAttribute('dir'));
            $this->assertContains('px-3', $inputClasses);
            $this->assertDoesNotMatchRegularExpression('/(?:ltr:pr|rtl:pl)-/', $input->getAttribute('class'));

            // The wrapper keeps the page direction even when the query reverses the input.
            $field = $input->parentNode;
            $this->assertInstanceOf(\DOMElement::class, $field);
            $state = $field->getAttribute(':class');
            $this->assertStringContainsString("'[&:dir(ltr)>input]:pr-7 [&:dir(rtl)>input]:pl-7': pendingDebounce || searching || syncing", $state);
            $this->assertStringContainsString("'[&:dir(ltr)>input]:pr-11 [&:dir(rtl)>input]:pl-11 lg:[&:dir(ltr)>input]:pr-8 lg:[&:dir(rtl)>input]:pl-8': isSelected && !pendingDebounce && !searching && !syncing", $state);
            $this->assertSame(1, $xpath->query('./div[contains(@class, "end-0")]//button', $field)->length);

            $buttons = $xpath->query('//button[contains(@aria-label, "'.__('search.clear_search').'")]');
            $this->assertNotFalse($buttons);
            $this->assertSame(2, $buttons->length);

            $inlineBtn = $buttons->item(0);
            $this->assertInstanceOf(\DOMElement::class, $inlineBtn);
            $btnClasses = preg_split('/\s+/', trim($inlineBtn->getAttribute('class'))) ?: [];
            $this->assertContains('min-h-[44px]', $btnClasses);
            $this->assertContains('min-w-[44px]', $btnClasses);
            $this->assertContains('lg:min-h-7', $btnClasses);
            $this->assertContains('lg:min-w-7', $btnClasses);
            $this->assertNotContains('min-w-[36px]', $btnClasses);
        }
    }

    public function test_combobox_mobile_sheet_clear_button_uses_44x44_target_and_matching_input_padding(): void
    {
        $html = Blade::render(
            '<x-searchable-combobox
                id="sheet-clear-size-check"
                type="product"
                context="sales"
                aria-label="المنتج"
            />'
        );

        $dom = new \DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);
        $sheetInput = $xpath->query('//input[@x-ref="sheetInput"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $sheetInput);
        $sheetInputClasses = preg_split('/\s+/', trim($sheetInput->getAttribute('class'))) ?: [];
        $this->assertContains('min-h-[44px]', $sheetInputClasses);
        $this->assertSame('auto', $sheetInput->getAttribute('dir'));
        $this->assertContains('px-3', $sheetInputClasses);
        $this->assertDoesNotMatchRegularExpression('/(?:ltr:pr|rtl:pl)-/', $sheetInput->getAttribute('class'));

        $buttons = $xpath->query('//button[contains(@aria-label, "'.__('search.clear_search').'")]');
        $this->assertNotFalse($buttons);
        $this->assertSame(2, $buttons->length);

        $sheetBtn = $buttons->item(1);
        $this->assertInstanceOf(\DOMElement::class, $sheetBtn);
        $this->assertSame($sheetInput->parentNode, $sheetBtn->parentNode);
        $btnClasses = preg_split('/\s+/', trim($sheetBtn->getAttribute('class'))) ?: [];
        $this->assertContains('min-h-[44px]', $btnClasses);
        $this->assertContains('min-w-[44px]', $btnClasses);
        $this->assertContains('end-0', $btnClasses);
        $field = $sheetInput->parentNode;
        $this->assertInstanceOf(\DOMElement::class, $field);
        $this->assertStringContainsString("'[&:dir(ltr)>input]:pr-11 [&:dir(rtl)>input]:pl-11': ".$sheetBtn->getAttribute('x-show'), $field->getAttribute(':class'));
        $this->assertNotContains('min-w-[40px]', $btnClasses);
        $this->assertStringContainsString('@click.stop="clear()"', $html);
    }
}
