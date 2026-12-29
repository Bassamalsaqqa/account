<?php

declare(strict_types=1);

namespace App\Application\AI;

use App\Application\Platform\SupportViewContext;
use App\Application\Platform\TenantWriteAccess;
use App\Application\Reporting\Security\ReportingGuard;
use App\Exceptions\NoActiveCompanyException;
use App\Models\AiCompanyPolicy;
use App\Models\AiProviderConnection;
use App\Models\AiUserPreference;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\User;
use App\Services\Audit\AuditService;
use App\Services\Sales\SalesActorGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

final class AiGovernance
{
    /** A configured or previously activated platform must never fall back to the old unmetered channel after a stop. */
    public static function legacyEnabled(): bool
    {
        if (config('ai_assistant.enabled') !== true || config('assistant_platform.enabled') === true) {
            return false;
        }
        try {
            $pool = DB::table('assistant_platform')->where('id', 1)
                ->first(['enabled', 'held', 'settled', 'legacy_cutover_at']);
            if ($pool === null || (bool) $pool->enabled || $pool->legacy_cutover_at !== null) {
                return false;
            }

            return self::platformCutoverEvidenceAt($pool) === null;
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * Detect historical activation or real platform work/charges without inferring cutover from revision alone.
     *
     * @internal
     */
    public static function platformCutoverEvidenceAt(object $pool): ?string
    {
        $lastId = 0;
        while (true) {
            $events = DB::table('assistant_operator_events')
                ->where('operation', 'service')
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit(100)
                ->get(['id', 'changes', 'created_at']);
            if ($events->isEmpty()) {
                break;
            }
            foreach ($events as $event) {
                $lastId = (int) $event->id;
                $decoded = json_decode((string) $event->changes, true);
                if (is_array($decoded) && in_array($decoded['enabled'] ?? null, [true, 1, '1'], true)) {
                    return is_string($event->created_at) && $event->created_at !== ''
                        ? $event->created_at
                        : now()->toDateTimeString();
                }
            }
        }

        if ((bool) ($pool->enabled ?? false)
            || (string) ($pool->held ?? '0') !== '0'
            || (string) ($pool->settled ?? '0') !== '0'
            || DB::table('assistant_entitlements')->where('held', '<>', 0)->orWhere('settled', '<>', 0)->exists()
            || DB::table('assistant_charge_attempts')->exists()
            || DB::table('assistant_operations')->exists()) {
            return now()->toDateTimeString();
        }

        return null;
    }

    public function authorizeCapability(Company $company, User $actor, string $permission): void
    {
        DB::transaction(fn () => app(SalesActorGuard::class)->lockAndAuthorize((int) $company->id, $actor, $permission));
    }

    public function can(Company $company, User $actor, string $permission): bool
    {
        try {
            $this->authorizeCapability($company, $actor, $permission);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /**
     * Cheap presentation eligibility gate.
     * Short-circuits global OFF before policy lookup; it is NEVER authorization.
     * Does not cache permissions or membership, and introduces no static/singleton cross-request cached policy.
     */
    public static function isPresentationEligible(?Company $company): bool
    {
        if ($company === null) {
            return false;
        }

        if (! self::legacyEnabled()) {
            return false;
        }

        $disabledCompanyIds = config('ai_assistant.disabled_company_ids', []);
        if (in_array((string) $company->id, $disabledCompanyIds, true)) {
            return false;
        }

        $policy = AiCompanyPolicy::where('company_id', $company->id)->first();
        if ($policy === null || ! $policy->enabled) {
            return false;
        }

        return true;
    }

    /**
     * Fresh request-local presentation capability check for rendering the launcher.
     * Never acquires row locks or transactions, and never caches authoritative grants.
     * Reuses locally acquired snapshots only within this presentation evaluation.
     */
    public function canPresentLauncher(?Company $company, ?User $actor, string $context = 'auto'): bool
    {
        if ($company === null || ! $actor instanceof User) {
            return false;
        }

        if (! self::legacyEnabled()) {
            return false;
        }

        $disabledCompanyIds = config('ai_assistant.disabled_company_ids', []);
        if (in_array((string) $company->id, $disabledCompanyIds, true)) {
            return false;
        }

        $policy = AiCompanyPolicy::where('company_id', $company->id)->first();
        if ($policy === null || ! $policy->enabled) {
            return false;
        }

        if ($context === 'auto' && ! ($policy->settings['global_button_enabled'] ?? true)) {
            return false;
        }

        try {
            $permissions = app(ReportingGuard::class)->readPermissions($company, $actor, 'ai.assistant.use');
        } catch (AuthorizationException|NoActiveCompanyException) {
            return false;
        }

        if ($context === 'auto') {
            if ($this->presentedIntents($policy, $permissions) !== []) {
                return true;
            }

            $questions = $policy->settings['questions'] ?? [];
            if (is_array($questions) && ($questions['enabled'] ?? false) === true && config('ai_assistant.questions.enabled') === true) {
                return app(AssistantReportCatalog::class)->hasPresentableReport($policy, $permissions);
            }

            return false;
        }

        if (in_array($context, ['sales', 'purchase'], true)) {
            return in_array($context, $this->presentedIntents($policy, $permissions), true);
        }

        return false;
    }

    public function authorizeUse(Company $company, User $actor, string $intent, bool $speech = false): AiCompanyPolicy
    {
        if (! self::legacyEnabled()
            || in_array((string) $company->id, config('ai_assistant.disabled_company_ids', []), true)
            || $speech) {
            throw new AssistantUnavailable('disabled');
        }

        return DB::transaction(function () use ($company, $actor, $intent): AiCompanyPolicy {
            $this->authorizeCapability($company, $actor, 'ai.assistant.use');
            if (! in_array($intent, ['sales', 'purchase', 'auto', 'question', 'connection_test'], true)) {
                throw new AssistantUnavailable('intent_unsupported');
            }
            $policy = AiCompanyPolicy::where('company_id', $company->id)->lockForUpdate()->first();
            if ($policy === null || ! $policy->enabled) {
                throw new AssistantUnavailable('disabled');
            }
            if ($intent === 'connection_test') {
                $this->requireOwner($company, $actor);
                $this->authorizeCapability($company, $actor, 'ai.settings.manage');
                $this->authorizeCapability($company, $actor, 'ai.credentials.manage');
            } elseif ($intent === 'question') {
                $questions = $policy->settings['questions'] ?? [];
                if (! is_array($questions) || ($questions['enabled'] ?? false) !== true) {
                    throw new AssistantUnavailable('disabled');
                }
                if (app(AssistantReportCatalog::class)->permittedKeys($company, $actor) === []) {
                    throw new AuthorizationException('At least one permitted report capability is required.');
                }
            } else {
                $enabledIntents = $policy->settings['allowed_intents'] ?? ['sales', 'purchase'];
                if ($intent !== 'auto' && ! in_array($intent, $enabledIntents, true)) {
                    throw new AuthorizationException('This AI workflow is disabled by company policy.');
                }
                if ($intent === 'auto' && $this->allowedIntents($company, $actor) === []) {
                    throw new AuthorizationException('At least one permitted canonical AI workflow is required.');
                }
                if ($intent !== 'auto') {
                    $permissions = $intent === 'sales'
                        ? ['ai.sales.use', 'sales.invoice.create', 'sales.invoice.view']
                        : ['ai.purchases.use', 'purchasing.purchase.create', 'purchasing.purchase.view', 'purchasing.cost.view'];
                    foreach ($permissions as $permission) {
                        $this->authorizeCapability($company, $actor, $permission);
                    }
                }
            }

            return $policy;
        });
    }

    public function authorizeLauncher(Company $company, User $actor, string $context): AiCompanyPolicy
    {
        if ($context === 'auto') {
            try {
                $policy = $this->authorizeUse($company, $actor, 'auto');
            } catch (AuthorizationException) {
                $policy = $this->authorizeUse($company, $actor, 'question');
            }
            if (! ($policy->settings['global_button_enabled'] ?? true)) {
                throw new AssistantUnavailable('disabled');
            }

            return $policy;
        }

        $policy = $this->authorizeUse($company, $actor, $context);

        return $policy;
    }

    /**
     * @return list<string>
     */
    public function allowedIntents(Company $company, User $actor): array
    {
        if (! self::legacyEnabled()) {
            return [];
        }
        $policy = AiCompanyPolicy::where('company_id', $company->id)->first();
        if ($policy === null || ! $policy->enabled) {
            return [];
        }
        try {
            $permissions = app(ReportingGuard::class)->readPermissions($company, $actor, 'ai.assistant.use');
        } catch (AuthorizationException|NoActiveCompanyException) {
            return [];
        }

        return $this->presentedIntents($policy, $permissions);
    }

    /** @param list<string> $permissions
     * @return list<string>
     */
    private function presentedIntents(AiCompanyPolicy $policy, array $permissions): array
    {
        $enabledIntents = $policy->settings['allowed_intents'] ?? ['sales', 'purchase'];
        $allowed = [];
        foreach ([
            'sales' => ['ai.assistant.use', 'ai.sales.use', 'sales.invoice.create', 'sales.invoice.view'],
            'purchase' => ['ai.assistant.use', 'ai.purchases.use', 'purchasing.purchase.create', 'purchasing.purchase.view', 'purchasing.cost.view'],
        ] as $intent => $required) {
            if (! in_array($intent, $enabledIntents, true)) {
                continue;
            }
            if (array_diff($required, $permissions) === []) {
                $allowed[] = $intent;
            }
        }

        return $allowed;
    }

    /** @param array<string, mixed> $input */
    public function updatePolicy(Company $company, User $actor, array $input, ?int $expectedRevision = null): AiCompanyPolicy
    {
        if (array_diff(array_keys($input), ['enabled', 'personal_credentials_enabled', 'follow_up_enabled', 'workflow_mode', 'speech_method', 'settings']) !== []) {
            throw new AssistantUnavailable('policy_invalid');
        }
        $values = Validator::make($input, [
            'enabled' => ['required', 'boolean'], 'personal_credentials_enabled' => ['required', 'boolean'],
            'follow_up_enabled' => ['required', 'boolean'], 'workflow_mode' => ['required', 'in:seamless,guided'],
            'speech_method' => ['required', 'in:disabled'],
            'settings' => ['required', 'array'],
        ])->validate();
        $values['settings'] = $this->validateSettings($values['settings']);
        if ($values['personal_credentials_enabled']) {
            throw new AssistantUnavailable('policy_invalid');
        }

        return DB::transaction(function () use ($company, $actor, $values, $expectedRevision): AiCompanyPolicy {
            app(TenantWriteAccess::class)->assertWritable((int) $company->id);
            $this->authorizeCapability($company, $actor, 'ai.settings.manage');
            $policy = AiCompanyPolicy::where('company_id', $company->id)->lockForUpdate()->first()
                ?? new AiCompanyPolicy(['company_id' => $company->id, 'revision' => 0]);
            if ($expectedRevision !== null && (int) $policy->revision !== $expectedRevision) {
                throw new AssistantUnavailable('proposal_stale');
            }
            if ((bool) $values['enabled'] !== (bool) $policy->enabled
                || (bool) $values['personal_credentials_enabled'] !== (bool) $policy->personal_credentials_enabled) {
                $this->requireOwner($company, $actor);
            }
            $settings = $values['settings'];
            foreach ($settings['allowed_connections'] as $id) {
                if (! AiProviderConnection::where('company_id', $company->id)->whereNull('owner_user_id')->where('credential_source', 'company_byok')->whereNull('revoked_at')
                    ->where('provider', 'deepseek')->where('model', 'deepseek-flash')->where('region', 'global')
                    ->where('capability', 'text_structured')->where('public_id', $id)->exists()) {
                    throw new AssistantUnavailable('policy_invalid');
                }
            }
            foreach (['text_connection' => 'text_structured', 'speech_connection' => 'audio_transcription'] as $field => $capability) {
                foreach ([$settings[$field] ?? null, $settings['fallback'][$field] ?? null] as $id) {
                    if ($id !== null && (! in_array($id, $settings['allowed_connections'], true)
                        || ! AiProviderConnection::where('company_id', $company->id)->whereNull('owner_user_id')
                            ->where('public_id', $id)->where('capability', $capability)->exists())) {
                        throw new AssistantUnavailable('policy_invalid');
                    }
                }
            }
            foreach (array_keys($settings['pricing']) as $id) {
                if (! in_array($id, [...$settings['allowed_connections'], ...($settings['allowed_personal_routes'] ?? [])], true)) {
                    throw new AssistantUnavailable('policy_invalid');
                }
            }
            if (($policy->settings['questions']['allowed_reports'] ?? []) !== ($settings['questions']['allowed_reports'] ?? [])) {
                // Authenticate older consent against the old policy before its list changes.
                $this->preserveQuestionConsentCompatibility($policy, $actor);
            }
            $policy->fill($values);
            $policy->revision = (int) $policy->revision + 1;
            $policy->save();
            app(AuditService::class)->log((int) $company->id, 'ai.policy.updated', 'AI company policy updated.', (int) $actor->id, $policy, meta: ['revision' => $policy->revision, 'enabled' => $policy->enabled]);

            return $policy;
        });
    }

    /** @param array<string, mixed> $selection */
    public function provision(Company $company, User $actor, array $selection, #[SensitiveParameter] string $secret, #[SensitiveParameter] string $password, ?string $replaceId = null): AiProviderConnection
    {
        if (array_diff(array_keys($selection), ['provider', 'model', 'region', 'capability', 'credential_source']) !== []) {
            throw new AssistantUnavailable('provider_configuration');
        }
        $route = app(ProviderCapabilityRegistry::class)->resolve(
            (string) ($selection['provider'] ?? ''), (string) ($selection['model'] ?? ''),
            (string) ($selection['region'] ?? ''), (string) ($selection['capability'] ?? ''),
        );
        new ProviderCredential($secret);
        $source = $selection['credential_source'] ?? '';
        if ($source !== DeepSeekDefaults::CREDENTIAL_SOURCE) {
            throw new AssistantUnavailable('provider_configuration');
        }

        return DB::transaction(function () use ($company, $actor, $route, $source, $secret, $password, $replaceId): AiProviderConnection {
            app(TenantWriteAccess::class)->assertWritable((int) $company->id);
            $this->authorizeCredential($company, $actor, $source);
            $this->requireOwner($company, $actor);
            $this->reauthenticate($actor, $password);
            $connection = $replaceId === null ? new AiProviderConnection([
                'company_id' => $company->id, 'public_id' => (string) Str::uuid(), 'revision' => 0,
                'owner_user_id' => null,
                'credential_source' => $source,
            ]) : $this->findOwnedConnection($company, $actor, $replaceId, true);
            if ($connection->revoked_at !== null) {
                throw new AssistantUnavailable('credential_revoked');
            }
            if ($connection->credential_source !== $source) {
                throw new AuthorizationException('Credential ownership cannot change.');
            }
            $connection->fill([
                'provider' => $route['provider'], 'model' => $route['model'], 'region' => $route['region'],
                'capability' => $route['capability'], 'secret_ciphertext' => Crypt::encryptString($secret),
                'revoked_at' => null, 'verification_status' => 'configured_unverified',
            ]);
            $connection->revision = (int) $connection->revision + 1;
            $connection->save();
            app(AuditService::class)->log((int) $company->id, 'ai.credential.configured', 'AI provider connection configured.', (int) $actor->id, $connection, meta: ['public_id' => $connection->public_id, 'provider' => $connection->provider, 'model' => $connection->model, 'region' => $connection->region, 'source' => $connection->credential_source, 'revision' => $connection->revision]);

            return $connection;
        });
    }

    public function revoke(Company $company, User $actor, string $id, #[SensitiveParameter] string $password): void
    {
        DB::transaction(function () use ($company, $actor, $id, $password): void {
            $connection = $this->findOwnedConnection($company, $actor, $id, true);
            $this->authorizeCredential($company, $actor, $connection->credential_source, false);
            $this->reauthenticate($actor, $password);
            // Preserve ownership/version metadata; erase ciphertext after explicit revocation.
            $connection->update(['secret_ciphertext' => '', 'revoked_at' => now(), 'revision' => (int) $connection->revision + 1,
                'verification_status' => 'revoked']);
            app(AuditService::class)->log((int) $company->id, 'ai.credential.revoked', 'AI provider connection revoked.', (int) $actor->id, $connection, meta: ['public_id' => $connection->public_id, 'revision' => $connection->revision]);
        });
    }

    /** Local configuration validation is never a billed provider connection test. */
    public function validateConnection(Company $company, User $actor, string $id, #[SensitiveParameter] string $password): string
    {
        return DB::transaction(function () use ($company, $actor, $id, $password): string {
            $connection = $this->findOwnedConnection($company, $actor, $id, true);
            $this->authorizeCredential($company, $actor, $connection->credential_source);
            $this->reauthenticate($actor, $password);
            app(ProviderCapabilityRegistry::class)->resolve($connection->provider, $connection->model, $connection->region, $connection->capability);
            if ($connection->revoked_at !== null) {
                throw new AssistantUnavailable('credential_revoked');
            }
            $this->credential($connection);

            return 'configured_unverified';
        });
    }

    /** @return list<array<string, mixed>> */
    public function visibleConnections(Company $company, User $actor): array
    {
        $this->authorizeCapability($company, $actor, 'ai.assistant.use');

        return AiProviderConnection::where('company_id', $company->id)
            ->whereNull('owner_user_id')->where('credential_source', 'company_byok')->where('provider', 'deepseek')
            ->where('model', 'deepseek-flash')->where('region', 'global')->where('capability', 'text_structured')
            ->orderBy('id')->get()->map(fn (AiProviderConnection $row) => $row->only([
                'public_id', 'provider', 'model', 'region', 'capability', 'credential_source', 'revision', 'revoked_at', 'verification_status',
            ]))->all();
    }

    /** Settings operators may manage credentials without obtaining transaction permissions.
     * @return list<array<string, mixed>>
     */
    public function managedConnections(Company $company, User $actor): array
    {
        $allowed = false;
        foreach (['ai.settings.manage', 'ai.credentials.manage'] as $permission) {
            try {
                $this->authorizeCapability($company, $actor, $permission);
                $allowed = true;
                break;
            } catch (AuthorizationException) {
                // Try only the explicitly delegated governance capabilities.
            }
        }
        if (! $allowed) {
            throw new AuthorizationException('AI governance permission is required.');
        }

        return AiProviderConnection::where('company_id', $company->id)
            ->whereNull('owner_user_id')->where('credential_source', 'company_byok')->where('provider', 'deepseek')
            ->where('model', 'deepseek-flash')->where('region', 'global')->where('capability', 'text_structured')
            ->orderBy('id')->get()->map(fn (AiProviderConnection $row) => $row->only([
                'public_id', 'provider', 'model', 'region', 'capability', 'credential_source', 'revision', 'revoked_at', 'verification_status',
            ]))->all();
    }

    public function ownedConnection(Company $company, User $actor, string $id, bool $lock = false): AiProviderConnection
    {
        // Company-first actor lock, even for a caller that has not started a transaction.
        if (DB::transactionLevel() === 0) {
            return DB::transaction(fn () => $this->ownedConnection($company, $actor, $id, $lock));
        }
        $this->authorizeCapability($company, $actor, 'ai.assistant.use');

        return $this->findOwnedConnection($company, $actor, $id, $lock);
    }

    private function findOwnedConnection(Company $company, User $actor, string $id, bool $lock): AiProviderConnection
    {
        $query = AiProviderConnection::where('company_id', $company->id)->where('public_id', $id)
            ->where(fn ($query) => $query->whereNull('owner_user_id')->orWhere('owner_user_id', $actor->id));
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    /** @return list<array<string, mixed>> */
    public function permittedConnections(Company $company, User $actor, string $intent): array
    {
        $policy = $this->authorizeUse($company, $actor, $intent);
        $visible = $this->visibleConnections($company, $actor);
        $permitted = [];
        foreach ($visible as $metadata) {
            if ($metadata['revoked_at'] !== null) {
                continue;
            }
            $connection = $this->ownedConnection($company, $actor, $metadata['public_id']);
            if (! $this->connectionAllowed($policy, $connection)) {
                continue;
            }
            $permitted[] = $metadata;
        }

        return $permitted;
    }

    /** @return array{connection: AiProviderConnection, policy: AiCompanyPolicy} */
    public function routeConnection(Company $company, User $actor, string $id, string $intent, string $capability, ?int $expectedRevision = null, bool $lock = false): array
    {
        return DB::transaction(function () use ($company, $actor, $id, $intent, $capability, $expectedRevision, $lock): array {
            $policy = $this->authorizeUse($company, $actor, $intent, $capability === 'audio_transcription');
            try {
                $connection = $this->ownedConnection($company, $actor, $id, $lock);
            } catch (ModelNotFoundException) {
                throw new AssistantUnavailable('credential_revoked');
            }
            if ($connection->revoked_at !== null || ($expectedRevision !== null && (int) $connection->revision !== $expectedRevision)
                || $connection->capability !== $capability
                || ! $this->connectionAllowed($policy, $connection)) {
                throw new AssistantUnavailable('credential_revoked');
            }
            app(ProviderCapabilityRegistry::class)->resolve($connection->provider, $connection->model, $connection->region, $capability);

            return ['connection' => $connection, 'policy' => $policy];
        });
    }

    /**
     * Linearization boundary: a dispatch grant committed before company AI is disabled (OFF)
     * may still be sent to the external provider, finish, and incur charges upstream.
     * New dispatch grant attempts after OFF are immediately rejected.
     * No database transactions or row locks may be held across external network/provider I/O.
     * Late publication must recheck current policy enablement and revision before committing handoffs or mutations.
     *
     * @return array{connection: AiProviderConnection, policy: AiCompanyPolicy, credential: ProviderCredential}
     */
    public function dispatchConnection(Company $company, User $actor, string $id, string $intent, string $capability, ?int $expectedRevision = null): array
    {
        return DB::transaction(function () use ($company, $actor, $id, $intent, $capability, $expectedRevision): array {
            $routed = $this->routeConnection($company, $actor, $id, $intent, $capability, $expectedRevision, true);
            $connection = $routed['connection'];
            $policy = $routed['policy'];
            if (config('ai_assistant.provider_approved') !== true || config('ai_assistant.provider') !== 'direct') {
                throw new AssistantUnavailable('disabled');
            }

            return ['connection' => $connection, 'policy' => $policy, 'credential' => $this->credential($connection)];
        });
    }

    private function connectionAllowed(AiCompanyPolicy $policy, AiProviderConnection $connection): bool
    {
        return $connection->owner_user_id === null
            && $connection->credential_source === DeepSeekDefaults::CREDENTIAL_SOURCE
            && $connection->provider === DeepSeekDefaults::PROVIDER
            && $connection->model === DeepSeekDefaults::MODEL
            && $connection->region === DeepSeekDefaults::REGION
            && $connection->capability === DeepSeekDefaults::CAPABILITY
            && ($policy->settings['text_connection'] ?? null) === $connection->public_id
            && in_array($connection->public_id, $policy->settings['allowed_connections'] ?? [], true);
    }

    private function credential(AiProviderConnection $connection): ProviderCredential
    {
        try {
            return new ProviderCredential(Crypt::decryptString($connection->secret_ciphertext));
        } catch (Throwable) {
            throw new AssistantUnavailable('credential_invalid');
        }
    }

    public function consentFingerprint(AiCompanyPolicy $policy, AiProviderConnection $connection, string $scope = 'transaction'): string
    {
        return $this->fingerprint($policy, $connection, $scope);
    }

    private function fingerprint(AiCompanyPolicy $policy, AiProviderConnection $connection, string $scope, bool $legacyQuestion = false): string
    {
        $scopeValues = match ($scope) {
            'transaction' => $policy->settings['allowed_intents'] ?? ['sales', 'purchase'],
            'question' => $policy->settings['questions']['allowed_reports'] ?? [],
            default => [],
        };
        sort($scopeValues);
        $payload = [
            'consent_contract' => 2, 'company' => $policy->company_id,
            'connection' => $connection->public_id, 'connection_revision' => $connection->revision,
            'provider' => $connection->provider, 'model' => $connection->model,
            'region' => $connection->region, 'source' => $connection->credential_source,
            'capability' => $connection->capability, 'scope' => $scope, 'authorized_scope' => $scopeValues,
            'scope_enabled' => $scope !== 'question' || ($policy->settings['questions']['enabled'] ?? false),
            'privacy' => $policy->settings['privacy'] ?? [],
        ];
        if ($scope === 'question' && ! $legacyQuestion) {
            // Permissions/activation are independent fresh authority, not disclosure terms.
            $payload['consent_contract'] = 3;
            unset($payload['authorized_scope'], $payload['scope_enabled']);
        }

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /** Recognize existing proof, never a new acknowledgement; company/policy lock is held. */
    private function preserveQuestionConsentCompatibility(AiCompanyPolicy $policy, User $actor): void
    {
        $id = $policy->settings['text_connection'] ?? null;
        if (! $policy->exists || ! is_string($id)) {
            return;
        }
        $connection = AiProviderConnection::where('company_id', $policy->company_id)->where('public_id', $id)
            ->whereNull('revoked_at')->first();
        if ($connection === null || ! $this->connectionAllowed($policy, $connection)) {
            return;
        }
        $legacy = $this->fingerprint($policy, $connection, 'question', true);
        $compatible = $this->consentFingerprint($policy, $connection, 'question');
        $key = 'question:'.$id;
        $recognized = 0;
        AiUserPreference::where('company_id', $policy->company_id)->whereNotNull('consents')->lockForUpdate()
            ->chunkById(100, function ($preferences) use ($legacy, $compatible, $key, &$recognized): void {
                foreach ($preferences as $preference) {
                    $stored = $preference->consents ?? [];
                    $entry = $stored[$key] ?? null;
                    if (! is_array($entry) || ! is_string($entry['fingerprint'] ?? null)
                        || ! is_string($entry['recorded_at'] ?? null) || $entry['recorded_at'] === ''
                        || ! hash_equals($legacy, $entry['fingerprint'])
                        || (($entry['compatible_fingerprint'] ?? null) === $compatible
                            && ($entry['compatible_legacy_fingerprint'] ?? null) === $legacy)) {
                        continue;
                    }
                    // Keep original hash and acknowledgement timestamp; old privacy only.
                    $stored[$key] = [...$entry, 'compatible_fingerprint' => $compatible, 'compatible_legacy_fingerprint' => $legacy];
                    $preference->update(['consents' => $stored]);
                    $recognized++;
                }
            });
        if ($recognized > 0) {
            app(AuditService::class)->log((int) $policy->company_id, 'ai.consent.compatibility_recognized',
                'Existing question consent recognized under an equivalent disclosure contract.', (int) $actor->id, $policy,
                meta: ['scope' => 'question', 'from_contract' => 2, 'to_contract' => 3, 'recognized_count' => $recognized]);
        }
    }

    /** @param array<string, string> $consents [connectionId => fingerprint] */
    public function recordConsents(Company $company, User $actor, array $consents, string $scope = 'transaction'): void
    {
        if (! in_array($scope, ['transaction', 'question', 'connection_test'], true)) {
            throw new AssistantUnavailable('consent_stale');
        }
        DB::transaction(function () use ($company, $actor, $consents, $scope): void {
            $policy = $this->authorizeUse($company, $actor, match ($scope) {
                'question' => 'question', 'connection_test' => 'connection_test', default => 'auto',
            });
            $preference = AiUserPreference::firstOrCreate(['company_id' => $company->id, 'user_id' => $actor->id]);
            $stored = $preference->consents ?? [];
            $now = now('UTC')->toIso8601String();
            foreach ($consents as $connectionId => $fingerprint) {
                $isQuestion = $scope === 'question';
                $actualId = (string) $connectionId;
                $connection = $this->ownedConnection($company, $actor, $actualId, true);
                if ($connection->revoked_at !== null || ! $this->connectionAllowed($policy, $connection)
                    || $connection->credential_source !== DeepSeekDefaults::CREDENTIAL_SOURCE) {
                    throw new AssistantUnavailable('credential_revoked');
                }
                $effectiveScope = $scope;
                if (! hash_equals($this->consentFingerprint($policy, $connection, $effectiveScope), (string) $fingerprint)) {
                    throw new AssistantUnavailable('consent_stale');
                }
                $storeKey = $scope === 'transaction' ? $actualId : $scope.':'.$actualId;
                app(AuditService::class)->log((int) $company->id, 'ai.consent.recorded', 'AI text consent recorded.', (int) $actor->id, $preference, meta: [
                    'scope' => $scope, 'connection' => $actualId, 'fingerprint' => $fingerprint,
                    'previous_fingerprint' => $stored[$storeKey]['fingerprint'] ?? null,
                ]);
                $stored[$storeKey] = ['fingerprint' => $fingerprint, 'recorded_at' => $now];
            }
            $preference->update(['consents' => $stored]);
        });
    }

    public function recordConsent(Company $company, User $actor, string $connectionId, string $fingerprint, string $scope = 'transaction'): void
    {
        $this->recordConsents($company, $actor, [$connectionId => $fingerprint], $scope);
    }

    public function requireConsent(AiCompanyPolicy $policy, AiProviderConnection $connection, User $actor, string $scope = 'transaction'): void
    {
        // Legacy explicit audit-consent validation only; runtime dispatch does not call this method.
        if (! $this->hasConsent($policy, $connection, $actor, $scope)) {
            throw new AssistantUnavailable('consent');
        }
    }

    /** Disclosure check only; never grants company/report/dispatch authority. */
    public function hasConsent(AiCompanyPolicy $policy, AiProviderConnection $connection, User $actor,
        string $scope = 'transaction', ?AiUserPreference $preferences = null): bool
    {
        if (! in_array($scope, ['transaction', 'question', 'connection_test'], true)
            || (int) $connection->company_id !== (int) $policy->company_id || $connection->revoked_at !== null) {
            return false;
        }
        $preferences ??= AiUserPreference::where('company_id', $policy->company_id)->where('user_id', $actor->id)->first();
        if ($preferences === null || (int) $preferences->company_id !== (int) $policy->company_id
            || (int) $preferences->user_id !== (int) $actor->id) {
            return false;
        }
        $key = $scope === 'transaction' ? $connection->public_id : $scope.':'.$connection->public_id;
        $entry = $preferences->consents[$key] ?? null;
        if (! is_array($entry) || ! is_string($entry['fingerprint'] ?? null)
            || ! is_string($entry['recorded_at'] ?? null) || $entry['recorded_at'] === '') {
            return false;
        }
        $expected = $this->consentFingerprint($policy, $connection, $scope);
        if (hash_equals($expected, $entry['fingerprint'])) {
            return true;
        }

        return $scope === 'question'
            && ((is_string($entry['compatible_fingerprint'] ?? null) && hash_equals($expected, $entry['compatible_fingerprint'])
                    && is_string($entry['compatible_legacy_fingerprint'] ?? null)
                    && hash_equals($entry['fingerprint'], $entry['compatible_legacy_fingerprint']))
                || hash_equals($this->fingerprint($policy, $connection, 'question', true), $entry['fingerprint']));
    }

    private function authorizeCredential(Company $company, User $actor, string $source, bool $requireOptIn = true): void
    {
        if ($source !== DeepSeekDefaults::CREDENTIAL_SOURCE) {
            throw new AssistantUnavailable('provider_configuration');
        }
        $this->authorizeCapability($company, $actor, 'ai.credentials.manage');
    }

    public function confirmOwner(Company $company, User $actor, #[SensitiveParameter] string $password): void
    {
        $this->authorizeCapability($company, $actor, 'ai.settings.manage');
        $this->requireOwner($company, $actor);
        $this->reauthenticate($actor, $password);
    }

    private function requireOwner(Company $company, User $actor): void
    {
        if (! CompanyUser::where('company_id', $company->id)->where('user_id', $actor->id)
            ->where('status', 'active')->where('is_owner', true)->exists()) {
            throw new AuthorizationException('Only the Company Owner can enable company AI.');
        }
    }

    private function reauthenticate(User $actor, #[SensitiveParameter] string $password): void
    {
        $passwordActor = app(SupportViewContext::class)->sessionActor($actor);
        $fresh = User::whereKey($passwordActor->id)->firstOrFail();
        if (! Hash::check($password, $fresh->password)) {
            throw new AuthorizationException('Fresh password confirmation is required.');
        }
    }

    /** @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function validateSettings(array $settings): array
    {
        $allowed = ['allowed_connections', 'text_connection', 'speech_connection', 'fallback', 'privacy',
            'pricing', 'limits', 'retention_days', 'allowed_personal_routes', 'global_button_enabled', 'allowed_intents', 'questions'];
        if (array_diff(array_keys($settings), $allowed) !== []) {
            throw new AssistantUnavailable('policy_invalid');
        }
        if (($settings['allowed_personal_routes'] ?? []) !== [] || ($settings['speech_connection'] ?? null) !== null
            || ($settings['fallback']['enabled'] ?? false) || ($settings['fallback']['text_connection'] ?? null) !== null
            || ($settings['fallback']['speech_connection'] ?? null) !== null
            || count($settings['allowed_connections'] ?? []) > 1) {
            throw new AssistantUnavailable('policy_invalid');
        }
        $data = Validator::make($settings, [
            'global_button_enabled' => ['sometimes', 'boolean'],
            'allowed_intents' => ['sometimes', 'array', 'list', 'max:2'],
            'allowed_intents.*' => ['string', 'in:sales,purchase', 'distinct'],
            'allowed_connections' => ['present', 'array', 'max:20'], 'allowed_connections.*' => ['uuid'],
            'allowed_personal_routes' => ['sometimes', 'array', 'max:20'],
            'allowed_personal_routes.*' => ['string', 'max:255'],
            'text_connection' => ['nullable', 'uuid'], 'speech_connection' => ['nullable', 'uuid'],
            'fallback' => ['required', 'array:enabled,text_connection,speech_connection'],
            'fallback.enabled' => ['required', 'boolean'],
            'fallback.text_connection' => ['nullable', 'uuid'], 'fallback.speech_connection' => ['nullable', 'uuid'],
            'privacy' => ['required', 'array:operator,retention,policy_url'],
            'privacy.operator' => ['required', 'string', 'max:200'],
            'privacy.retention' => ['required', 'string', 'max:500'],
            'privacy.policy_url' => ['required', 'url:https', 'max:500'],
            'pricing' => ['present', 'array', 'max:20'],
            'limits' => ['required', 'array:request_micros,daily_company_micros,monthly_company_micros,daily_user_micros,monthly_user_micros,daily_company_requests,daily_user_requests'],
            'limits.*' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'retention_days' => ['required', 'integer', 'min:1', 'max:365'],
            'questions' => ['sometimes', 'array'],
        ])->validate();
        // Form inputs may be integer strings; persist the validated limits in the
        // same integer representation required by the fail-closed budget guard.
        foreach ($data['limits'] as $key => $value) {
            $data['limits'][$key] = (int) $value;
        }
        if (isset($settings['questions'])) {
            if (! is_array($settings['questions'])
                || array_diff(array_keys($settings['questions']), ['enabled', 'allowed_reports']) !== []) {
                throw new AssistantUnavailable('policy_invalid');
            }
            if (! is_bool($settings['questions']['enabled'] ?? null)
                || ! is_array($settings['questions']['allowed_reports'] ?? null)
                || ! array_is_list($settings['questions']['allowed_reports'])) {
                throw new AssistantUnavailable('policy_invalid');
            }
            foreach ($settings['questions']['allowed_reports'] as $reportKey) {
                if (! is_string($reportKey) || ! in_array($reportKey, AssistantReportCatalog::KEYS, true)) {
                    throw new AssistantUnavailable('policy_invalid');
                }
            }
            if (count($settings['questions']['allowed_reports']) !== count(array_unique($settings['questions']['allowed_reports']))) {
                throw new AssistantUnavailable('policy_invalid');
            }
            $data['questions'] = [
                'enabled' => (bool) $settings['questions']['enabled'],
                'allowed_reports' => array_values(array_unique($settings['questions']['allowed_reports'])),
            ];
        } else {
            $data['questions'] = [
                'enabled' => false,
                'allowed_reports' => [],
            ];
        }
        $data['global_button_enabled'] = (bool) ($data['global_button_enabled'] ?? true);
        $data['allowed_intents'] = $data['allowed_intents'] ?? ['sales', 'purchase'];
        foreach (['request_micros', 'daily_company_micros', 'monthly_company_micros', 'daily_user_micros', 'monthly_user_micros', 'daily_company_requests', 'daily_user_requests'] as $key) {
            if (! isset($data['limits'][$key])) {
                throw new AssistantUnavailable('policy_invalid');
            }
        }
        foreach ($data['allowed_personal_routes'] ?? [] as $route) {
            $parts = explode('|', $route);
            if (count($parts) !== 4) {
                throw new AssistantUnavailable('provider_configuration');
            }
            app(ProviderCapabilityRegistry::class)->resolve(...$parts);
        }
        foreach ($data['pricing'] as $id => $price) {
            if (! Str::isUuid((string) $id)) {
                $parts = explode('|', (string) $id);
                if (count($parts) !== 4) {
                    throw new AssistantUnavailable('policy_invalid');
                }
                app(ProviderCapabilityRegistry::class)->resolve(...$parts);
            }
            if (! is_array($price)
                || array_diff(array_keys($price), ['reference', 'checked_at', 'input_micros_per_million', 'output_micros_per_million', 'audio_micros_per_minute']) !== []) {
                throw new AssistantUnavailable('policy_invalid');
            }
            Validator::make($price, [
                'reference' => ['required', 'url:https', 'max:255'], 'checked_at' => ['required', 'date_format:Y-m-d'],
                'input_micros_per_million' => ['required', 'integer', 'min:0', 'max:1000000000'],
                'output_micros_per_million' => ['required', 'integer', 'min:0', 'max:1000000000'],
                'audio_micros_per_minute' => ['required', 'integer', 'min:0', 'max:1000000000'],
            ])->validate();
        }

        return $data;
    }
}
