<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Company;
use App\Models\CompanyLanguage;
use App\Models\User;
use App\Support\Assistant\WorkspaceContext;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AssistantWorkspaceViewTest extends TestCase
{
    public function test_disabled_rollout_and_missing_assistant_grant_leave_only_authorized_recovery(): void
    {
        $company = new Company(['public_id' => (string) Str::ulid()]);
        $company->id = 1;
        $tenant = $this->createStub(CompanyContext::class);
        $tenant->method('company')->willReturn($company);
        $tenant->method('hasCompany')->willReturn(true);
        $this->app->instance(CompanyContext::class, $tenant);
        $request = Request::create('/assistant');
        $request->setLaravelSession(new Store('test', new ArraySessionHandler(30)));
        $actor = $this->getMockBuilder(User::class)->onlyMethods(['can'])->getMock();
        $actor->public_id = (string) Str::ulid();
        $grants = ['sales.invoice.view'];
        $actor->expects($this->atLeastOnce())->method('can')->willReturnCallback(static function ($ability) use (&$grants) {
            return in_array($ability, $grants, true);
        });
        $request->setUserResolver(static fn () => $actor);
        config(['assistant_platform.enabled' => false]);
        self::assertNull(WorkspaceContext::forRequest($request));
        self::assertNull(WorkspaceContext::forRequest($request, full: true));

        $grants[] = 'money.receipt.view';
        $stopped = WorkspaceContext::forRequest($request, full: true);
        self::assertFalse($stopped['enabled']);
        self::assertFalse($stopped['canChangePrice']);
        self::assertNull($stopped['context']);
        config(['assistant_platform.enabled' => true]);
        self::assertNull(WorkspaceContext::forRequest($request));
        self::assertSame($stopped, WorkspaceContext::forRequest($request, full: true));
        $request->session()->migrate();
        $renewed = WorkspaceContext::forRequest($request, full: true);
        self::assertSame($stopped['key'], $renewed['key']);
        self::assertNotSame($stopped['proof'], $renewed['proof']);
        $actor->public_id = (string) Str::ulid();
        self::assertNotSame($stopped['key'], WorkspaceContext::forRequest($request, full: true)['key']);
        $actor->public_id = $stopped['actor'];
        $company->public_id = (string) Str::ulid();
        self::assertNotSame($stopped['key'], WorkspaceContext::forRequest($request, full: true)['key']);
    }

    public function test_page_and_context_share_localized_controls_and_restricted_document_destinations(): void
    {
        $company = new Company(['public_id' => (string) Str::ulid(), 'name_en' => 'Test shop', 'name_ar' => 'متجر الاختبار']);
        $company->setRelation('languages', collect([new CompanyLanguage(['locale' => 'en', 'enabled' => true])]));
        $user = new User(['public_id' => (string) Str::ulid(), 'name' => '<b>Operator</b>']);
        $this->actingAs($user);
        $tenant = $this->createStub(CompanyContext::class);
        $tenant->method('company')->willReturn($company);
        $this->app->instance(CompanyContext::class, $tenant);

        foreach (['ar', 'en'] as $locale) {
            $this->app->setLocale($locale);
            foreach ([false, true] as $full) {
                $gate = $this->createStub(Gate::class);
                $gate->method('check')->willReturn($full);
                $this->app->instance(Gate::class, $gate);
                $workspace = [
                    'full' => $full, 'enabled' => true, 'context' => null, 'canChangePrice' => $full,
                    'profiles' => false, 'workflows' => false, 'records' => false, 'updates' => false,
                    'privacy' => false, 'linkedReview' => null, 'messaging' => false,
                    'actor' => $user->public_id, 'company' => $company->public_id, 'key' => base64_encode(random_bytes(32)),
                ];
                $html = view('assistant.entry', compact('workspace'))->render();
                self::assertStringContainsString($company->displayName(), $html);
                self::assertStringContainsString('&lt;b&gt;Operator&lt;/b&gt;', $html);
                self::assertStringContainsString(__('assistant_workspace.message'), $html);
                self::assertStringNotContainsString('assistant_workspace.', $html);
                self::assertStringContainsString(__('assistant_workspace.records.opening_ref'), $html);
                self::assertStringContainsString("phase === 'recordSaved'", $html);
                self::assertStringNotContainsString('review in (phase', $html);
                self::assertSame(1, substr_count($html, "stockLabel('recordSaved')"));
                self::assertStringContainsString("aria-atomic=\"true\" x-text=\"receiptHasEffect ? stockLabel('recordSaved') : ''\"", $html);
                self::assertStringContainsString("x-text=\"receiptHasEffect ? '' : stockLabel(phase)", $html);
                self::assertStringContainsString(__('assistant_workspace.more_tasks'), $html);
                self::assertStringContainsString('x-bind:aria-expanded="expanded.toString()"', $html);
                self::assertStringNotContainsString('id="aw-cash-amount"', $html);
                $workspace['workflows'] = true;
                $cash = view('assistant.entry', compact('workspace'))->render();
                self::assertStringNotContainsString('assistant_workspace.', $cash);
                self::assertStringContainsString(__('assistant_workspace.cash_guide.today'), $cash);
                self::assertStringContainsString('@submit.prevent="reviewCash()"', $cash);
                self::assertStringNotContainsString('if (document.hidden) clearCash()', $cash);
                self::assertStringNotContainsString('@offline.window="clearCash()"', $cash);
                self::assertStringContainsString('@pagehide.window="invalidate()"', $cash);
                foreach (['amount', 'account', 'other', 'allocation', 'invoice'] as $field) {
                    self::assertSame(1, substr_count($cash, 'id="aw-cash-'.$field.'"'));
                    self::assertSame(1, substr_count($cash, 'for="aw-cash-'.$field.'"'));
                    self::assertSame(1, substr_count($cash, 'id="aw-cash-'.$field.'-error"'));
                }
                // Native maxlength truncates pasted numbers before exact validation can reject them.
                self::assertStringNotContainsString('inputmode="decimal"', $html);
                self::assertSame(1, preg_match('~<input\b[^>]*\bid="aw-amount"[^>]*>~i', $html, $editor));
                self::assertStringContainsString("x-bind:inputmode=\"edit.field === 'correction' ? 'text' : 'decimal'\"", html_entity_decode($editor[0], ENT_QUOTES));
                self::assertStringNotContainsString('maxlength=', $editor[0]);

                $workspace['workflows'] = false;
                foreach (['records', 'returns', 'openings', 'inventory', 'catalog', 'payroll'] as $profile) {
                    $workspace[$profile] = true;
                }
                $records = view('assistant.entry', compact('workspace'))->render();
                self::assertStringNotContainsString('id="aw-cash-amount"', $records);
                self::assertStringContainsString('review in (phase', $records);
                self::assertStringContainsString('x-if="review.return_version"', $records);
                self::assertStringNotContainsString('x-if="review.receiving_version"', $records);
                $workspace['receiving'] = true;
                self::assertStringContainsString('x-if="review.receiving_version"', view('assistant.entry', compact('workspace'))->render());
                $decimal = '~<input\b(?=[^>]*\binputmode="decimal")[^>]*>~i';
                preg_match_all($decimal, $cash, $cashInputs);
                preg_match_all($decimal, $records, $recordInputs);
                self::assertCount(1, $cashInputs[0]);
                self::assertStringContainsString('id="aw-cash-amount"', $cashInputs[0][0]);
                self::assertGreaterThanOrEqual(6, count($recordInputs[0]));
                foreach (array_merge($cashInputs[0], $recordInputs[0]) as $input) {
                    self::assertStringNotContainsString('maxlength=', $input);
                }
                self::assertSame(1, substr_count($html, 'id="aw-message"'));
                self::assertSame(1, substr_count($html, 'approve(reviewRef)'));
                self::assertStringContainsString('@keydown.enter.prevent="void 0"', $html);
                self::assertSame(! $full, str_contains($html, 'role="dialog"'));
                self::assertSame($full, str_contains($html, '/invoices/__document__'));
                self::assertSame($full, str_contains($html, '/payments/__document__'));
                self::assertSame($full, str_contains($html, 'line.offer.choice_ref'));
            }
        }
    }
}
