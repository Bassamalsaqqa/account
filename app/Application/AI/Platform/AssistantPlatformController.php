<?php

declare(strict_types=1);

namespace App\Application\AI\Platform;

use App\Application\AI\AiGovernance;
use App\Application\Platform\PlatformAccess;
use App\Models\Company;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final readonly class AssistantPlatformController
{
    private const UNITS = ['required', 'integer', 'regex:/^(0|[1-9][0-9]{0,17})$/D'];

    public function __construct(private PlatformAccess $access, private ProviderProfiles $profiles) {}

    public function index(Request $request): Response
    {
        $this->access->authorizeRead('assistant.manage');
        $pool = DB::table('assistant_platform')->where('id', 1)->firstOrFail();
        $search = $request->validate(['q' => 'nullable|string|max:100'])['q'] ?? '';
        $companies = Company::query()->leftJoin('assistant_entitlements as e', 'e.company_id', '=', 'companies.id')
            ->select(['companies.public_id', 'companies.name_ar', 'companies.name_en', 'e.*'])
            ->when($search !== '', fn ($q) => $q->where(fn ($names) => $names->where('name_ar', 'like', "%$search%")->orWhere('name_en', 'like', "%$search%")->orWhere('companies.public_id', $search)))
            ->orderBy('companies.id')->simplePaginate(10)->withQueryString();
        $choices = [];
        foreach (ProviderProfiles::PURPOSES as $purpose) {
            $choices[$purpose] = [];
            foreach (array_keys(config('assistant_platform.profiles')) as $id) {
                if ($profile = $this->profiles->verified($purpose, (string) $id)) {
                    $choices[$purpose][$id] = $profile;
                }
            }
        }

        return response()->view('platform.assistant', compact('pool', 'companies', 'search', 'choices') + [
            'routes' => DB::table('assistant_provider_routes')->get()->keyBy('purpose'),
            'failures' => DB::table('assistant_charge_attempts')->where('state', 'failed')->count(),
            'uncertain' => DB::table('assistant_charge_attempts')->where('state', 'uncertain')->orWhere(fn ($query) => $query->where('state', 'held')->where('created_at', '<=', now()->subHour()))->count(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request): RedirectResponse
    {
        DB::transaction(function () use ($request) {
            $grant = $this->access->authorize('assistant.manage', true);
            $data = $request->validate(['revision' => 'required|integer|min:1', 'operation' => 'required|in:service,funding,company,provider']);
            $pool = DB::table('assistant_platform')->where('id', 1)->lockForUpdate()->firstOrFail();
            abort_unless($pool->revision === (int) $data['revision'], 409, __('assistant_platform.changed'));
            $changes = match ($data['operation']) {
                'service' => $request->validate(['enabled' => 'required|boolean', 'alerts' => 'required|boolean']),
                'funding' => $this->funding($request, $pool),
                'company' => $this->company($request, $pool->revision + 1),
                'provider' => $this->provider($request),
                default => abort(422),
            };
            $revision = $pool->revision + 1;
            $global = in_array($data['operation'], ['funding', 'service'], true) ? $changes : [];
            unset($global['reference']);
            if ($global && (array_diff_assoc(array_intersect_key($global, array_flip(['source', 'ceiling', 'buffer', 'enabled'])), (array) $pool) !== [])) {
                $global['authority_revision'] = $revision;
            }
            $eventChanges = $changes;
            $enablingService = $data['operation'] === 'service'
                && in_array($changes['enabled'] ?? null, [true, 1, '1'], true);
            if ($pool->legacy_cutover_at === null) {
                $cutoverAt = $enablingService
                    ? (AiGovernance::platformCutoverEvidenceAt($pool) ?? now()->toDateTimeString())
                    : AiGovernance::platformCutoverEvidenceAt($pool);
                if ($cutoverAt !== null) {
                    $global['legacy_cutover_at'] = $cutoverAt;
                    $eventChanges['legacy_cutover_at'] = $cutoverAt;
                }
            }
            DB::table('assistant_platform')->where('id', 1)->update(compact('revision') + $global);
            DB::table('assistant_operator_events')->insert([
                'actor_id' => $grant->user_id, 'grant_revision' => $grant->revision, 'operation' => $data['operation'],
                'revision' => $revision, 'changes' => json_encode($eventChanges, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        }, 3);

        return back()->with('platform_success', __('assistant_platform.saved'));
    }

    /** @return array<string,mixed> */
    private function funding(Request $request, object $pool): array
    {
        $data = $request->validate(['buffer' => self::UNITS, 'ceiling' => self::UNITS, 'verified' => 'accepted', 'reference' => 'required|string|max:80|regex:/^[a-zA-Z0-9._-]+$/D']);
        $source = config('assistant_platform.source');
        if (! is_string($source) || ! trim($source) || ($pool->source !== null && $pool->source !== $source)) {
            throw ValidationException::withMessages(['verified' => __('assistant_platform.no_source')]);
        }

        return ['source' => $source, 'verified_at' => now()->toDateTimeString(), 'buffer' => $data['buffer'], 'ceiling' => $data['ceiling'], 'reference' => $data['reference']];
    }

    /** @return array<string,mixed> */
    private function company(Request $request, int $revision): array
    {
        $data = $request->validate(['company' => 'required|ulid', 'paid' => 'required|boolean', 'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on', 'ceiling' => self::UNITS]);
        $company = Company::query()->where('public_id', $data['company'])->firstOrFail();
        unset($data['company']);
        $key = ['company_id' => $company->id];
        DB::table('assistant_entitlements')->updateOrInsert($key, $data + ['authority_revision' => $revision]);

        return $key + $data;
    }

    /** @return array<string,mixed> */
    private function provider(Request $request): array
    {
        $data = $request->validate(['purpose' => ['required', Rule::in(ProviderProfiles::PURPOSES)], 'primary_profile' => 'present|nullable|string|max:100', 'fallback_profile' => 'present|nullable|string|max:100']);
        $purpose = $data['purpose'];
        $primary = $this->profiles->verified($purpose, $data['primary_profile']);
        $fallback = $this->profiles->verified($purpose, $data['fallback_profile']);
        if (($data['primary_profile'] !== null && ! $primary) || ($data['fallback_profile'] !== null && (! $primary || ! $this->profiles->compatible($primary, $fallback)))) {
            throw ValidationException::withMessages(['primary_profile' => __('assistant_platform.invalid_profile')]);
        }
        DB::table('assistant_provider_routes')->updateOrInsert(compact('purpose'), $data);

        return $data;
    }
}
