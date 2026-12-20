<?php

declare(strict_types=1);

namespace Tests\Feature\Refinement;

use App\Livewire\Pages\Catalogs\CatalogComposer;
use App\Livewire\Pages\Products\BarcodeLabels;
use App\Models\Catalog;
use App\Models\ProductBarcode;
use App\Models\PublicShare;
use App\Services\Catalogs\CatalogService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Feature\Phase5E\Phase5ETestCase;

class CatalogWorkflowTest extends Phase5ETestCase
{
    public function test_list_search_and_back_use_real_links_and_keep_the_list_separate_from_the_editor(): void
    {
        $catalog = $this->draft();
        $other = $this->draft();
        $other->update(['name_ar' => 'قائمة أخرى', 'name_en' => 'Other']);
        $filters = ['q' => 'Summer', 'per_page' => 100];
        $index = route('catalogs.index', $filters);
        $edit = route('catalogs.edit', ['publicId' => $catalog->public_id, ...$filters]);

        $this->get($index)->assertOk()->assertSee('id="catalog-search"', false)
            ->assertSee($edit)->assertDontSee($other->public_id)
            ->assertDontSee('id="catalog-name-ar"', false);
        $this->get($edit)->assertOk()->assertSee($index.'#catalog-'.$catalog->public_id)
            ->assertSee('id="catalog-name-ar"', false);
        $this->get(route('catalogs.create'))->assertOk()->assertSee('wire:click="saveDraft"', false)
            ->assertDontSee('wire:click="publish"', false);
    }

    public function test_selection_survives_validation_without_sending_default_prices_to_a_restricted_editor(): void
    {
        $barcode = $this->barcode();
        $this->unit->update(['default_purchase_price_base' => '98765.123456', 'default_sale_price_base' => '87654.654321']);
        $this->activate($this->customActor(['catalogs.view', 'catalogs.manage', 'inventory.stock.view']));
        $component = Livewire::test(CatalogComposer::class)
            ->set('productSearch', $barcode->barcode)->assertSee('ITM-01')
            ->call('addProduct', $this->product->id)
            ->set('productSearch', 'NOT-A-MATCH')->assertSee(__('catalogs.no_matching_products'))
            ->call('saveDraft')->assertHasErrors(['headers.name_ar' => 'required'])
            ->assertSee(__('catalog_workflow.name_required'))->assertSet('items.0.product_id', $this->product->id)
            ->assertDontSeeHtml('id="catalog-show-prices"')->assertDontSeeHtml('wire:click="publish"');

        foreach (['98765.123456', '87654.654321', 'default_purchase_price_base', 'default_sale_price_base'] as $private) {
            $this->assertStringNotContainsString($private, $component->html(false));
        }
    }

