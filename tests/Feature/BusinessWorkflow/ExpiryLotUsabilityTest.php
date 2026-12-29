<?php

declare(strict_types=1);

namespace Tests\Feature\BusinessWorkflow;

use App\Actions\Company\CreateCompanyAction;
use App\Actions\Company\UpdateExpiryWarningDaysAction;
use App\Application\Inventory\AvailableLotQuery;
use App\Livewire\Pages\Inventory\ExpiryCenter;
use App\Livewire\Pages\Inventory\StockAdjustmentForm;
use App\Livewire\Pages\Inventory\StockTransferForm;
use App\Livewire\Pages\Products\ProductDetail;
use App\Models\CompanyInventorySettings;
use App\Models\InventoryLot;
use App\Models\InventoryLotBalance;
use App\Models\PostingBatch;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Inventory\ProductCatalogService;
use App\Support\Tenancy\CompanyContext;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Feature\Phase8\PositionTestCase;

final class ExpiryLotUsabilityTest extends PositionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-15 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_warning_setting_only_changes_warning_days_and_is_audited_without_economic_writes(): void
    {
        $before = CompanyInventorySettings::whereKey($this->company->id)->firstOrFail()->toArray();
        $this->assertZeroEconomicWrites(function (): void {
            Livewire::test(ExpiryCenter::class)->set('warningDays', '14')->call('saveWarningDays')->assertHasNoErrors();
        });
        $after = CompanyInventorySettings::whereKey($this->company->id)->firstOrFail()->toArray();
        $this->assertSame(14, $after['default_expiry_warning_days']);
        unset($before['updated_at'], $after['updated_at'], $before['default_expiry_warning_days'], $after['default_expiry_warning_days']);
        $this->assertSame($before, $after);
        $this->assertDatabaseHas('audit_events', ['company_id' => $this->company->id, 'event_key' => 'company.expiry_warning_updated']);
    }

    public function test_warning_window_is_inclusive_and_does_not_reclassify_expired_lots(): void
    {
        app(UpdateExpiryWarningDaysAction::class)->execute($this->company, 14, $this->owner);
        foreach (['yesterday' => '2026-10-14', 'today' => '2026-10-15', 'boundary' => '2026-10-29', 'outside' => '2026-10-30', 'unknown' => null] as $name => $expiry) {
            $this->postOpeningStock($this->stockProduct, $this->warehouseA, '3', '17.123456', lotNumber: $name, expiryDate: $expiry);
        }
        $this->assertZeroEconomicWrites(function (): void {
            Livewire::test(ExpiryCenter::class)->set('timeframeFilter', 'warning')
                ->assertViewHas('savedWarningDays', 14)
                ->assertDontSee('wire:click="openDisposalModal(', false)
                ->assertDontSee('2026-10-15 00:00:00')
                ->assertViewHas('lotBalances', fn ($lots) => $lots->pluck('lot.lot_number')->all() === ['today', 'boundary']);
            Livewire::test(ExpiryCenter::class)->set('timeframeFilter', 'expired')
                ->assertSee('wire:click="openDisposalModal(', false)
                ->assertViewHas('lotBalances', fn ($lots) => $lots->pluck('lot.lot_number')->all() === ['yesterday']);
        });
    }

    public function test_product_and_expiry_views_share_the_company_day_warning_preference_and_lot_order(): void
    {
        $this->company->update(['timezone' => 'Asia/Hebron']);
        app(UpdateExpiryWarningDaysAction::class)->execute($this->company, 7, $this->owner);
        foreach (['unknown' => null, 'soon' => '2026-10-22', 'today' => '2026-10-15'] as $lot => $expiry) {
            $this->postOpeningStock($this->stockProduct, $this->warehouseA, '3', '17', lotNumber: $lot, expiryDate: $expiry);
        }
        Carbon::setTestNow(Carbon::parse('2026-10-14 23:30:00', 'UTC'));
        $this->assertZeroEconomicWrites(function (): void {
            foreach (['ar', 'en'] as $locale) {
                app()->setLocale($locale);
                $views = [
                    'lots' => Livewire::test(ProductDetail::class, ['publicId' => $this->stockProduct->public_id])->call('setTab', 'lots'),
                    'lotBalances' => Livewire::test(ExpiryCenter::class),
                ];
                foreach ($views as $key => $page) {
                    $page->assertViewHas($key, fn ($rows) => $rows->pluck('lot.lot_number')->all() === ['today', 'soon', 'unknown'])
                        ->assertViewHas('savedWarningDays', 7)
                        ->assertViewHas('expiryReferenceDate', fn ($date) => $date->toDateString() === '2026-10-15')
                        ->assertSee(__('inventory.lot_today_status'))->assertSee(__('inventory.lot_unknown_expiry'))
                        ->assertSeeHtml('>7</bdi>');
                }
            }
        });
    }

    public function test_historical_adjustment_labels_lots_on_the_same_date_used_for_eligibility(): void
    {
        $this->postOpeningStock($this->stockProduct, $this->warehouseA, '3', '17', lotNumber: 'historical', expiryDate: '2026-10-14');
        Livewire::test(StockAdjustmentForm::class)->set('warehouse_id', $this->warehouseA->id)
            ->set('type', StockMovement::TYPE_ADJUSTMENT_DECREASE)->set('product_id', $this->stockProduct->id)
            ->set('movement_date', '2026-10-14')->assertSee('historical')
            ->assertSee(__('inventory.lot_on_date_status'))->assertDontSee(__('inventory.lot_today_status'))
            ->set('movement_date', '2026-10-15')->assertViewHas('availableLots', fn ($lots) => $lots->isEmpty())
            ->set('movement_date', '2026-02-31')->assertViewHas('lotReferenceIsToday', true);
    }

    public function test_invalid_warning_values_do_not_save_and_readers_cannot_change_the_preference(): void
    {
        foreach (['0', '366', '1.5', 'abc', ''] as $value) {
            Livewire::test(ExpiryCenter::class)->set('warningDays', $value)->call('saveWarningDays')->assertHasErrors('warningDays');
        }
        $this->assertSame(30, CompanyInventorySettings::whereKey($this->company->id)->value('default_expiry_warning_days'));
        $reader = $this->customActor(['inventory.stock.view']);
        $this->activate($reader);
        Livewire::test(ExpiryCenter::class)->assertDontSee(__('inventory.save_warning'))->set('warningDays', '14')->call('saveWarningDays')->assertForbidden();
        $this->assertSame(30, CompanyInventorySettings::whereKey($this->company->id)->value('default_expiry_warning_days'));
    }

    public function test_action_rechecks_revoked_permissions_and_cross_company_context(): void
    {
        $actor = $this->customActor(['inventory.stock.view', 'settings.company.manage']);
        $this->activate($actor);
        $component = Livewire::test(ExpiryCenter::class);
        Role::where('company_id', $this->company->id)->where('name', 'CustomRole_'.$actor->id)->firstOrFail()->revokePermissionTo('settings.company.manage');
        $component->set('warningDays', '10')->call('saveWarningDays')->assertForbidden();
        $this->activate($this->owner);
        $context = app(CompanyContext::class);
        $context->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'Synthetic other company', 'base_currency_code' => 'ILS']);
        $context->setCompany($this->company, $this->owner);
        try {
            app(UpdateExpiryWarningDaysAction::class)->execute($other, 10, $this->owner);
            $this->fail('A different company must be rejected.');
        } catch (AuthorizationException) {
            $this->assertSame(30, CompanyInventorySettings::withoutGlobalScopes()->whereKey($other->id)->value('default_expiry_warning_days'));
        }
    }

    public function test_lot_picker_has_stable_expiry_order_base_units_status_and_no_costs_in_both_languages(): void
    {
        foreach (['unknown' => null, 'later' => '2026-11-01', 'today' => '2026-10-15', 'expired' => '2026-10-14'] as $name => $expiry) {
            $this->postOpeningStock($this->stockProduct, $this->warehouseA, '3', '17.123456', lotNumber: $name, expiryDate: $expiry);
        }
        $lots = app(AvailableLotQuery::class)->get($this->company->id, $this->stockProduct->id, $this->warehouseA->id);
        $this->assertSame(['expired', 'today', 'later', 'unknown'], $lots->pluck('lot.lot_number')->all());
        Livewire::test(ProductDetail::class, ['publicId' => $this->stockProduct->public_id])
            ->call('setTab', 'lots')
            ->assertViewHas('lots', fn ($page) => $page->getCollection()->pluck('lot.lot_number')->all() === ['expired', 'today', 'later', 'unknown']);
        $reader = $this->customActor(['inventory.stock.transfer', 'inventory.stock.adjust']);
        $this->activate($reader);
        $this->assertZeroEconomicWrites(function (): void {
            foreach (['ar', 'en'] as $locale) {
                app()->setLocale($locale);
                Livewire::test(StockTransferForm::class)->set('source_warehouse_id', $this->warehouseA->id)->set('product_id', $this->stockProduct->id)
                    ->assertSee(__('inventory.base_available'))->assertSee($this->baseUnit->name())->assertSee(__('inventory.lot_expired_status'))
                    ->assertSee(__('inventory.lot_today_status'))->assertSee(__('inventory.lot_unknown_expiry'))->assertDontSee('17.123456')->assertDontSee('17.12');
                Livewire::test(StockAdjustmentForm::class)->set('warehouse_id', $this->warehouseA->id)->set('product_id', $this->stockProduct->id)
                    ->set('type', StockMovement::TYPE_ADJUSTMENT_DECREASE)->assertSee(__('inventory.base_available'))->assertDontSee('17.123456')->assertDontSee('17.12');
            }
        });
    }

    public function test_product_warehouse_and_adjustment_direction_changes_clear_lot_and_unit_state(): void
    {
        $movement = $this->postOpeningStock($this->stockProduct, $this->warehouseA, '3', '17', lotNumber: 'reset', expiryDate: '2026-11-01');
        Livewire::test(StockTransferForm::class)->set('product_id', $this->stockProduct->id)->assertSet('unit_id', $this->baseUnit->id)
            ->set('lot_id', $movement->lot_id)->set('source_warehouse_id', $this->warehouseB->id)->assertSet('lot_id', null)
            ->assertSee(__('inventory.no_available_lots'))->set('product_id', null)->assertSet('unit_id', null);
        Livewire::test(StockAdjustmentForm::class)->set('product_id', $this->stockProduct->id)->set('lot_id', $movement->lot_id)
            ->set('warehouse_id', $this->warehouseB->id)->assertSet('lot_id', null)
            ->set('lot_id', $movement->lot_id)->set('type', StockMovement::TYPE_ADJUSTMENT_DECREASE)->assertSet('lot_id', null)
            ->set('product_id', null)->assertSet('unit_id', null);
    }

    public function test_transfer_retry_after_depleting_lot_reuses_the_canonical_result(): void
    {
        $movement = $this->postOpeningStock($this->stockProduct, $this->warehouseA, '3', '17', lotNumber: 'retry', expiryDate: '2026-11-01');
        $form = Livewire::test(StockTransferForm::class)->set('product_id', $this->stockProduct->id)
            ->set('source_warehouse_id', $this->warehouseA->id)->set('destination_warehouse_id', $this->warehouseB->id)
            ->set('quantity', '3')->set('lot_id', $movement->lot_id);
        $key = $form->get('formIdempotencyKey');
        $form->call('save')->assertHasNoErrors()->assertSet('errorMessage', null);
        $before = [StockMovement::count(), PostingBatch::count()];
        $form->set('formIdempotencyKey', $key)->set('quantity', '3')->set('lot_id', $movement->lot_id)->call('save')->assertSet('errorMessage', null);
        $this->assertSame($before, [StockMovement::count(), PostingBatch::count()]);
    }

    public function test_foreign_product_hook_and_company_switch_cannot_expose_lot_or_unit_data(): void
    {
        $form = Livewire::test(StockTransferForm::class)->set('product_id', $this->stockProduct->id);
        $context = app(CompanyContext::class);
        $context->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'Synthetic other company', 'base_currency_code' => 'ILS']);
        $context->setCompany($other, $this->owner);
        $foreign = app(ProductCatalogService::class)->createProduct($other, [
            'name_ar' => 'Foreign product must not render', 'sku' => 'FOREIGN-LOT', 'product_type' => 'stock',
            'base_unit_id' => Unit::where('company_id', $other->id)->firstOrFail()->id,
            'track_stock' => true, 'track_expiry' => true, 'active' => true,
        ], $this->owner->id);
        $form->set('quantity', '1')->assertForbidden();
        $context->setCompany($this->company, $this->owner);
        Livewire::test(StockAdjustmentForm::class)->set('product_id', $foreign->id)->assertSet('unit_id', null)->assertDontSee('Foreign product must not render');
        $this->assertSame(0, InventoryLot::withoutGlobalScopes()->where('company_id', $other->id)->count());
    }

    public function test_a_stale_lot_cannot_commit_a_transfer_from_the_old_source_warehouse(): void
    {
        $movement = $this->postOpeningStock($this->stockProduct, $this->warehouseA, '3', '17', lotNumber: 'stale', expiryDate: '2026-11-01');
        $form = Livewire::test(StockTransferForm::class)->set('product_id', $this->stockProduct->id)
            ->set('source_warehouse_id', $this->warehouseA->id)->set('destination_warehouse_id', $this->warehouseB->id)
            ->set('quantity', '1')->set('lot_id', $movement->lot_id);
        $this->postStockTransfer($this->warehouseA, $this->warehouseB, $this->stockProduct, '3', lotId: $movement->lot_id);
        $this->assertZeroEconomicWrites(function () use ($form): void {
            $form->call('save');
            $this->assertNotNull($form->get('errorMessage'));
        });
    }

    public function test_expiry_modal_rechecks_adjust_permission_after_the_page_was_opened(): void
    {
        $movement = $this->postOpeningStock($this->stockProduct, $this->warehouseA, '3', '17', lotNumber: 'disposal', expiryDate: '2026-10-14');
        $actor = $this->customActor(['inventory.stock.view', 'inventory.stock.adjust']);
        $this->activate($actor);
        $component = Livewire::test(ExpiryCenter::class);
        Role::where('company_id', $this->company->id)->where('name', 'CustomRole_'.$actor->id)->firstOrFail()->revokePermissionTo('inventory.stock.adjust');
        $balanceId = $movement->lot->balances()->where('warehouse_id', $this->warehouseA->id)->firstOrFail()->id;
        $this->assertZeroEconomicWrites(fn () => $component->call('openDisposalModal', $balanceId)->assertForbidden());
    }

    public function test_stock_adjustment_form_deduplicates_base_unit_option_and_localizes_arabic_reason_attribute(): void
    {
        app()->setLocale('ar');

        $form = Livewire::test(StockAdjustmentForm::class)
            ->set('warehouse_id', $this->warehouseA->id)
            ->set('product_id', $this->stockProduct->id)
            ->assertViewHas('availableUnits', fn ($units): bool => $units->pluck('id')->all() === [$this->baseUnit->id]);

        $this->assertSame(
            1,
            substr_count($form->html(false), '<option value="'.$this->baseUnit->id.'">')
        );

        $boxUnit = Unit::create([
            'public_id' => (string) Str::ulid(),
            'company_id' => (int) $this->company->id,
            'code' => 'BOX12',
            'name_ar' => 'كرتون',
            'name_en' => 'Box 12',
            'symbol_ar' => 'كرتون',
            'symbol_en' => 'box',
            'allows_fraction' => false,
            'decimal_places' => 0,
            'active' => true,
        ]);
        ProductUnit::create([
            'company_id' => $this->company->id,
            'product_id' => $this->stockProduct->id,
            'unit_id' => $boxUnit->id,
            'conversion_to_base' => '12.000000',
            'is_base' => false,
            'is_default_purchase' => false,
            'is_default_sale' => false,
            'active' => true,
        ]);

        $withAltForm = Livewire::test(StockAdjustmentForm::class)
            ->set('warehouse_id', $this->warehouseA->id)
            ->set('product_id', $this->stockProduct->id)
            ->assertViewHas('availableUnits', fn ($units): bool => $units->pluck('id')->all() === [$this->baseUnit->id, $boxUnit->id]);
        $this->assertSame(
            1,
            substr_count($withAltForm->html(false), '<option value="'.$this->baseUnit->id.'">')
        );

        $this->assertZeroEconomicWrites(function () use ($form): void {
            $form->set('type', StockMovement::TYPE_ADJUSTMENT_INCREASE)
                ->set('quantity', '1')
                ->set('reason', '')
                ->call('save')
                ->assertHasErrors(['reason']);

            $reasonError = $form->errors()->first('reason');
            $this->assertStringContainsString(__('inventory.reason'), $reasonError);
            $this->assertStringNotContainsString('reason', $reasonError);
            $form->assertSee(__('inventory.reason'))
                ->assertDontSee('حقل reason');
        });
    }

    public function test_stock_adjustment_excludes_expired_lots_rejects_forged_expired_lot_and_allows_historical_non_expired_movement_date(): void
    {
        $expiredMovement = $this->postOpeningStock($this->stockProduct, $this->warehouseA, '3', '17', date: '2026-10-01', lotNumber: 'LOT-EXP-1', expiryDate: '2026-10-14');
        $todayMovement = $this->postOpeningStock($this->stockProduct, $this->warehouseA, '3', '17', date: '2026-10-01', lotNumber: 'LOT-TODAY-1', expiryDate: '2026-10-15');
        $laterMovement = $this->postOpeningStock($this->stockProduct, $this->warehouseA, '3', '17', date: '2026-10-01', lotNumber: 'LOT-LATER-1', expiryDate: '2026-11-01');
        $unknownMovement = $this->postOpeningStock($this->stockProduct, $this->warehouseA, '3', '17', date: '2026-10-01', lotNumber: 'LOT-UNK-1', expiryDate: null);

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach ([StockMovement::TYPE_DAMAGE_OR_LOSS, StockMovement::TYPE_ADJUSTMENT_DECREASE] as $outboundType) {
                $form = Livewire::test(StockAdjustmentForm::class)
                    ->set('warehouse_id', $this->warehouseA->id)
                    ->set('product_id', $this->stockProduct->id)
                    ->set('type', $outboundType)
                    ->assertViewHas('availableLots', function ($lots) use ($expiredMovement, $todayMovement, $laterMovement, $unknownMovement): bool {
                        $ids = $lots->pluck('lot_id')->all();

                        return ! in_array($expiredMovement->lot_id, $ids, true)
                            && in_array($todayMovement->lot_id, $ids, true)
                            && in_array($laterMovement->lot_id, $ids, true)
                            && in_array($unknownMovement->lot_id, $ids, true);
                    });

                $form->assertDontSee('LOT-EXP-1');
                $document = new \DOMDocument;
                @$document->loadHTML($form->html());
                $options = (new \DOMXPath($document))->query('//select[@id="inventory-lot"]/option[@value="'.$expiredMovement->lot_id.'"]');
                $this->assertSame(0, $options->length);

                $this->assertZeroEconomicWrites(function () use ($form, $expiredMovement): void {
                    $form->set('lot_id', $expiredMovement->lot_id)
                        ->set('quantity', '1')
                        ->set('reason', 'Forged expired lot attempt')
                        ->call('save')
                        ->assertHasErrors(['lot_id'])
                        ->assertSee(__('inventory.expired_lot_use_expiry_center'))
                        ->assertDontSee('has expired as of');

                    $this->assertSame(__('inventory.expired_lot_use_expiry_center'), $form->errors()->first('lot_id'));
                });
            }
        }

        // Cross-company forged lot_id must also fail validation with zero economic writes.
        $context = app(CompanyContext::class);
        $context->clear();
        $other = app(CreateCompanyAction::class)->execute($this->owner, ['name_ar' => 'Other Co', 'base_currency_code' => 'ILS']);
        $context->setCompany($other, $this->owner);
        $otherWarehouse = Warehouse::where('company_id', $other->id)->firstOrFail();
        $otherUnit = Unit::where('company_id', $other->id)->firstOrFail();
        $otherProduct = app(ProductCatalogService::class)->createProduct($other, [
            'name_ar' => 'منتج خارجي', 'sku' => 'OTH-EXP-1', 'product_type' => 'stock',
            'base_unit_id' => $otherUnit->id, 'track_stock' => true, 'track_expiry' => true, 'active' => true,
        ], $this->owner->id);
        $otherLot = InventoryLot::create([
            'company_id' => $other->id,
            'product_id' => $otherProduct->id,
            'lot_number' => 'FOREIGN-LOT-1',
            'expiry_date' => '2026-12-01',
            'received_date' => '2026-10-01',
            'source_type' => 'opening_balance',
            'source_id' => $otherWarehouse->id,
        ]);
        $context->setCompany($this->company, $this->owner);

        $this->assertZeroEconomicWrites(function () use ($otherLot): void {
            Livewire::test(StockAdjustmentForm::class)
                ->set('warehouse_id', $this->warehouseA->id)
                ->set('product_id', $this->stockProduct->id)
                ->set('type', StockMovement::TYPE_DAMAGE_OR_LOSS)
                ->set('lot_id', $otherLot->id)
                ->set('quantity', '1')
                ->set('reason', 'Cross company forged lot')
                ->call('save')
                ->assertHasErrors(['lot_id']);
        });

        // Historical movement_date before lot expiry (2026-10-13 < 2026-10-14) exposes and permits the lot canonically.
        $historicalForm = Livewire::test(StockAdjustmentForm::class)
            ->set('warehouse_id', $this->warehouseA->id)
            ->set('product_id', $this->stockProduct->id)
            ->set('type', StockMovement::TYPE_DAMAGE_OR_LOSS)
            ->set('movement_date', '2026-10-13')
            ->assertViewHas('availableLots', fn ($lots): bool => in_array($expiredMovement->lot_id, $lots->pluck('lot_id')->all(), true));

        $historicalForm->assertSee('wire:model.live="movement_date"', false)
            ->set('lot_id', $expiredMovement->lot_id)
            ->set('movement_date', '2026-10-20')
            ->assertSet('lot_id', null)
            ->assertViewHas('availableLots', fn ($lots): bool => ! in_array($expiredMovement->lot_id, $lots->pluck('lot_id')->all(), true))
            ->set('movement_date', '2026-10-13')
            ->assertSet('lot_id', null)
            ->assertViewHas('availableLots', fn ($lots): bool => in_array($expiredMovement->lot_id, $lots->pluck('lot_id')->all(), true));

        $historicalForm->set('lot_id', $expiredMovement->lot_id)
            ->set('quantity', '1')
            ->set('reason', 'Historical damage before expiry')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('errorMessage', null)
            ->assertSet('successMessage', __('inventory.adjustment_success'));

        $this->assertDatabaseHas('stock_movements', [
            'company_id' => $this->company->id,
            'product_id' => $this->stockProduct->id,
            'warehouse_id' => $this->warehouseA->id,
            'lot_id' => $expiredMovement->lot_id,
            'movement_type' => StockMovement::TYPE_DAMAGE_OR_LOSS,
            'movement_date' => '2026-10-13',
            'quantity_delta_base' => '-1.000000',
        ]);
        $this->assertSame(
            '2.000000',
            InventoryLotBalance::where('company_id', $this->company->id)
                ->where('lot_id', $expiredMovement->lot_id)
                ->where('warehouse_id', $this->warehouseA->id)
                ->value('quantity_base')
        );
        $this->assertDatabaseHas('posting_batches', [
            'company_id' => $this->company->id,
            'source_type' => 'stock_adjustment',
            'posting_date' => '2026-10-13',
        ]);
    }
}
