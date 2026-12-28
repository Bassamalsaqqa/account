<?php

declare(strict_types=1);

namespace Tests\Feature\Ux0;

use App\Livewire\Pages\Inventory\OpeningStockForm;
use App\Livewire\Pages\Inventory\StockAdjustmentForm;
use App\Livewire\Pages\Inventory\StockTransferForm;
use App\Models\AiCompanyPolicy;
use App\Models\PostingBatch;
use App\Models\StockMovement;
use App\Models\Warehouse;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Phase5E\Phase5ETestCase;

final class InventoryEntryTest extends Phase5ETestCase
{
    /** @return list<array{class-string, string, string}> */
    public static function forms(): array
    {
        $cases = [];
        foreach ([StockAdjustmentForm::class => 'stock-adjustment', StockTransferForm::class => 'stock-transfer', OpeningStockForm::class => 'opening-stock'] as $component => $prefix) {
            foreach (['ar', 'en'] as $locale) {
                $cases[] = [$component, $prefix, $locale];
            }
        }

        return $cases;
    }

    #[DataProvider('forms')]
    public function test_entry_keeps_stock_intent_visible_and_exact_values_intact(string $component, string $prefix, string $locale): void
    {
        $this->locale($locale);
        $before = [StockMovement::count(), PostingBatch::count()];
        $form = Livewire::test($component)->set('product_id', $this->product->id)->set('quantity', '1.234567890123');
        $form->assertSet('quantity', '1.234567890123');
        $html = $form->html(false);
        $xpath = $this->xpath($html);
        $this->assertSame(1, $xpath->query('//*[@data-entry-form]//form[@novalidate]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-form-attention]')->length);
        foreach (['product-id', 'quantity', 'unit-id', 'movement-date', 'reason'] as $field) {
            $this->assertSame(1, $xpath->query('//*[@id="'.$prefix.'-'.$field.'" and not(ancestor::details)]')->length);
        }
        $warehouses = $prefix === 'stock-transfer' ? ['source-warehouse', 'destination-warehouse'] : ['warehouse-id'];
        foreach ($warehouses as $field) {
            $this->assertSame(1, $xpath->query('//select[@id="'.$prefix.'-'.$field.'" and not(ancestor::details)]')->length);
        }
        $this->assertSame(0, $xpath->query('//*[@id="'.$prefix.'-lot-number" or @id="inventory-lot"]')->length);
        // The entry grid resets min-width, so both steppers need a nonshrinking flex basis.
        $quantity = '//div[@dir="ltr"]/input[@id="'.$prefix.'-quantity"]';
        foreach (['preceding' => 'decrease_quantity', 'following' => 'increase_quantity'] as $side => $label) {
            $button = $xpath->query($quantity.'/'.$side.'-sibling::button[1]')->item(0);
            $this->assertInstanceOf(DOMElement::class, $button);
            $this->assertSame(__('refinement.'.$label), $button->getAttribute('aria-label'));
            $classes = explode(' ', $button->getAttribute('class'));
            $this->assertContains('shrink-0', $classes);
            $this->assertContains('basis-[44px]', $classes);
            $this->assertContains('lg:pointer-fine:basis-9.5', $classes);
        }
        // Unit selector deduplicates base unit option.
        $this->assertSame(1, $xpath->query('//select[@id="'.$prefix.'-unit-id"]/option[@value="'.$this->product->base_unit_id.'"]')->length);
        // Back link uses RTL-aware arrow icon rather than help fallback or hardcoded ←.
        $backRoute = route('inventory.overview');
        $backIcon = $xpath->query('//a[@href="'.$backRoute.'"]//svg[contains(@class,"rtl:rotate-0") and contains(@class,"ltr:rotate-180")]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $backIcon);
        $this->assertSame(0, $xpath->query('//a[@href="'.$backRoute.'"]//path[contains(@d,"M9.5 9")]')->length);
        $this->assertStringNotContainsString('←', $xpath->query('//a[@href="'.$backRoute.'"]')->item(0)?->textContent ?? '');
        // Camera is adjacent to the product picker and keeps a localized accessible name and 44px target.
        $camera = $xpath->query('//*[@id="'.$prefix.'-product-id"]/ancestor::div[contains(@class,"items-start")][1]//button[@aria-haspopup="dialog"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $camera);
        $this->assertSame(__('camera.scan_camera'), $camera->getAttribute('aria-label'));
        $this->assertStringContainsString('min-h-11', $camera->getAttribute('class'));
        $this->assertStringContainsString('min-w-11', $camera->getAttribute('class'));
        $this->assertSame(0, $camera->getElementsByTagName('span')->length);
        if ($prefix === 'opening-stock') {
            $this->assertSame(1, $xpath->query('//select[@id="opening-stock-warehouse-id" and @*[name()="wire:model.live" and .="warehouse_id"]]')->length);
            $this->assertSame(1, $xpath->query('//bdi[@dir="ltr" and contains(@class,"tabular-nums") and not(ancestor::template)]')->length);
        }
        if ($prefix === 'stock-transfer') {
            $secondWarehouse = Warehouse::create([
                'company_id' => $this->company->id,
                'code' => 'WH-ALT-'.strtoupper($locale),
                'name_ar' => 'مستودع فرعي',
                'name_en' => 'Secondary Warehouse',
                'active' => true,
                'is_default' => false,
                'created_by' => $this->owner->id,
            ]);
            $form->set('source_warehouse_id', $this->warehouse->id)
                ->set('destination_warehouse_id', $secondWarehouse->id)
                ->set('source_warehouse_id', $secondWarehouse->id)
                ->assertSet('destination_warehouse_id', null);
        }
        $this->assertAccessibleEntryControls($html);
        $this->assertSame($before, [StockMovement::count(), PostingBatch::count()]);
    }

    #[DataProvider('forms')]
    public function test_invalid_fields_have_recoverable_adjacent_errors_without_writes(string $component, string $prefix, string $locale): void
    {
        $this->locale($locale);
        $before = [StockMovement::count(), PostingBatch::count()];
        $form = Livewire::test($component)->set('movement_date', 'invalid')->set('quantity', '-1')->set('reason', str_repeat('R', 501))->call('save')
            ->assertHasErrors(['product_id', 'movement_date', 'quantity', 'reason']);
        $firstHtml = $form->html(false);
        $this->assertSame(1, $this->xpath($firstHtml)->query('//*[@data-form-attention and @role="alert"]')->length);
        foreach (['product-id', 'movement-date', 'quantity', 'reason'] as $field) {
            $this->assertLinkedError($firstHtml, $prefix.'-'.$field);
        }
        $form->set('product_id', $this->product->id)->set('unit_id', -1);
        if ($prefix !== 'stock-transfer') {
            $form->set('unit_cost_base', '-1');
        }
        $form->call('save')->assertHasErrors(['unit_id']);
        $this->assertLinkedError($form->html(false), $prefix.'-unit-id');
        if ($prefix !== 'stock-transfer') {
            $form->assertHasErrors(['unit_cost_base']);
            $this->assertLinkedError($form->html(false), $prefix.'-unit-cost');
        }
        $this->assertSame($before, [StockMovement::count(), PostingBatch::count()]);
    }

    #[DataProvider('forms')]
    public function test_invalid_retry_clears_previous_success_without_posting_again(string $component, string $prefix, string $locale): void
    {
        $this->locale($locale);
        $form = Livewire::test($component)
            ->set('product_id', $this->product->id)
            ->set('quantity', '2')
            ->set('movement_date', now()->toDateString());

        if ($prefix === 'stock-transfer') {
            Livewire::test(OpeningStockForm::class)
                ->set('product_id', $this->product->id)
                ->set('warehouse_id', $this->warehouse->id)
                ->set('quantity', '10')
                ->set('unit_cost_base', '5')
                ->call('save')
                ->assertHasNoErrors();
            $destination = Warehouse::create([
                'company_id' => $this->company->id,
                'code' => 'RETRY-'.strtoupper($locale),
                'name_ar' => 'مستودع وجهة',
                'name_en' => 'Retry Destination',
                'active' => true,
                'is_default' => false,
                'created_by' => $this->owner->id,
            ]);
            $form->set('source_warehouse_id', $this->warehouse->id)
                ->set('destination_warehouse_id', $destination->id);
        } else {
            $form->set('warehouse_id', $this->warehouse->id)->set('unit_cost_base', '5');
            if ($prefix === 'stock-adjustment') {
                $form->set('type', StockMovement::TYPE_ADJUSTMENT_INCREASE)->set('reason', 'Count correction');
            }
        }

        $form->call('save')->assertHasNoErrors();
        $this->assertNotNull($form->get('successMessage'));
        $afterSuccess = [StockMovement::count(), PostingBatch::count()];
        $form->set('quantity', '')->call('save')
            ->assertHasErrors(['quantity'])
            ->assertSet('successMessage', null)
            ->assertSet('errorMessage', null);
        $this->assertSame($afterSuccess, [StockMovement::count(), PostingBatch::count()]);
    }

    #[DataProvider('forms')]
    public function test_tracked_stock_lot_fields_remain_visible_and_errors_linked(string $component, string $prefix, string $locale): void
    {
        $this->locale($locale);
        $this->product->update(['track_expiry' => true]);
        $form = Livewire::test($component)->set('product_id', $this->product->id);
        $xpath = $this->xpath($form->html(false));
        if ($prefix === 'stock-transfer') {
            $secondWarehouse = Warehouse::create([
                'company_id' => $this->company->id,
                'code' => 'WH-LOT-'.strtoupper($locale),
                'name_ar' => 'مستودع وجهة',
                'name_en' => 'Lot Destination',
                'active' => true,
                'is_default' => false,
                'created_by' => $this->owner->id,
            ]);
            $this->assertSame(1, $xpath->query('//select[@id="inventory-lot" and not(ancestor::details)]')->length);
            $form->set('source_warehouse_id', $this->warehouse->id)
                ->set('destination_warehouse_id', $secondWarehouse->id)
                ->set('quantity', '1')
                ->set('lot_id', null)
                ->call('save')
                ->assertHasErrors(['lot_id']);
            $this->assertLinkedError($form->html(false), 'inventory-lot', true);
            $form->set('lot_id', -1)->call('save')->assertHasErrors(['lot_id']);
            $this->assertLinkedError($form->html(false), 'inventory-lot', true);
        } else {
            foreach (['lot-number', 'expiry-date'] as $field) {
                $this->assertSame(1, $xpath->query('//input[@id="'.$prefix.'-'.$field.'" and not(ancestor::details)]')->length);
            }
            if ($prefix === 'opening-stock') {
                $missingExpiry = Livewire::test($component)
                    ->set('product_id', $this->product->id)
                    ->set('warehouse_id', $this->warehouse->id)
                    ->set('quantity', '2')
                    ->set('unit_cost_base', '5')
                    ->set('expiry_date', '')
                    ->call('save')
                    ->assertHasErrors(['expiry_date']);
                $this->assertLinkedError($missingExpiry->html(false), 'opening-stock-expiry-date');
            } else {
                $outbound = Livewire::test($component)
                    ->set('product_id', $this->product->id)
                    ->set('warehouse_id', $this->warehouse->id)
                    ->set('type', StockMovement::TYPE_ADJUSTMENT_DECREASE)
                    ->set('quantity', '1')
                    ->set('reason', 'Shortage check')
                    ->set('lot_id', null);
                $this->assertSame(1, $this->xpath($outbound->html(false))->query('//select[@id="inventory-lot" and not(ancestor::details)]')->length);
                $outbound->call('save')->assertHasErrors(['lot_id']);
                $this->assertLinkedError($outbound->html(false), 'inventory-lot', true);
            }
            $form->set('lot_number', str_repeat('L', 129))->set('expiry_date', 'invalid')->call('save')->assertHasErrors(['lot_number', 'expiry_date']);
            $this->assertLinkedError($form->html(false), $prefix.'-lot-number');
            $this->assertLinkedError($form->html(false), $prefix.'-expiry-date');
        }
        $this->assertSame(0, StockMovement::count());
        $this->assertSame(0, PostingBatch::count());
    }

    public function test_cost_controls_remain_server_redacted_and_opening_requires_cost_permission(): void
    {
        $adjustOnly = $this->customActor(['inventory.stock.adjust']);
        $this->activate($adjustOnly);
        $form = Livewire::test(StockAdjustmentForm::class)->set('product_id', $this->product->id);
        $this->assertSame(0, $this->xpath($form->html(false))->query('//*[@id="stock-adjustment-unit-cost"]')->length);
        $form->set('warehouse_id', $this->warehouse->id)
            ->set('type', StockMovement::TYPE_ADJUSTMENT_INCREASE)
            ->set('quantity', '1')
            ->set('unit_cost_base', '10')
            ->set('reason', 'Forged cost test')
            ->call('save')
            ->assertForbidden();
        Livewire::test(OpeningStockForm::class)->assertForbidden();
        Livewire::test(StockTransferForm::class)->assertForbidden();

        $transferOnly = $this->customActor(['inventory.stock.transfer']);
        $this->activate($transferOnly);
        $transfer = Livewire::test(StockTransferForm::class)->assertOk();
        $this->assertSame(0, $this->xpath($transfer->html(false))->query('//*[contains(@id,"unit-cost")]')->length);
        Livewire::test(OpeningStockForm::class)->assertForbidden();
        Livewire::test(StockAdjustmentForm::class)->assertForbidden();
        $this->assertSame(0, StockMovement::count());
        $this->assertSame(0, PostingBatch::count());
    }

    #[DataProvider('locales')]
    public function test_inventory_entry_routes_render_rtl_ltr_and_assistant_entry_after_heading(string $locale): void
    {
        $this->locale($locale);
        config(['ai_assistant.enabled' => true]);
        AiCompanyPolicy::create([
            'company_id' => $this->company->id,
            'enabled' => true,
            'settings' => [
                'global_button_enabled' => true,
                'intents' => ['sales' => true, 'purchase' => true],
            ],
        ]);

        foreach (['inventory.opening-stock.create', 'inventory.adjustments.create', 'inventory.transfers.create'] as $routeName) {
            $response = $this->get(route($routeName));
            $response->assertOk();
            $content = $response->getContent();
            $expectedDir = $locale === 'ar' ? 'dir="rtl"' : 'dir="ltr"';
            $this->assertStringContainsString($expectedDir, $content);
            $this->assertStringContainsString('data-entry-form', $content);
            $headingPos = strpos($content, '<h1');
            $assistantPos = strpos($content, 'wire:name="ai.assistant-entry"');
            $this->assertNotFalse($headingPos);
            $this->assertNotFalse($assistantPos);
            $this->assertGreaterThan($headingPos, $assistantPos);
        }
    }

    /** @return list<array{string}> */
    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    private function locale(string $locale): void
    {
        $this->owner->update(['locale' => $locale]);
        session()->put('locale', $locale);
        app()->setLocale($locale);
        $this->activate($this->owner->fresh());
    }

    private function assertAccessibleEntryControls(string $html): void
    {
        $this->assertStringNotContainsString('text-[9px]', $html);
        $this->assertStringNotContainsString('text-[10px]', $html);
        $this->assertStringNotContainsString('text-[11px]', $html);

        $xpath = $this->xpath($html);
        $ids = [];
        foreach ($xpath->query('//*[@id]') as $element) {
            if (! $element instanceof DOMElement) {
                continue;
            }
            $id = $element->getAttribute('id');
            $this->assertNotContains($id, $ids, 'Duplicate ID: '.$id);
            $ids[] = $id;
        }

        foreach ($xpath->query('//input|//select|//textarea') as $control) {
            if (! $control instanceof DOMElement) {
                continue;
            }
            $bound = false;
            foreach ($control->attributes as $attr) {
                if (str_starts_with($attr->name, 'wire:model')) {
                    $bound = true;
                    break;
                }
            }
            if (! $bound) {
                continue;
            }
            $id = $control->getAttribute('id');
            $this->assertNotSame('', $id);
            $hasLabel = $xpath->query('//label[@for="'.$id.'"]')->length > 0;
            $ariaLabel = trim($control->getAttribute('aria-label'));
            $this->assertTrue($hasLabel || $ariaLabel !== '', 'Control missing accessible name: '.$id);

            $classes = $control->getAttribute('class');
            if ($control->tagName !== 'textarea') {
                $this->assertTrue(
                    str_contains($classes, 'min-h-11') || str_contains($classes, 'min-h-[44px]'),
                    'Missing 44px mobile touch height on '.$id
                );
            }
            $this->assertStringContainsString('text-base', $classes, 'Missing 16px mobile font floor on '.$id);
            $this->assertStringContainsString('lg:text-sm', $classes, 'Missing 14px desktop font class on '.$id);
        }
    }

    private function assertLinkedError(string $html, string $id, bool $hasHint = false): void
    {
        $xpath = $this->xpath($html);
        $control = $xpath->query('//*[@id="'.$id.'"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $control);
        $this->assertSame('true', $control->getAttribute('aria-invalid'));
        $this->assertContains($id.'-error', preg_split('/\s+/', trim($control->getAttribute('aria-describedby'))));
        if ($hasHint) {
            $this->assertStringContainsString('inventory-lot-hint', $control->getAttribute('aria-describedby'));
        }
        $error = $xpath->query('//*[@id="'.$id.'-error" and @role="alert"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $error);
        $this->assertNotSame('', trim($error->textContent));
        $this->assertStringContainsString('text-base', $control->getAttribute('class'));
        $this->assertStringContainsString('lg:text-sm', $control->getAttribute('class'));
        $this->assertStringContainsString(':disabled="documentBusy || saving"', $html);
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