    public function test_review_requires_price_acknowledgement_and_opening_share_does_not_create_access(): void
    {
        $catalog = $this->draft(priced: true, price: '0');
        $editor = Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])
            ->assertDontSeeHtml('wire:click="publish"')
            ->call('previewPublication')->assertHasNoErrors()
            ->assertSee('0.00 ILS')->assertSee('Tax included')->assertSeeHtml('id="catalog-price-ack"')
            ->call('publish')->assertHasErrors('general')
            ->set('priceAcknowledged', true)->call('publish')->assertHasNoErrors()
            ->call('openShare')->assertSee(__('catalog_workflow.open_password'))
            ->assertSeeHtml('wire:click="createOrRecoverLink"')->assertDontSee('api.whatsapp.com')
            ->set('shareExpires', now()->subDays(2)->toDateString())
            ->call('createOrRecoverLink')->assertHasErrors('shareExpires');

        $this->assertSame(0, PublicShare::count());
        $expires = now()->addDays(3)->toDateString();
        $editor->set('shareExpires', $expires)->set('sharePassword', 'test-password')
            ->call('createOrRecoverLink')->assertHasNoErrors()
            ->assertSee($expires)->assertSee(__('catalogs.status_password_protected'))
            ->assertSee('api.whatsapp.com')->assertSet('sharePassword', null)
            ->call('closeShare')->call('openShare')->assertSee($expires);
        $this->assertSame(1, PublicShare::count());

        PublicShare::firstOrFail()->update(['expires_at' => now()->subMinute()]);
        $editor->call('$refresh')->assertSet('url', null)
            ->assertDontSee('api.whatsapp.com')->assertSee(__('catalogs.link_expired_notice'));
    }

    public function test_replacement_hides_the_previous_link_and_qr_until_the_new_link_is_reviewed(): void
    {
        config(['app.url' => 'https://accounting.test']);
        $catalog = $this->publish($this->draft());
        $service = app(CatalogService::class);
        $first = $service->share($catalog->id);
        $editor = Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])
            ->call('openShare')->assertSee($first['url'])->call('showQr')->assertHasNoErrors()->assertSet('showQrModal', true);

        $next = $service->newLink($catalog->id, 'replace-'.$catalog->public_id);
        $editor->call('$refresh')->assertSet('url', null)->assertSet('qr', null)
            ->assertDontSee($first['url'])->assertDontSee($next['url'])->assertDontSee('api.whatsapp.com')
            ->assertSee(__('catalog_workflow.changed_link'))
            ->call('openShare')->assertSee($next['url'])->assertDontSee($first['url']);
        $this->assertSame(2, PublicShare::count());
    }

    public function test_old_link_cannot_open_the_access_editor_for_a_replacement_even_without_a_refresh(): void
    {
        $catalog = $this->publish($this->draft());
        $service = app(CatalogService::class);
        $first = $service->share($catalog->id);
        $stale = Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])
            ->call('openShare')->assertSee($first['url']);

        $replacement = $service->newLink($catalog->id, 'replacement', 'other-operator');
        $before = $replacement['share']->fresh()->getRawOriginal();
        $stale->call('openLinkAccess')->assertHasErrors('linkAccess')->assertSet('editingLinkAccess', false)
            ->assertSet('expectedState', null)->assertSet('url', null)
            ->assertDontSee($replacement['url'])->assertSee(__('catalog_workflow.changed_link'));
        $this->assertSame($before, $replacement['share']->fresh()->getRawOriginal());
        $stale->call('openShare')->assertSee($replacement['url'])
            ->call('openLinkAccess')->assertHasNoErrors()->assertSet('editingLinkAccess', true);
    }

    public function test_a_first_issue_request_can_only_recover_its_own_link(): void
    {
        $catalog = $this->publish($this->draft());
        $service = app(CatalogService::class);
        $first = Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])->call('openShare');
        $second = Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])->call('openShare');

        $first->call('createOrRecoverLink')->assertHasNoErrors();
        $url = $first->get('url');
        $this->assertNotEmpty($url);
        $first->call('createOrRecoverLink')->assertHasNoErrors()->assertSet('url', $url);
        $second->call('createOrRecoverLink')->assertHasErrors('share')
            ->assertSet('url', null)->assertDontSee($url);
        $replacement = $service->newLink($catalog->id, 'separate-operator');
        $first->call('createOrRecoverLink')->assertHasErrors('share')->assertSet('url', null)
            ->assertDontSee($replacement['url'])->assertDontSee($url);
        $this->assertSame(2, PublicShare::count());
        $this->assertTrue($replacement['share']->fresh()->isValid());
    }

    public function test_lost_first_issue_response_replays_only_the_original_grant_without_new_audits(): void
    {
        $catalog = $this->publish($this->draft());
        $expires = now($this->company->timezone)->addDays(3)->toDateString();
        $editor = Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])
            ->call('openShare')->set('sharePassword', 'same-password')->set('shareExpires', $expires);
        $beforeIssue = $editor->snapshot;
        $auditCount = fn (): int => DB::table('audit_events')->where('company_id', $this->company->id)->count();

        $editor->call('createOrRecoverLink')->assertHasNoErrors();
        $url = $editor->get('url');
        $this->assertNotEmpty($url);
        $issued = PublicShare::sole()->getRawOriginal();
        $afterIssue = $auditCount();

        // Resend the signed request from before success cleared the password and supplied the URL.
        $editor->snapshot = $beforeIssue;
        $editor->call('createOrRecoverLink')->assertHasNoErrors()->assertSet('url', $url)->assertSet('sharePassword', null);
        $this->assertSame($issued, PublicShare::sole()->getRawOriginal());
        $this->assertSame($afterIssue, $auditCount());

        $replacement = app(CatalogService::class)->newLink($catalog->id, 'another-link', 'same-password', $expires);
        $afterRotation = $auditCount();
        $current = $replacement['share']->fresh()->getRawOriginal();
        $editor->snapshot = $beforeIssue;
        $editor->call('createOrRecoverLink')->assertHasErrors('share')->assertSet('url', null)
            ->assertDontSee($url)->assertDontSee($replacement['url'])->assertDontSee('api.whatsapp.com')
            ->assertSee(__('catalog_workflow.reopen'));
        $this->assertSame(2, PublicShare::count());
        $this->assertSame($current, $replacement['share']->fresh()->getRawOriginal());
        $this->assertSame($afterRotation, $auditCount());
        $editor->call('openShare')->assertHasNoErrors()->assertSee($replacement['url']);
    }

    public function test_expired_grant_cannot_open_or_keep_an_editor_for_a_replacement(): void
    {
        $catalog = $this->publish($this->draft());
        $service = app(CatalogService::class);
        $service->share($catalog->id)['share']->update(['expires_at' => now()->subMinute()]);
        $expired = Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])
            ->call('openShare')->assertSee(__('catalogs.link_expired_notice'));
        $editing = Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])
            ->call('openLinkAccess')->assertHasNoErrors()->set('linkAccessPassword', 'unsaved-password');

        $replacement = $service->newLink($catalog->id, 'another-expired-link');
        $replacement['share']->update(['expires_at' => now()->subMinute()]);
        $before = $replacement['share']->fresh()->getRawOriginal();
        $expired->call('openLinkAccess')->assertHasErrors('linkAccess')->assertSee(__('catalog_workflow.reopen'));
        $editing->call('$refresh')->assertSet('editingLinkAccess', false)->assertSet('expectedState', null)
            ->assertSet('linkAccessPassword', null)->assertSet('linkAccessExpires', null)->assertSet('qr', null)
            ->assertSee(__('catalog_workflow.reopen'))->call('updateLinkAccess')->assertHasErrors('linkAccess');
        $this->assertSame($before, $replacement['share']->fresh()->getRawOriginal());
        $expired->call('openShare')->call('openLinkAccess')->assertHasNoErrors()->assertSet('editingLinkAccess', true);
    }

    public function test_first_issue_key_is_locked_before_submission(): void
    {
        $catalog = $this->publish($this->draft());
        $editor = Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])->call('openShare');
        $key = $editor->get('shareRequestKey');
        $this->assertNotEmpty($key);
        $editor->call('$refresh')->assertSet('shareRequestKey', $key);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $editor->set('shareRequestKey', 'different-key');
    }

    public function test_share_only_actor_cannot_rotate_a_grant_or_change_the_first_request_on_retry(): void
    {
        $catalog = $this->publish($this->draft());
        $this->activate($this->customActor(['catalogs.view', 'catalogs.share', 'inventory.stock.view']));
        $service = app(CatalogService::class);
        $first = $service->share($catalog->id, 'initial-password', requestKey: 'first-issue');
        $before = $first['share']->fresh()->getRawOriginal();

        foreach (['first-issue' => 'changed-password', 'different-issue' => 'initial-password'] as $key => $password) {
            try {
                $service->share($catalog->id, $password, requestKey: $key);
                $this->fail('A conflicting first issue succeeded.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('conflicts', $exception->getMessage());
            }
        }
        Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])
            ->call('openShare')->assertHasNoErrors()->assertSee($first['url'])
            ->assertDontSeeHtml('wire:click="openNewLink"')->call('issueNewLink')->assertForbidden();
        $this->assertSame($before, PublicShare::sole()->getRawOriginal());
    }

    public function test_timezone_change_while_editing_a_password_cannot_extend_a_legacy_grant(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 10, 15));
        $this->company->update(['timezone' => 'Asia/Hebron']);
        $catalog = $this->publish($this->draft());
        $grant = app(CatalogService::class)->share($catalog->id)['share'];
        $grant->update(['access_profile' => 'catalog_v1', 'expires_at' => '2026-10-23 22:30:00']);
        $before = $grant->fresh()->getRawOriginal();
        $page = Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])
            ->call('openLinkAccess')->assertSet('linkAccessExpires', '2026-10-24');
        $this->company->update(['timezone' => 'UTC']);

        $page->update([['method' => 'updateLinkAccess', 'params' => []]], ['linkAccessPassword' => 'new-password'])
            ->assertHasErrors('linkAccess')->assertSet('editingLinkAccess', false)->assertSet('linkAccessPassword', null);
        $this->assertSame($before, $grant->fresh()->getRawOriginal());
        Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])
            ->call('openLinkAccess')->assertSet('linkAccessExpires', '2026-10-23')
            ->set('linkAccessPassword', 'new-password')->call('updateLinkAccess')->assertHasNoErrors();
        $this->assertSame($before['expires_at'], $grant->fresh()->getRawOriginal('expires_at'));
        $this->assertNotNull($grant->fresh()->password_hash);
    }

    public function test_legacy_expiries_in_the_same_repeated_hebron_hour_include_their_different_offsets(): void
    {
        $this->company->update(['timezone' => 'Asia/Hebron']);
        $catalog = $this->publish($this->draft());
        $grant = app(CatalogService::class)->share($catalog->id)['share'];
        foreach (['22:30:00' => '+03:00', '23:30:00' => '+02:00'] as $time => $offset) {
            $grant->update(['access_profile' => 'catalog_v1', 'expires_at' => '2026-10-23 '.$time]);
            Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])
                ->call('openLinkAccess')->assertHasNoErrors()
                ->assertSee('2026-10-24 01:30:00 '.$offset)->assertSee('Asia/Hebron');
            $this->assertSame('2026-10-23 '.$time, $grant->fresh()->getRawOriginal('expires_at'));
        }
    }

    public function test_old_qr_action_cannot_renew_access_after_a_separate_revocation(): void
    {
        config(['app.url' => 'https://accounting.test']);
        $catalog = $this->publish($this->draft());
        $service = app(CatalogService::class);
        $first = $service->share($catalog->id);
        $editor = Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])
            ->call('openShare')->assertSee($first['url']);

        $service->state($catalog->id, 'revoked');
        $editor->call('showQr')->assertSet('url', null)->assertSet('qr', null)
            ->assertSet('showQrModal', false)->assertDontSee($first['url']);
        $this->assertSame(1, PublicShare::count());
        $this->assertFalse($first['share']->fresh()->isValid());
    }

    public function test_password_gate_and_revocation_keep_private_data_out_of_public_html(): void
    {
        $this->product->update(['default_sale_price_base' => '98231.47', 'default_purchase_cost_base' => '31754.26', 'description_en' => 'HIDDEN-COPY']);
        $catalog = $this->publish($this->draft());
        $url = app(CatalogService::class)->share($catalog->id, 'catalog-secret')['url'];
        Livewire::test(CatalogComposer::class, ['publicId' => $catalog->public_id])
            ->set('headers.name_en', 'PRIVATE-DRAFT')->call('saveDraft')->assertHasNoErrors();
        auth()->logout();

        $this->get($url.'?locale=en&password=catalog-secret')->assertOk()
            ->assertSee('method="POST"', false)->assertSee('name="_token"', false)
            ->assertDontSee('Summer')->assertDontSee('Food Item')->assertDontSee('catalog-secret');
        $this->post($url, ['password' => 'catalog-secret'])->assertRedirect();
        foreach (['en' => 'ltr', 'ar' => 'rtl'] as $locale => $direction) {
            $response = $this->get($url.'?locale='.$locale.'&password=DO-NOT-FORWARD')->assertOk()
                ->assertSee('lang="'.$locale.'" dir="'.$direction.'"', false)
                ->assertSee($locale === 'ar' ? 'سلعة غذائية' : 'Food Item')
                ->assertSee('format=pdf')->assertSee('window.print()');
            foreach (['PRIVATE-DRAFT', 'HIDDEN-COPY', 'ITM-01', 'DO-NOT-FORWARD', '98231.47', '31754.26', 'unit_ratio', 'product_id'] as $private) {
                $response->assertDontSee($private, false);
            }
        }

        $this->activate($this->owner);
        app(CatalogService::class)->state($catalog->id, 'revoked');
        auth()->logout();
        $this->get($url.'?locale=en')->assertNotFound()->assertDontSee('Food Item')->assertDontSee('Summer');
    }

    public function test_public_price_on_request_is_distinct_from_zero(): void
    {
        $service = app(CatalogService::class);
        $zero = $service->share($this->publish($this->draft(priced: true, price: '0'))->id);
        $blank = $service->share($this->publish($this->draft(priced: true))->id);
        auth()->logout();

        $this->get($zero['url'].'?locale=en')->assertOk()->assertSee('0.00 ILS')->assertDontSee('Price on request');
        $this->get($blank['url'].'?locale=en')->assertOk()->assertSee('Price on request')->assertDontSee('0.00 ILS');
    }

    public function test_labels_survive_search_and_only_a_current_valid_sheet_offers_printing(): void
    {
        $barcode = $this->barcode();
        $this->product->update(['default_sale_price_base' => '98231.47', 'default_purchase_cost_base' => '31754.26']);
        $this->activate($this->customActor(['inventory.stock.view', 'inventory.barcode_labels.print']));
        $field = 'quantities.'.$barcode->id;
        $labels = Livewire::test(BarcodeLabels::class, ['search' => $barcode->barcode])
            ->assertDontSeeHtml('contentWindow.print()')
            ->call('preview')->assertSet('showPreviewModal', false)
            ->call('selectBarcode', $barcode->id)
            ->set('search', 'NO-MATCH')->assertSee(__('labels.empty_search'))
            ->assertSee($barcode->barcode)->assertSet($field, 1)
            ->set($field, '2.5')->assertSee(__('catalog_workflow.quantity_error'))
            ->call('preview')->assertSet('previewHtml', null)
            ->set($field, '25')->assertSet($field, 25)->assertViewHas('sheets', 2)
            ->call('preview')->assertSet('showPreviewModal', true)
            ->assertSeeHtml('contentWindow.print()');

        $this->assertStringNotContainsString('onclick="window.print()', (string) $labels->get('previewHtml'));
        foreach (['98231.47', '31754.26', 'default_sale_price_base', 'default_purchase_cost_base'] as $private) {
            $this->assertStringNotContainsString($private, $labels->html(false));
        }
        $labels->set('preset', 'a4-2x7')->assertSet('showPreviewModal', false)
            ->assertSet('previewHtml', null)->assertDontSeeHtml('contentWindow.print()')
            ->set($field, '29')->assertViewHas('sheets', 3)
            ->call('removeBarcode', $barcode->id)->assertSet('quantities', []);
    }

    private function draft(bool $priced = false, ?string $price = null): Catalog
    {
        return app(CatalogService::class)->save(null, [
            'name_ar' => 'كتالوج الصيف', 'name_en' => 'Summer', 'locale' => 'en',
            'show_prices' => $priced, 'show_sku' => false, 'show_description' => false, 'show_images' => false,
            'currency_code' => $priced ? 'ILS' : null, 'tax_basis' => $priced ? 'Tax included' : null,
        ], [['product_id' => $this->product->id, 'unit_id' => $this->unit->unit_id, 'custom_price' => $price]]);
    }

    private function publish(Catalog $catalog): Catalog
    {
        $service = app(CatalogService::class);
        $preview = $service->preview($catalog->id);

        return $service->publish($catalog->id, $preview['revision'], $preview['hash'], 'review-'.$catalog->public_id);
    }

    private function barcode(): ProductBarcode
    {
        return ProductBarcode::create([
            'company_id' => $this->company->id, 'product_id' => $this->product->id,
            'unit_id' => $this->unit->unit_id, 'barcode' => 'LABEL-PIECE-001', 'type' => 'C128', 'is_primary' => true,
        ]);
    }
}
