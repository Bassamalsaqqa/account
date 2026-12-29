<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

final class AssistantPlatformFixture
{
    public static function enable(Company $company, int $global = 1000, int $limit = 500, int $buffer = 0): void
    {
        config(['assistant_platform.enabled' => true, 'assistant_platform.source' => 'synthetic']);
        DB::table('assistant_platform')->where('id', 1)->update(['source' => 'synthetic', 'enabled' => true, 'alerts' => true, 'ceiling' => $global, 'verified_at' => now(), 'buffer' => $buffer]);
        DB::table('assistant_entitlements')->updateOrInsert(['company_id' => $company->id], ['paid' => true, 'starts_on' => today(), 'ends_on' => today()->addDay(), 'ceiling' => $limit]);
    }

    public static function providers(string $purpose = 'text'): void
    {
        $profiles = [];
        foreach (['primary', 'fallback'] as $id) {
            $profiles[$id] = [
                'provider' => 'synthetic', 'model' => $id, 'version' => '1', 'region' => 'test', 'credential' => 'test-binding',
                'source' => 'synthetic', 'purpose' => $purpose, 'terms' => 'test-terms', 'price' => 'test-price',
                'verified_at' => now()->timestamp, 'expires_at' => now()->addHour()->timestamp, 'tested' => true,
                'input' => 100, 'output' => 10, 'reasoning' => 0, 'media' => in_array($purpose, ['vision', 'audio'], true) ? 1 : 0, 'delivery' => in_array($purpose, ['alert', 'delivery'], true) ? 1 : 0, 'maximum_units' => 1,
            ];
        }
        config(['assistant_platform.profiles' => $profiles]);
        DB::table('assistant_provider_routes')->updateOrInsert(compact('purpose'), ['primary_profile' => 'primary', 'fallback_profile' => 'fallback']);
    }
}
