<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Actions\Company\CreateCompanyAction;
use App\Models\Company;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AuthPresentationTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{string}> */
    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    #[DataProvider('locales')]
    public function test_login_retry_keeps_the_email_and_explicit_device_choice_but_never_the_password(string $locale): void
    {
        $this->withSession(['locale' => $locale]);
        $user = User::factory()->create();

        foreach ([$user->email, 'unknown@example.test'] as $email) {
            $this->from(route('login'))->post(route('login.store'), [
                'email' => $email, 'password' => 'wrong-password-marker', 'remember' => '1',
            ])->assertRedirect(route('login'))->assertSessionHasErrors('email');

            $page = $this->get(route('login'))->assertOk()
                ->assertSee($locale === 'ar' ? 'تأكّد من البريد الإلكتروني وكلمة المرور' : 'Check your email and password')
                ->assertSee($locale === 'ar' ? 'English' : 'العربية')
                ->assertSee('aria-describedby="email-error"', false)
                ->assertSee('id="email-error"', false)
                ->assertSee('x-bind:aria-pressed="revealed"', false)
                ->assertSee('href="'.route('password.request').'"', false)
                ->assertDontSee('wrong-password-marker')
                ->assertDontSee('/register');

            $dom = $this->xpath($page->getContent());
            $this->assertSame($email, $dom->evaluate('string(//input[@id="email"]/@value)'));
            $this->assertSame(1, $dom->query('//input[@id="remember" and @checked]')->length);
            $this->assertSame(1, $dom->query('//button[@type="button" and @aria-controls="password" and @aria-label="'.__('app.show_password').'"]')->length);
            $this->assertSame(0, $dom->query('//input[@autofocus]')->length);
        }
        $this->assertGuest();
    }

    #[DataProvider('locales')]
    public function test_challenge_disables_the_other_code_and_reopens_recovery_after_a_failure(string $locale): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'two_factor_secret' => Crypt::encrypt('synthetic-secret'),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => Crypt::encrypt(json_encode(['unused-code'])),
        ])->save();

        $page = $this->withSession(['locale' => $locale, 'login.id' => $user->id])
            ->get(route('two-factor.login'))->assertOk()
            ->assertSee($locale === 'ar' ? 'التحقّق بخطوتين' : 'Two-step verification')
            ->assertSee('x-bind:disabled="recovery"', false)
            ->assertSee('x-bind:disabled="!recovery"', false);
        $dom = $this->xpath($page->getContent());
        $this->assertSame(1, $dom->query('//input[@name="code" and @dir="ltr" and @required and not(@disabled)]')->length);
        $this->assertSame(1, $dom->query('//input[@name="recovery_code" and @disabled]')->length);

        $this->post(route('two-factor.login.store'), ['recovery_code' => 'invalid-code-marker'])
            ->assertRedirect(route('two-factor.login'))->assertSessionHasErrors('recovery_code');

        $retry = $this->get(route('two-factor.login'))->assertOk()
            ->assertSee('id="recovery-code-error"', false)
            ->assertDontSee('invalid-code-marker')->assertDontSee('unused-code');
        $dom = $this->xpath($retry->getContent());
        $this->assertSame(1, $dom->query('//input[@name="recovery_code" and @dir="ltr" and @aria-describedby="recovery-code-error" and not(@disabled)]')->length);
        $this->assertSame(1, $dom->query('//input[@name="code" and @disabled]')->length);
        $this->assertGuest();
    }

    #[DataProvider('locales')]
    public function test_recovery_request_has_the_same_visible_response_for_unknown_known_and_throttled_addresses(string $locale): void
    {
        Notification::fake();
        $this->withSession(['locale' => $locale]);
        app()->setLocale($locale);
        $user = User::factory()->create();
        $messages = [];

        foreach (['unknown@example.test', $user->email, $user->email] as $email) {
            $form = Volt::test('pages.auth.forgot-password')
                ->set('email', $email)->call('sendPasswordResetLink')
                ->assertHasNoErrors()
                ->assertSet('email', $email)
                ->assertSeeText($locale === 'ar' ? 'إذا كان بريدك' : 'If this email is registered')
                ->assertSee('href="'.route('login').'"', false)
                ->assertDontSee('aria-invalid="true"', false)
                ->assertDontSee('role="alert"', false);
            // Parsing the intact root keeps the wire:id in its attribute.
            $dom = $this->xpath($form->html());
            $this->assertSame(1, $dom->query('//div[@role="status"]/p')->length);
            $this->assertSame(__('passwords.sent'), $dom->evaluate('normalize-space(//div[@role="status"]/p)'));
            $messages[] = $dom->evaluate('normalize-space(//body)');
        }
        $this->assertSame($messages[0], $messages[1]);
        $this->assertSame($messages[1], $messages[2]);
        Notification::assertSentToTimes($user, ResetPassword::class, 1);

        Volt::test('pages.auth.forgot-password')->set('email', 'bad-address')->call('sendPasswordResetLink')
            ->assertHasErrors(['email' => 'email'])->assertSet('email', 'bad-address')
            ->assertSee('aria-describedby="email-error"', false)->assertSee('id="email-error"', false)
            ->assertDontSee(__('passwords.sent'));
    }

    #[DataProvider('locales')]
    public function test_reset_retry_preserves_the_address_and_offers_the_same_way_forward_for_an_invalid_link_or_address(string $locale): void
    {
        $this->withSession(['locale' => $locale]);
        app()->setLocale($locale);
        $user = User::factory()->create();
        $this->assertSame(__('passwords.token'), __('passwords.user'));

        foreach ([$user->email, 'unknown@example.test'] as $email) {
            Volt::test('pages.auth.reset-password', ['token' => 'invalid-token'])
                ->set('email', $email)
                ->set('password', 'TestPassword123!')->set('password_confirmation', 'TestPassword123!')
                ->call('resetPassword')->assertHasErrors('email')->assertSet('email', $email)
                ->assertSeeText(__('passwords.token'))
                ->assertSee('aria-describedby="email-error"', false)
                ->assertSee('aria-controls="password"', false)
                ->assertSee('aria-controls="password_confirmation"', false)
                ->assertSee('href="'.route('password.request').'"', false)
                ->assertSeeText($locale === 'ar' ? 'طلب رابط جديد' : 'Request a new link');
        }
    }

    #[DataProvider('locales')]
    public function test_password_confirmation_links_the_error_to_the_revealable_current_password(string $locale): void
    {
        $this->actingAs(User::factory()->create(['locale' => $locale]))->withSession(['locale' => $locale]);
        app()->setLocale($locale);

        Volt::test('pages.auth.confirm-password')
            ->set('password', 'incorrect-password')->call('confirmPassword')
            ->assertHasErrors('password')->assertNoRedirect()
            ->assertSeeText($locale === 'ar' ? 'تأكّد من كلمة المرور' : 'Check your password')
            ->assertSee('autocomplete="current-password"', false)
            ->assertSee('aria-controls="password"', false)
            ->assertSee('aria-describedby="password-error"', false)
            ->assertSee('id="password-error"', false);
    }

    #[DataProvider('locales')]
    public function test_company_choices_keep_full_names_and_submit_the_matching_public_id(string $locale): void
    {
        $user = User::factory()->create();
        $create = app(CreateCompanyAction::class);
        $first = $create->execute($user, [
            'name_ar' => 'متجر الأدوات المنزلية فرع رام الله', 'name_en' => 'Household Supplies Ramallah', 'base_currency_code' => 'ILS',
        ]);
        $second = $create->execute($user, [
            'name_ar' => 'متجر الأدوات المنزلية فرع نابلس', 'name_en' => 'Household Supplies Nablus', 'base_currency_code' => 'USD',
        ]);
        $user->updateQuietly(['last_active_company_id' => null]);

        $page = $this->actingAs($user)->withSession(['locale' => $locale])->get(route('companies.select'))
            ->assertOk()->assertSee($locale === 'ar' ? 'اختر المنشأة' : 'Choose a company');
        $dom = $this->xpath($page->getContent());
        foreach ([$first, $second] as $company) {
            $form = '//form[@action="'.route('company.switch').'" and @method="POST" and input[@name="public_id" and @value="'.$company->public_id.'"]]';
            $this->assertSame(1, $dom->query($form.'/input[@name="_token"]')->length);
            $this->assertStringContainsString($company->displayName($locale), $dom->evaluate('string('.$form.'/button)'));
            $this->assertStringContainsString(__('auth.open_company'), $dom->evaluate('string('.$form.'/button)'));
        }
        $this->assertNull($user->fresh()->last_active_company_id);
    }

    #[DataProvider('locales')]
    public function test_only_identical_visible_company_choices_show_a_distinct_public_id(string $locale): void
    {
        $user = User::factory()->create();
        $name = $locale === 'ar' ? 'متجر الأدوات' : 'Tool Shop';
        $company = Company::factory()->state([
            'name_'.$locale => $name,
            'base_currency_code' => 'ILS',
            'timezone' => 'Asia/Hebron',
        ]);
        $first = $company->create(['public_id' => '01J00000000000000000ABC123']);
        $second = $company->create(['public_id' => '01J00000000000000001ABC123']);
        $third = $company->create(['public_id' => '01J00000000000000002DEF456']);
        $different = $company->create(['public_id' => '01J00000000000000003GHJ789', 'base_currency_code' => 'USD']);
        // An inaccessible company must affect neither the visible labels nor the ID suffixes.
        $foreign = $company->create(['public_id' => '01J00000000000000004DEF456', 'base_currency_code' => 'USD']);
        $user->companies()->attach([$first->id, $second->id, $third->id, $different->id]);

        $page = $this->actingAs($user)->withSession(['locale' => $locale])->get(route('companies.select'))
            ->assertOk()->assertDontSee($foreign->public_id);
        $dom = $this->xpath($page->getContent());
        $label = $locale === 'ar' ? 'معرّف المنشأة' : 'Company ID';
        $this->assertSame(4, $dom->query('//form[@action="'.route('company.switch').'"]')->length);
        foreach ([$first, $second, $third, $different] as $choice) {
            $button = '//form[input[@name="public_id" and @value="'.$choice->public_id.'"]]/button';
            $text = $dom->evaluate('normalize-space('.$button.')');
            $this->assertStringContainsString($name, $text);
            if ($choice === $different) {
                $this->assertStringNotContainsString($label, $text);

                continue;
            }

            $this->assertStringContainsString($label, $text);
            // Matching suffixes must still identify the exact company being opened.
            $reference = $choice === $third ? '…DEF456' : $choice->public_id;
            $this->assertSame(1, $dom->query($button.'//bdi[@dir="ltr" and text()="'.$reference.'"]')->length);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function companyNames(): iterable
    {
        foreach (['ar', 'en'] as $locale) {
            foreach (['suffix', 'collision', 'currency', 'timezone', 'unavailable'] as $case) {
                yield $locale.' '.$case => [$locale, $case];
            }
        }
    }

    #[DataProvider('companyNames')]
    public function test_the_workspace_keeps_the_active_company_identifiable(string $locale, string $case): void
    {
        $user = User::factory()->create();
        $names = ['name_ar' => 'متجر الأدوات', 'name_en' => 'Tool Shop'];
        $active = app(CreateCompanyAction::class)->execute($user, $names + [
            'base_currency_code' => 'ILS', 'timezone' => 'Asia/Hebron', 'default_locale' => $locale,
        ]);
        $suffix = substr($active->public_id, -6);
        $other = Company::factory()->create($names + [
            'public_id' => '01J00000000000000000'.($case === 'collision' ? $suffix : 'ABC123'),
            'base_currency_code' => $case === 'currency' ? 'USD' : 'ILS',
            'timezone' => $case === 'timezone' ? 'Asia/Amman' : 'Asia/Hebron',
            'status' => $case === 'unavailable' ? 'inactive' : 'active',
        ]);
        $user->companies()->attach($other->id);
        $foreign = Company::factory()->create($names + ['public_id' => '01J00000000000000001'.$suffix]);
        $page = $this->actingAs($user)->withSession(['locale' => $locale, 'active_company_id' => $active->id])
            ->get(route('dashboard'))->assertOk()->assertDontSee($foreign->public_id)->assertDontSee($other->public_id);
        $dom = $this->xpath($page->getContent());
        $expected = match ($case) {
            'suffix' => '…'.$suffix,
            'collision' => $active->public_id,
            'currency' => 'ILS',
            'timezone' => 'Asia/Hebron',
            default => null,
        };
        foreach (['//aside[@id="app-sidebar"]', '//header[contains(@class, "app-topbar")]'] as $selector) {
            $area = $dom->evaluate('normalize-space('.$selector.')');
            $this->assertStringContainsString($names['name_'.$locale], $area);
            $this->assertStringContainsString($locale === 'ar' ? 'المنشأة الحالية' : 'Current company', $area);
            if ($expected) {
                $this->assertSame(1, $dom->query($selector.'//bdi[@dir="ltr" and text()="'.$expected.'"]')->length);
            } else {
                $this->assertStringNotContainsString('…'.$suffix, $area);
            }
        }
        $switch = $dom->evaluate('normalize-space(//aside//a[@href="'.route('companies.select').'"])');
        $this->assertSame($expected ? ($locale === 'ar' ? 'تبديل المنشأة' : 'Switch company') : '', $switch);
    }

    #[DataProvider('locales')]
    public function test_a_company_that_cannot_be_opened_is_not_offered_to_an_active_member(string $locale): void
    {
        $user = User::factory()->create();
        $company = app(CreateCompanyAction::class)->execute($user, [
            'name_ar' => 'منشأة غير نشطة', 'name_en' => 'Inactive Company', 'base_currency_code' => 'ILS',
        ]);
        $company->update(['status' => 'inactive']);
        $this->actingAs($user)->withSession(['locale' => $locale]);

        foreach (['companies.setup', 'companies.select'] as $route) {
            $this->get(route($route))->assertOk()
                ->assertSee($locale === 'ar' ? 'اطلب من المسؤول' : 'Ask your administrator')
                ->assertSee('action="'.route('logout').'"', false)
                ->assertDontSee($company->public_id)
                ->assertDontSee('app:bootstrap-company')
                ->assertDontSee('href="'.route('platform.index').'"', false)
                ->assertDontSee('action="'.route('company.switch').'"', false);
        }
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}
