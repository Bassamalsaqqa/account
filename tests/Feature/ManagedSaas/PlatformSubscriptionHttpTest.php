<?php

declare(strict_types=1);

namespace Tests\Feature\ManagedSaas;

use App\Application\Platform\PlatformAccess;
use App\Http\Middleware\RequirePlatformBillingPassword;
use App\Models\Company;
use App\Models\PlatformAuditEvent;
use App\Models\PlatformOperatorGrant;
use App\Models\User;
use Dom\HTMLDocument;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Volt\Volt;
use RuntimeException;
use Tests\TestCase;

final class PlatformSubscriptionHttpTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $operatorUser;

    private PlatformOperatorGrant $operatorGrant;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        $this->company = Company::factory()->create([
            'base_currency_code' => 'ILS',
            'timezone' => 'Asia/Hebron',
        ]);

        $this->operatorUser = User::factory()->create();
        $this->operatorGrant = new PlatformOperatorGrant;
        $this->operatorGrant->forceFill([
            'user_id' => $this->operatorUser->id,
            'active' => true,
            'permissions' => PlatformAccess::PERMISSIONS,
            'revision' => 1,
        ])->save();

        $this->post('/login', ['email' => $this->operatorUser->email, 'password' => 'password'])->assertRedirect();
        $this->postJson('/confirm-password', ['password' => 'password'])->assertStatus(201);
    }

    private function showEndpoint(): string
    {
        return '/platform/companies/'.$this->company->public_id.'/subscription';
    }

    private function actionEndpoint(string $operation): string
    {
        return '/platform/companies/'.$this->company->public_id.'/subscription/'.$operation;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function configPayload(array $overrides = []): array
    {
        return array_merge([
            'request_key' => (string) Str::uuid(),
            'expected_revision' => 0,
            'plan' => 'Managed business',
            'fee' => '150.000000',
            'currency' => 'ILS',
            'starts_on' => '2026-01-01',
            'renews_on' => '2026-02-01',
            'grace_days' => 7,
            'reminder_days' => '14, 7, 1',
            'enforcement_enabled' => 0,
            'notes' => 'Synthetic commercial terms for testing',
        ], $overrides);
    }

    public function test_authorized_operator_can_view_subscription_page_in_both_locales(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $response = $this->withSession(['locale' => $locale])->get($this->showEndpoint());
            $response->assertOk();
            $response->assertSee($this->company->public_id);
            $response->assertSee(__('subscriptions.title', [], $locale));
        }
    }

    public function test_setup_then_past_grace_preview_distinguishes_plan_changes_from_access_in_both_locales(): void
    {
        config(['subscriptions.enforcement_enabled' => false]);
        $initial = $this->get($this->showEndpoint())->assertOk()
            ->assertSeeText(__('subscriptions.first_charge'))
            ->assertDontSee($this->actionEndpoint('renew'))
            ->assertDontSee($this->actionEndpoint('payment'));
        $page = HTMLDocument::createFromString($initial->getContent(), LIBXML_NOERROR, 'UTF-8');
        $this->assertNotNull($page->querySelector('main details[open] form[action$="/configure"] option[value="0"][selected]'));
        $this->post($this->actionEndpoint('configure'), $this->configPayload([
            'starts_on' => '2020-01-01', 'renews_on' => '2020-02-01', 'fee' => '125.210001',
        ]))->assertRedirect($this->showEndpoint());

        foreach (['ar', 'en'] as $locale) {
            $response = $this->withSession(['locale' => $locale])->get($this->showEndpoint())->assertOk()
                ->assertSeeTextInOrder([__('subscriptions.status_read_only'), __('subscriptions.enforcement_preview'), '125.210001', '2020-02-01'])
                ->assertSeeText(__('subscriptions.payment_desc'))
                ->assertSeeText(__('subscriptions.renew_desc'))
                ->assertDontSeeText(__('subscriptions.restricted_now'));
            $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR, 'UTF-8');
            $this->assertCount(3, $page->querySelectorAll('main details[name="subscription-task"]:not([open]) > summary'));
            $amounts = $page->querySelectorAll('#charges li dd bdi[dir="ltr"]');
            $this->assertCount(3, $amounts);
            $this->assertSame('125.210001 ILS', $amounts->item(0)->textContent);
            $this->assertSame('0.00 ILS', $amounts->item(1)->textContent);
            $this->assertSame('125.210001 ILS', $amounts->item(2)->textContent);
            foreach (['configure', 'renew', 'payment'] as $operation) {
                $form = $page->querySelector('main details form[method="POST"][action$="/'.$operation.'"]');
                $this->assertNotNull($form);
                $this->assertNotNull($form->querySelector('input[name="_token"]'));
                $this->assertNotNull($form->querySelector('input[name="request_key"]'));
                $this->assertNotNull($form->querySelector('input[name="expected_revision"][value="1"]'));
                $this->assertCount(1, $form->querySelectorAll('button[type="submit"]'));
                $this->assertNotNull($form->querySelector('[hidden][x-ref="reviewPanel"] button[type="submit"]'));
                $this->assertStringContainsString($this->company->public_id, $form->textContent);
            }
        }
        $this->assertDatabaseCount('platform_subscription_charges', 1);
        $this->assertDatabaseCount('platform_subscription_payments', 0);
    }

    public function test_grace_deadline_uses_the_company_calendar_without_claiming_a_restriction(): void
    {
        $renewal = now($this->company->timezone)->startOfDay();
        $this->post($this->actionEndpoint('configure'), $this->configPayload([
            'starts_on' => $renewal->copy()->subMonthNoOverflow()->toDateString(),
            'renews_on' => $renewal->toDateString(),
        ]))->assertRedirect();
        $deadline = $renewal->copy()->addDays(7)->toDateString();
        foreach (['ar', 'en'] as $locale) {
            $this->withSession(['locale' => $locale])->get($this->showEndpoint())->assertOk()
                ->assertSeeTextInOrder([$deadline, __('subscriptions.enforcement_preview')])
                ->assertDontSeeText(__('subscriptions.restricted_now'));
        }
    }

    public function test_only_the_failed_renewal_reopens_with_its_original_request_and_error(): void
    {
        $this->post($this->actionEndpoint('configure'), $this->configPayload())->assertRedirect();
        $key = (string) Str::uuid();
        $this->from($this->showEndpoint())->post($this->actionEndpoint('renew'), [
            'request_key' => $key, 'expected_revision' => 1, 'renews_on' => '2026-01-25',
            'notes' => 'Synthetic renewal draft',
        ])->assertSessionHasErrors('renews_on');

        $response = $this->get($this->showEndpoint())->assertOk();
        $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR, 'UTF-8');
        $this->assertCount(1, $page->querySelectorAll('main details[open]'));
        $form = $page->querySelector('main details[open] form[action$="/renew"]');
        $this->assertNotNull($form);
        $this->assertSame($key, $form->querySelector('input[name="request_key"]')?->getAttribute('value'));
        $this->assertNotNull($form->querySelector('input[aria-invalid="true"][aria-describedby="renew_new_date-error"]'));
        $this->assertSame('Synthetic renewal draft', $form->querySelector('textarea[name="notes"]')?->textContent);
        $this->assertDatabaseCount('platform_subscription_charges', 1);
    }

    public function test_billing_only_operator_sees_company_context_without_directory_or_support_links(): void
    {
        $this->operatorGrant->forceFill(['permissions' => ['subscription.manage']])->save();
        $response = $this->get($this->showEndpoint())->assertOk()->assertSeeText($this->company->public_id);
        $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR, 'UTF-8');
        $this->assertNull($page->querySelector('a[href="'.route('platform.index').'"]'));
        $this->assertNull($page->querySelector('a[href="'.route('platform.companies.show', $this->company->public_id).'"]'));
        $this->assertNull($page->querySelector('form[action$="/support"]'));
    }

    public function test_operator_without_subscription_manage_permission_is_forbidden(): void
    {
        $this->operatorGrant->forceFill(['permissions' => ['company.read']])->save();

        $this->get($this->showEndpoint())->assertForbidden();
        $this->post($this->actionEndpoint('configure'), $this->configPayload())->assertForbidden();
    }

    public function test_tenant_owner_cannot_access_platform_subscription(): void
    {
        $tenantOwner = User::factory()->create();
        DB::table('company_user')->insert([
            'company_id' => $this->company->id,
            'user_id' => $tenantOwner->id,
            'status' => 'active',
            'is_owner' => true,
        ]);

        $this->actingAs($tenantOwner);
        $this->get($this->showEndpoint())->assertForbidden();
    }

    public function test_expired_sensitive_proof_allows_browsing_but_requires_password_for_billing(): void
    {
        $this->travel(61)->minutes();

        $this->get($this->showEndpoint())->assertOk();
        $this->postJson($this->actionEndpoint('configure'), $this->configPayload())->assertStatus(423);
        $this->assertDatabaseCount('platform_subscriptions', 0);

        $this->travelBack();
    }

    public function test_no_hidden_fee_serialization_for_unauthorized_grants(): void
    {
        // First configure subscription with a distinct unique fee.
        $this->post($this->actionEndpoint('configure'), $this->configPayload(['fee' => '987.654321']))->assertRedirect();

        // Grant only company.read to an operator, confirming password for the new grant revision.
        $this->operatorGrant->forceFill(['permissions' => ['company.read']])->save();
        $this->postJson('/confirm-password', ['password' => 'password'])->assertStatus(201);

        // Check directory index: fee must never be serialized.
        $indexResponse = $this->get('/platform');
        $indexResponse->assertOk();
        $indexResponse->assertDontSee('987.654321');

        // Check company show: fee and manage link must never appear.
        $showResponse = $this->get('/platform/companies/'.$this->company->public_id);
        $showResponse->assertOk();
        $showResponse->assertDontSee('987.654321');
        $showResponse->assertDontSee($this->showEndpoint());
    }

    public function test_configure_saves_terms_creates_first_charge_and_redirects(): void
    {
        $input = $this->configPayload();
        $response = $this->post($this->actionEndpoint('configure'), $input);

        $response->assertRedirect($this->showEndpoint());
        $response->assertSessionHas('platform_success');

        $this->assertDatabaseHas('platform_subscriptions', [
            'company_id' => $this->company->id,
            'plan' => 'Managed business',
            'fee' => '150.000000',
            'currency' => 'ILS',
            'revision' => 1,
            'enforcement_enabled' => false,
        ]);

        $this->assertDatabaseHas('platform_subscription_charges', [
            'company_id' => $this->company->id,
            'subscription_revision' => 1,
            'amount' => '150.000000',
            'currency' => 'ILS',
            'starts_on' => '2026-01-01',
            'ends_before' => '2026-02-01',
        ]);

        $this->assertDatabaseCount('platform_billing_requests', 1);
        $this->assertDatabaseHas('platform_audit_events', [
            'event_key' => 'subscription.configured',
            'company_id' => $this->company->id,
            'actor_user_id' => $this->operatorUser->id,
        ]);
    }

    public function test_configure_retry_with_same_request_key_is_idempotent(): void
    {
        $input = $this->configPayload();
        $first = $this->post($this->actionEndpoint('configure'), $input);
        $first->assertRedirect($this->showEndpoint());

        $second = $this->post($this->actionEndpoint('configure'), $input);
        $second->assertRedirect($this->showEndpoint());

        $this->assertDatabaseCount('platform_subscriptions', 1);
        $this->assertDatabaseCount('platform_subscription_charges', 1);
        $this->assertDatabaseCount('platform_billing_requests', 1);
    }

    public function test_configure_with_changed_payload_under_same_key_returns_validation_error(): void
    {
        $input = $this->configPayload();
        $this->post($this->actionEndpoint('configure'), $input)->assertRedirect($this->showEndpoint());

        $changed = array_merge($input, ['fee' => '200.000000']);
        $response = $this->post($this->actionEndpoint('configure'), $changed);

        $response->assertSessionHasErrors('request_key');
        $this->assertDatabaseHas('platform_subscriptions', ['fee' => '150.000000']);
    }

    public function test_configure_with_stale_expected_revision_fails(): void
    {
        $input = $this->configPayload(['expected_revision' => 5]);
        $response = $this->post($this->actionEndpoint('configure'), $input);

        $response->assertSessionHasErrors('expected_revision');
        $this->assertDatabaseCount('platform_subscriptions', 0);
    }

    public function test_configure_validation_rejects_malformed_inputs(): void
    {
        // Blank plan
        $this->post($this->actionEndpoint('configure'), $this->configPayload(['plan' => '']))
            ->assertSessionHasErrors('plan');

        // Malformed fee
        foreach (['abc', '-10', '10.1234567', ''] as $badFee) {
            $this->post($this->actionEndpoint('configure'), $this->configPayload(['fee' => $badFee]))
                ->assertSessionHasErrors('fee');
        }

        // Unsupported currency
        $this->post($this->actionEndpoint('configure'), $this->configPayload(['currency' => 'EUR']))
            ->assertSessionHasErrors('currency');

        // Renews on before starts on
        $this->post($this->actionEndpoint('configure'), $this->configPayload(['starts_on' => '2026-05-01', 'renews_on' => '2026-04-01']))
            ->assertSessionHasErrors('renews_on');

        // Grace days out of bounds
        $this->post($this->actionEndpoint('configure'), $this->configPayload(['grace_days' => 500]))
            ->assertSessionHasErrors('grace_days');

        $this->assertDatabaseCount('platform_subscriptions', 0);
    }

    public function test_malformed_reminder_tokens_are_rejected_instead_of_coerced(): void
    {
        foreach (['14oops,7,1', '14,0,1', '14,-7,1', '14,7.5,1', '14,,1'] as $days) {
            $this->post($this->actionEndpoint('configure'), $this->configPayload(['reminder_days' => $days]))
                ->assertSessionHasErrors();
        }
        $this->assertDatabaseCount('platform_subscriptions', 0);
    }

    public function test_validation_recovers_only_the_submitted_form_with_accessible_errors(): void
    {
        $this->post($this->actionEndpoint('configure'), $this->configPayload(['fee' => 'not-an-amount']))->assertSessionHasErrors('fee');
        $this->get($this->showEndpoint())->assertOk()->assertSee('value="not-an-amount"', false)
            ->assertSee('aria-invalid="true" aria-describedby="term_fee-error"', false)
            ->assertSee('id="term_fee-error"', false);
    }

    public function test_expired_password_confirmation_preserves_a_bound_draft_without_replaying_a_write(): void
    {
        $input = $this->configPayload(['plan' => 'Unsaved synthetic plan', 'password' => 'must-never-be-retained']);
        $this->travel(16)->minutes();
        $this->post($this->actionEndpoint('configure'), $input)->assertRedirect(route('password.confirm'));
        $pending = session(RequirePlatformBillingPassword::PENDING);
        $this->assertSame($this->company->public_id, $pending['company']);
        $this->assertSame($input['request_key'], $pending['input']['request_key']);
        $this->assertArrayNotHasKey('password', $pending['input']);
        $this->assertDatabaseCount('platform_subscriptions', 0);
        $this->postJson('/confirm-password', ['password' => 'password'])->assertStatus(201);
        $this->get($this->showEndpoint())->assertOk()->assertSee('Unsaved synthetic plan')->assertSee($input['request_key']);
        $this->assertFalse(session()->has(RequirePlatformBillingPassword::PENDING));
        $this->assertDatabaseCount('platform_subscriptions', 0);
        // A separate, explicit reviewed submission is still required.
        $this->post($this->actionEndpoint('configure'), $input)->assertRedirect($this->showEndpoint());
        $this->assertDatabaseCount('platform_subscriptions', 1);
    }

    public function test_expired_platform_proof_and_json_require_reconfirmation_without_authority_or_writes(): void
    {
        $this->travel(61)->minutes();
        $this->postJson($this->actionEndpoint('configure'), $this->configPayload())->assertStatus(423);
        $this->assertFalse(session()->has(RequirePlatformBillingPassword::PENDING));
        $this->post($this->actionEndpoint('configure'), $this->configPayload())->assertRedirect(route('password.confirm'));
        $this->assertSame($this->showEndpoint(), parse_url(session('url.intended'), PHP_URL_PATH));
        $this->assertDatabaseCount('platform_subscriptions', 0);
    }

    public function test_validation_values_from_one_company_are_not_restored_into_another_company(): void
    {
        $this->post($this->actionEndpoint('configure'), $this->configPayload(['plan' => 'COMPANY-A-ONLY', 'fee' => 'invalid']))->assertSessionHasErrors('fee');
        $other = Company::factory()->create();
        $this->get('/platform/companies/'.$other->public_id.'/subscription')->assertOk()->assertDontSee('COMPANY-A-ONLY');
    }

    public function test_renewal_creates_new_period_charge_without_mutating_prior_charge(): void
    {
        $this->post($this->actionEndpoint('configure'), $this->configPayload())->assertRedirect();
        $priorCharge = (array) DB::table('platform_subscription_charges')->first();

        $renewPayload = [
            'request_key' => (string) Str::uuid(),
            'expected_revision' => 1,
            'renews_on' => '2026-03-01',
            'notes' => 'Renewed for March',
        ];

        $response = $this->post($this->actionEndpoint('renew'), $renewPayload);
        $response->assertRedirect($this->showEndpoint());
        $response->assertSessionHas('platform_success');

        $this->assertDatabaseCount('platform_subscription_charges', 2);
        $currentPrior = (array) DB::table('platform_subscription_charges')->where('id', $priorCharge['id'])->first();
        $this->assertSame($priorCharge, $currentPrior);

        $this->assertDatabaseHas('platform_subscriptions', [
            'company_id' => $this->company->id,
            'renews_on' => '2026-03-01',
            'revision' => 2,
        ]);
        $this->assertDatabaseHas('platform_audit_events', [
            'event_key' => 'subscription.renewed',
            'company_id' => $this->company->id,
        ]);
    }

    public function test_renewal_rejects_earlier_or_equal_renewal_date(): void
    {
        $this->post($this->actionEndpoint('configure'), $this->configPayload())->assertRedirect();

        foreach (['2026-02-01', '2026-01-15'] as $badDate) {
            $this->post($this->actionEndpoint('renew'), [
                'request_key' => (string) Str::uuid(),
                'expected_revision' => 1,
                'renews_on' => $badDate,
            ])->assertSessionHasErrors('renews_on');
        }

        $this->assertDatabaseCount('platform_subscription_charges', 1);
    }

    public function test_payment_partial_and_full_settlement_without_period_mutation(): void
    {
        $this->post($this->actionEndpoint('configure'), $this->configPayload())->assertRedirect();
        $charge = DB::table('platform_subscription_charges')->first();
        $this->assertNotNull($charge);

        // 1. Partial payment of 50 ILS
        $pay1 = [
            'request_key' => (string) Str::uuid(),
            'expected_revision' => 1,
            'charge_id' => $charge->id,
            'amount' => '50.000000',
            'currency' => 'ILS',
            'received_on' => '2026-01-10',
            'reference' => 'Partial receipt #1',
        ];
        $this->post($this->actionEndpoint('payment'), $pay1)->assertRedirect($this->showEndpoint());

        $this->assertDatabaseCount('platform_subscription_payments', 1);
        $this->assertDatabaseHas('platform_subscriptions', [
            'company_id' => $this->company->id,
            'renews_on' => '2026-02-01', // Renewal date MUST NOT be mutated!
            'revision' => 2,
        ]);

        // 2. Second payment of 100 ILS settles charge
        $pay2 = [
            'request_key' => (string) Str::uuid(),
            'expected_revision' => 2,
            'charge_id' => $charge->id,
            'amount' => '100.000000',
            'currency' => 'ILS',
            'received_on' => '2026-01-15',
            'reference' => 'Final receipt #2',
        ];
        $this->post($this->actionEndpoint('payment'), $pay2)->assertRedirect($this->showEndpoint());

        $this->assertDatabaseCount('platform_subscription_payments', 2);
        $this->assertSame('150.000000', DB::table('platform_subscription_payments')->sum('amount'));
        $this->assertDatabaseHas('platform_subscriptions', [
            'company_id' => $this->company->id,
            'renews_on' => '2026-02-01', // Still original renewal date
            'revision' => 3,
        ]);
    }

    public function test_payment_rejects_overpayment_zero_future_and_mismatched_currency(): void
    {
        $this->post($this->actionEndpoint('configure'), $this->configPayload())->assertRedirect();
        $charge = DB::table('platform_subscription_charges')->first();
        $this->assertNotNull($charge);

        $base = [
            'request_key' => (string) Str::uuid(),
            'expected_revision' => 1,
            'charge_id' => $charge->id,
            'amount' => '150.000000',
            'currency' => 'ILS',
            'received_on' => '2026-01-10',
        ];

        // Overpayment (150.000001 exceeds 150)
        $this->post($this->actionEndpoint('payment'), array_merge($base, ['amount' => '150.000001']))
            ->assertSessionHasErrors('amount');

        // Zero amount
        $this->post($this->actionEndpoint('payment'), array_merge($base, ['amount' => '0']))
            ->assertSessionHasErrors('amount');

        // Future received_on date relative to company timezone
        $futureDate = now()->setTimezone($this->company->timezone)->addDays(5)->toDateString();
        $this->post($this->actionEndpoint('payment'), array_merge($base, ['received_on' => $futureDate]))
            ->assertSessionHasErrors('received_on');

        // Currency mismatch (USD for ILS charge)
        $this->post($this->actionEndpoint('payment'), array_merge($base, ['currency' => 'USD']))
            ->assertSessionHasErrors('charge_id');

        // Foreign charge
        $foreignCompany = Company::factory()->create();
        $foreignChargeId = DB::table('platform_subscription_charges')->insertGetId([
            'company_id' => $foreignCompany->id,
            'subscription_revision' => 1,
            'plan' => 'Foreign plan',
            'amount' => '100.000000',
            'currency' => 'ILS',
            'starts_on' => '2026-01-01',
            'ends_before' => '2026-02-01',
            'created_at' => now(),
        ]);
        $this->post($this->actionEndpoint('payment'), array_merge($base, ['charge_id' => $foreignChargeId]))
            ->assertSessionHasErrors('charge_id');

        $retry = $this->get($this->showEndpoint())->assertOk()->assertDontSee('Foreign plan');
        $page = HTMLDocument::createFromString($retry->getContent(), LIBXML_NOERROR, 'UTF-8');
        $this->assertNotNull($page->querySelector('details[open] #pay_charge_id[required] option[value=""][disabled][selected]'));
        $this->assertNull($page->querySelector('#pay_charge_id option[value="'.$foreignChargeId.'"]'));
        $this->assertDatabaseCount('platform_subscription_payments', 0);
    }

    public function test_audit_write_failure_rolls_back_all_billing_rows(): void
    {
        PlatformAuditEvent::saving(function () {
            throw new RuntimeException('Synthetic audit failure.');
        });

        try {
            $this->post($this->actionEndpoint('configure'), $this->configPayload());
        } catch (Exception $e) {
            // Unhandled exception causes 500 or rollback
        } finally {
            PlatformAuditEvent::flushEventListeners();
        }

        // Entire transaction must roll back
        $this->assertDatabaseCount('platform_subscriptions', 0);
        $this->assertDatabaseCount('platform_subscription_charges', 0);
        $this->assertDatabaseCount('platform_subscription_payments', 0);
        $this->assertDatabaseCount('platform_billing_requests', 0);
    }

    public function test_exact_subscription_defaults_and_failed_input_in_both_locales(): void
    {
        $this->post($this->actionEndpoint('configure'), $this->configPayload(['fee' => '100.25']))->assertRedirect();
        $charge = DB::table('platform_subscription_charges')->first();
        $payment = [
            'request_key' => (string) Str::uuid(), 'expected_revision' => 1, 'charge_id' => $charge->id,
            'amount' => '40.10', 'currency' => 'ILS', 'received_on' => '2026-01-10',
        ];
        $this->post($this->actionEndpoint('payment'), $payment)->assertRedirect();
        foreach (['en', 'ar'] as $locale) {
            $this->withSession(['locale' => $locale])->get($this->showEndpoint())->assertOk()
                ->assertSee('value="100.25"', false)
                ->assertSee("amount: '60.15'", false)
                ->assertSee("outstanding: '60.15'", false);
        }
        DB::table('platform_subscription_charges')->insert([
            'company_id' => $this->company->id, 'subscription_revision' => 3, 'plan' => 'Later period',
            'amount' => '20.000001', 'currency' => 'ILS', 'starts_on' => '2026-02-01', 'ends_before' => '2026-03-01', 'created_at' => now(),
        ]);
        $this->get($this->showEndpoint())->assertOk()
            ->assertSee("amount: '20.000001'", false)
            ->assertSee("outstanding: '60.15'", false)
            ->assertSee('updateCharge($event.target.value)', false);

        $payment['amount'] = '060.160000';
        $payment['expected_revision'] = 2;
        $payment['request_key'] = (string) Str::uuid();
        $this->post($this->actionEndpoint('payment'), $payment)->assertSessionHasErrors('amount');
        $this->get($this->showEndpoint())->assertSee("amount: '060.160000'", false);
    }

    public function test_sub_cent_defaults_remain_exact(): void
    {
        $this->post($this->actionEndpoint('configure'), $this->configPayload(['fee' => '100.250001']))->assertRedirect();
        $this->get($this->showEndpoint())->assertOk()
            ->assertSee('value="100.250001"', false)
            ->assertSee("amount: '100.250001'", false)
            ->assertSee("outstanding: '100.250001'", false)
            ->assertSee('100.250001 ILS');
    }

    public function test_receipts_and_charges_have_independent_links_and_one_size_selector(): void
    {
        $this->post($this->actionEndpoint('configure'), $this->configPayload())->assertRedirect();
        $oldest = DB::table('platform_subscription_charges')->first();
        for ($i = 1; $i <= 51; $i++) {
            DB::table('platform_subscription_payments')->insert([
                'company_id' => $this->company->id, 'charge_id' => $oldest->id,
                'amount' => '1', 'currency' => 'ILS', 'received_on' => '2026-01-10',
                'reference' => "receipt-[$i]", 'operator_user_id' => $this->operatorUser->id, 'created_at' => now(),
            ]);
            if ($i > 1) {
                DB::table('platform_subscription_charges')->insert([
                    'company_id' => $this->company->id, 'subscription_revision' => $i, 'plan' => 'Later period',
                    'amount' => '10', 'currency' => 'ILS', 'starts_on' => '2026-01-01', 'ends_before' => '2026-02-01', 'created_at' => now(),
                ]);
            }
        }
        foreach (['en', 'ar'] as $locale) {
            $response = $this->withSession(['locale' => $locale])->get($this->showEndpoint())->assertOk();
            $this->assertSame(1, substr_count($response->getContent(), 'name="per_page"'));
            $response->assertSee('receipt-[51]')->assertDontSee('receipt-[1]')
                ->assertSee(__('subscriptions.payments_heading', [], $locale))
                ->assertViewHas('payments', fn ($rows) => $rows->count() === 50 && $rows->total() === 51);
            $this->get($this->showEndpoint().'?page=2&receipts_page=2')->assertOk()
                ->assertSee('receipt-[1]')->assertDontSee('receipt-[51]')
                ->assertSee("amount: '99.00'", false)
                ->assertSee('receipts_page=2&page=1')->assertSee('page=2&receipts_page=1');
            foreach (['page=3&receipts_page=3', 'page=2&receipts_page=3', 'page=3&receipts_page=2'] as $query) {
                $recovered = $this->get($this->showEndpoint().'?'.$query)->assertOk()
                    ->assertViewHas('charges', fn ($rows) => $rows->currentPage() === 2 && $rows->count() === 1)
                    ->assertViewHas('payments', fn ($rows) => $rows->currentPage() === 2 && $rows->count() === 1)
                    ->assertSee('receipt-[1]')->assertSee('receipts_page=2&page=1')->assertSee('page=2&receipts_page=1');
                $this->assertSame(1, substr_count($recovered->getContent(), 'name="per_page"'));
            }
            foreach (['0', '999999999999999999999999999'] as $invalid) {
                $this->get($this->showEndpoint()."?page=$invalid&receipts_page=$invalid")->assertOk()
                    ->assertSee('receipts_page=1&page=2')->assertSee('page=1&receipts_page=2');
            }
            $this->get($this->showEndpoint().'?per_page=100&receipts_page=2')->assertOk()
                ->assertViewHas('payments', fn ($rows) => $rows->currentPage() === 1 && $rows->count() === 51)
                ->assertSee('receipt-[1]')->assertSee('receipt-[51]');
        }
    }

    public function test_unpopulated_commercial_schema_rollback_succeeds(): void
    {
        $migration = require database_path('migrations/2026_10_29_100000_create_platform_subscription_records.php');

        // When unpopulated, down() succeeds
        $migration->down();

        $tables = ['platform_billing_requests', 'platform_subscription_payments', 'platform_subscription_charges', 'platform_subscriptions'];
        foreach ($tables as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }

        // Restore schema for subsequent test cycles
        $migration->up();
        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
    }

    private function createHistoryWithOnlyOldestChargeUnpaid(int $periods = 51): int
    {
        $this->post($this->actionEndpoint('configure'), $this->configPayload())->assertRedirect();
        $oldest = DB::table('platform_subscription_charges')->first();
        for ($period = 2; $period <= $periods; $period++) {
            // Later zero-fee periods are settled; the oldest period still has a balance.
            DB::table('platform_subscription_charges')->insert([
                'company_id' => $this->company->id, 'subscription_revision' => $period, 'plan' => 'Synthetic later period',
                'amount' => '0', 'currency' => 'ILS', 'starts_on' => '2026-01-01', 'ends_before' => '2026-02-01', 'created_at' => now(),
            ]);
        }

        return (int) $oldest->id;
    }

    public function test_payment_selection_and_empty_state_are_explicitly_scoped_to_the_history_page(): void
    {
        $oldestId = $this->createHistoryWithOnlyOldestChargeUnpaid();
        foreach (['en', 'ar'] as $locale) {
            $response = $this->withSession(['locale' => $locale])->get($this->showEndpoint())->assertOk()
                ->assertViewHas('charges', fn ($charges) => $charges->perPage() === 50 && $charges->count() === 50 && $charges->total() === 51)
                ->assertSee(__('subscriptions.no_outstanding_charges', [], $locale))
                ->assertSee(__('subscriptions.charges_page_help', [], $locale));
            $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR, 'UTF-8');
            $link = $page->querySelector('details p a[href="#charges"].inline-flex.min-h-11');
            $this->assertSame(__('subscriptions.charges_heading', [], $locale), $link?->textContent);
            $this->assertNotNull($page->getElementById('charges'));
            $this->get($this->showEndpoint().'?page=2')->assertOk()
                ->assertSee('value="'.$oldestId.'"', false)
                ->assertDontSee(__('subscriptions.no_outstanding_charges', [], $locale));
            $this->get($this->showEndpoint().'?per_page=100')->assertOk()
                ->assertViewHas('charges', fn ($charges) => $charges->perPage() === 100 && $charges->count() === 51)
                ->assertSee('value="'.$oldestId.'"', false)
                ->assertDontSee(__('subscriptions.no_outstanding_charges', [], $locale));
        }
    }

    public function test_payment_review_distinguishes_equal_fees_and_shows_receipt_details_in_both_locales(): void
    {
        $this->post($this->actionEndpoint('configure'), $this->configPayload())->assertRedirect();
        $this->post($this->actionEndpoint('renew'), [
            'request_key' => (string) Str::uuid(), 'expected_revision' => 1, 'renews_on' => '2026-03-01',
        ])->assertRedirect();

        foreach (['ar', 'en'] as $locale) {
            $response = $this->withSession(['locale' => $locale])->get($this->showEndpoint())->assertOk();
            $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR, 'UTF-8');
            $form = $page->querySelector('main form[action$="/payment"]');
            $options = $form->querySelectorAll('select[name="charge_id"] option');
            $this->assertCount(2, $options);
            foreach (['2026-02-01 → 2026-03-01', '2026-01-01 → 2026-02-01'] as $i => $period) {
                $this->assertStringContainsString($period, $options->item($i)->textContent);
                $this->assertStringContainsString('150.00 ILS', $options->item($i)->textContent);
            }
            $review = $form->querySelector('[hidden][x-ref="reviewPanel"]');
            $this->assertNotNull($review);
            foreach (['payment_amount', 'charge_id', 'period', 'received_on', 'reference'] as $label) {
                $this->assertStringContainsString(__('subscriptions.'.$label, [], $locale), $review->textContent);
            }
            $this->assertCount(4, $review->querySelectorAll('bdi[dir="ltr"].tabular-nums'));
            $this->assertNotNull($review->querySelector('bdi[dir="auto"][x-text]'));
            $this->assertNull($review->querySelector('[x-html]'));
        }
        $this->assertDatabaseCount('platform_subscription_payments', 0);
    }

    public function test_changed_charge_during_confirmation_requires_review_of_the_new_balance(): void
    {
        $charge = $this->createHistoryWithOnlyOldestChargeUnpaid(101);
        $destination = url($this->showEndpoint()).'?page=2&per_page=100';
        $payment = [
            'charge_id' => (string) $charge, 'amount' => '30.00', 'currency' => 'ILS',
            'received_on' => '2026-01-12', 'expected_revision' => '1', 'request_key' => (string) Str::uuid(),
        ];
        $this->post($this->actionEndpoint('payment'), $payment)->assertRedirect();
        $this->assertDatabaseCount('platform_subscription_payments', 1);

        foreach (['ar', 'en'] as $locale) {
            // This draft was awaiting password confirmation while another receipt was recorded.
            $draft = array_replace($payment, [
                'amount' => '100.00', 'reference' => 'superseded-reference', 'request_key' => (string) Str::uuid(),
                'form_company_public_id' => $this->company->public_id, 'form_operation' => 'payment',
            ]);
            $restored = $this->withSession([
                'locale' => $locale,
                RequirePlatformBillingPassword::PENDING => [
                    'actor' => $this->operatorUser->id, 'company' => $this->company->public_id, 'at' => now()->timestamp, 'input' => $draft,
                ],
            ])->get($destination)->assertOk()->assertSessionMissing(RequirePlatformBillingPassword::PENDING);
            $restored->assertSee(__('subscriptions.stale_revision'))->assertDontSee('superseded-reference')
                ->assertDontSee($draft['request_key'])->assertDontSee('id="pay_charge_id"', false);
            $page = HTMLDocument::createFromString($restored->getContent(), LIBXML_NOERROR, 'UTF-8');
            $review = $page->querySelector('[data-review-charges]')?->getAttribute('href');
            // With an identical query a fragment-only change just scrolls the stale page.
            $this->assertSame($destination, $review);
            $this->assertNull(parse_url($review, PHP_URL_FRAGMENT));
            $this->get($review)->assertOk()->assertSee("amount: '120.00'", false)->assertDontSee('superseded-reference')
                ->assertSee('id="pay_charge_id"', false)->assertSee('name="expected_revision" value="2"', false);
            $this->assertDatabaseCount('platform_subscription_payments', 1);
        }
    }

    public function test_payment_confirmation_restores_the_charge_page_and_unsaved_selection_without_writing(): void
    {
        $oldestId = $this->createHistoryWithOnlyOldestChargeUnpaid();
        foreach (['en' => 'page=2', 'ar' => 'per_page=100'] as $locale => $query) {
            $destination = url($this->showEndpoint()).'?'.$query;
            $response = $this->withSession(['locale' => $locale])->get($destination.'&receipts_page=2&unrelated=discard')->assertOk();
            $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR, 'UTF-8');
            $form = $page->querySelector('form[action$="/payment"]');
            $this->assertNotNull($form);
            $payment = [
                'charge_id' => (string) $oldestId, 'amount' => '12.34', 'currency' => 'ILS',
                'received_on' => '2026-01-10', 'reference' => 'Unsaved payment <A> & إيصال 42',
                'current_password' => 'must-never-be-retained', 'unrelated' => 'discard',
            ];
            foreach (['request_key', 'expected_revision', 'charge_page', 'charge_page_size'] as $field) {
                $payment[$field] = $form->querySelector('input[type="hidden"][name="'.$field.'"]')?->getAttribute('value');
                $this->assertNotEmpty($payment[$field]);
            }
            $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->timestamp])
                ->post($form->getAttribute('action'), $payment)->assertRedirect(route('password.confirm'))
                ->assertSessionHas('url.intended', $destination);
            $pending = session(RequirePlatformBillingPassword::PENDING);
            $this->assertArrayNotHasKey('current_password', $pending['input']);
            $this->assertArrayNotHasKey('unrelated', $pending['input']);
            Volt::test('pages.auth.confirm-password')->set('password', 'password')
                ->call('confirmPassword')->assertHasNoErrors()->assertRedirect($destination);

            $restored = $this->get($destination)->assertOk()->assertSessionMissing(RequirePlatformBillingPassword::PENDING)
                ->assertDontSee('must-never-be-retained')->assertSee("amount: '12.34'", false);
            $page = HTMLDocument::createFromString($restored->getContent(), LIBXML_NOERROR, 'UTF-8');
            $form = $page->querySelector('details[open] form[action$="/payment"]');
            $this->assertNotNull($form);
            $this->assertNotNull($form->querySelector('select[name="charge_id"] option[value="'.$oldestId.'"][selected]'));
            $this->assertSame($payment['request_key'], $form->querySelector('input[name="request_key"]')?->getAttribute('value'));
            $this->assertSame($payment['received_on'], $form->querySelector('input[name="received_on"]')?->getAttribute('value'));
            $this->assertSame($payment['reference'], $form->querySelector('input[name="reference"]')?->getAttribute('value'));
            $this->assertNotNull($form->querySelector('[hidden][x-ref="reviewPanel"] button[type="submit"]'));
            $this->assertDatabaseCount('platform_subscription_payments', 0);
            $this->assertDatabaseCount('platform_billing_requests', 1);
        }
    }

    public function test_payment_confirmation_discards_invalid_pagination_and_unrelated_query_parameters(): void
    {
        $this->travel(16)->minutes();
        foreach (['-1', '999999999999999999999999999', ['2']] as $invalid) {
            $this->post($this->actionEndpoint('payment').'?page=2&per_page=100&receipts_page=3', [
                'charge_page' => $invalid, 'charge_page_size' => '500', 'return_to' => '/unrelated',
            ])->assertRedirect(route('password.confirm'))->assertSessionHas('url.intended', url($this->showEndpoint()));
        }
        $this->assertDatabaseCount('platform_subscription_payments', 0);
    }
}
