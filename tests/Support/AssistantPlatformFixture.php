<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Actions\Sales\CreateMoneyAccountAction;
use App\Application\AI\Media\SyntheticAdapter;
use App\Models\Company;
use App\Models\Quotation;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

final class AssistantPlatformFixture
{
    public static function enable(Company $company, int $global = 1000, int $limit = 500, int $buffer = 0): void
    {
        config(['assistant_platform.enabled' => true, 'assistant_platform.source' => 'synthetic']);
        self::companyPolicy($company);
        DB::table('assistant_platform')->where('id', 1)->update(['source' => 'synthetic', 'legacy_cutover_at' => now(), 'enabled' => true, 'alerts' => true, 'ceiling' => $global, 'verified_at' => now(), 'buffer' => $buffer]);
        DB::table('assistant_entitlements')->updateOrInsert(['company_id' => $company->id], ['paid' => true, 'starts_on' => today(), 'ends_on' => today()->addDay(), 'ceiling' => $limit]);
    }

    public static function companyPolicy(Company $company): void
    {
        if (! app()->environment('testing')) {
            throw new \LogicException('Only disposable assistant pairing is supported.');
        }
        DB::table('ai_company_policies')->updateOrInsert(['company_id' => $company->id], ['enabled' => true]);
    }

    public static function cashWorkflows(Company $company, User $owner): void
    {
        if (! app()->environment('testing')) {
            throw new \LogicException('Only disposable assistant pairing is supported.');
        }
        config(['assistant_platform.workflows_enabled' => true]);
        Vendor::create(['company_id' => $company->id, 'name_en' => 'Paper', 'name_ar' => 'الورق', 'status' => 'active', 'created_by' => $owner->id]);
        app(CreateMoneyAccountAction::class)->execute($company, $owner, [
            'account_type' => 'bank', 'currency_code' => 'ILS', 'name_en' => 'Main Bank', 'name_ar' => 'البنك الرئيسي',
        ]);
    }

    public static function acceptQuotation(Company $company, User $owner, string $quotationPublicId): void
    {
        if (! app()->environment('testing')) {
            throw new \LogicException('Only disposable assistant pairing is supported.');
        }
        DB::transaction(function () use ($company, $owner, $quotationPublicId) {
            $quote = Quotation::where('company_id', $company->id)->where('created_by', $owner->id)
                ->where('public_id', $quotationPublicId)->where('status', Quotation::STATUS_DRAFT)->lockForUpdate()->sole();
            $quote->transition(Quotation::STATUS_SENT, $owner);
            $quote->transition(Quotation::STATUS_ACCEPTED, $owner);
            Warehouse::firstOrCreate(['company_id' => $company->id, 'code' => 'WH-SECOND'], [
                'name_ar' => 'المستودع الثاني', 'name_en' => 'Second warehouse',
                'active' => true, 'is_transit' => false, 'created_by' => $owner->id,
            ]);
        });
    }

    public static function providers(string $purpose = 'text'): void
    {
        self::configure($purpose, now()->timestamp);
        self::seedRoute($purpose);
    }

    /** Stable catalog timestamps across independent PHP requests. Never use a live decoder or provider service. */
    public static function pairedAudio(int $verifiedAt, bool $seed = false): void
    {
        if (! app()->environment('testing') || $verifiedAt <= 0 || $verifiedAt > now()->timestamp) {
            throw new \LogicException('Only disposable assistant pairing is supported.');
        }
        config(['assistant_platform.enabled' => true, 'assistant_platform.profiles_enabled' => true,
            'assistant_platform.source' => 'synthetic', 'assistant_media.enabled' => true, 'assistant_media.decoder' => 'ffmpeg']);
        self::configure('audio', $verifiedAt);
        config(['assistant_platform.profiles.primary.input' => 2097152, 'assistant_platform.profiles.primary.output' => 16384]);
        app()->instance(SyntheticAdapter::class, new SyntheticAdapter(json_encode([
            'transcript' => 'قبضت خمس…', 'uncertain' => true,
        ], JSON_THROW_ON_ERROR), 1));
        if ($seed) {
            self::seedRoute('audio');
        }
    }

    private static function configure(string $purpose, int $verifiedAt): void
    {
        $profiles = [];
        foreach (['primary', 'fallback'] as $id) {
            $profiles[$id] = [
                'provider' => 'synthetic', 'model' => $id, 'version' => '1', 'region' => 'test', 'credential' => 'test-binding',
                'source' => 'synthetic', 'purpose' => $purpose, 'terms' => 'test-terms', 'price' => 'test-price',
                'verified_at' => $verifiedAt, 'expires_at' => $verifiedAt + 3600, 'tested' => true,
                'input' => 100, 'output' => 10, 'reasoning' => 0, 'media' => in_array($purpose, ['vision', 'audio'], true) ? 1 : 0, 'delivery' => in_array($purpose, ['alert', 'delivery'], true) ? 1 : 0, 'maximum_units' => 1,
            ];
        }
        config(['assistant_platform.profiles' => $profiles]);
    }

    private static function seedRoute(string $purpose): void
    {
        DB::table('assistant_provider_routes')->updateOrInsert(compact('purpose'), ['primary_profile' => 'primary', 'fallback_profile' => 'fallback']);
    }
}
