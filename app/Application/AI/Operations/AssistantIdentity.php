<?php

declare(strict_types=1);

namespace App\Application\AI\Operations;

use App\Application\AI\Messaging\SenderAuthority;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Platform\SupportViewContext;
use App\Application\Reporting\Security\ReportingGuard;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\MobileAccessToken;
use App\Models\MobileDevice;
use App\Models\User;
use App\Services\Security\CommandSessionGuard;
use App\Support\Mobile\Receipt\NativeOnlineCashFinancialExecutionAdapter;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

final readonly class AssistantIdentity
{
    private const VIEW = ['sales.invoice.view', 'money.receipt.view'];

    private const SALE = [...self::VIEW, 'ai.sales.use', 'sales.invoice.create', 'sales.invoice.post', 'money.receipt.create', 'money.receipt.allocate'];

    private function __construct(
        public Company $company,
        public User $actor,
        public string $channel,
        public string $binding,
        public ?MobileAccessToken $token = null,
        public ?MobileDevice $device = null,
    ) {}

    public static function http(Request $request): self
    {
        $company = app(CompanyContext::class)->company();
        $actor = $request->user();
        if (! $actor instanceof User || app(SupportViewContext::class)->active()) {
            throw AssistantFault::denied();
        }
        if ($request->is('api/mobile/assistant/*')) {
            $token = $request->attributes->get('mobile_token');
            $device = $request->attributes->get('mobile_device');
            if (! $token instanceof MobileAccessToken || ! $device instanceof MobileDevice || $request->route('companyId') !== $company->public_id) {
                throw AssistantFault::denied();
            }

            return new self($company, $actor, 'native', hash('sha256', $device->device_id.'|'.$token->id.'|'.$token->password_epoch), $token, $device);
        }

        return new self($company, $actor, 'web', hash('sha256', implode('|', [$request->session()->getId(),
            $request->session()->get('phase11_session_started_at'), $request->session()->get('assistant_company_generation')])));
    }

    public function workspace(): string
    {
        return match ($this->channel) {
            'native' => hash('sha256', 'device|'.$this->device?->id.'|'.$this->device?->device_id),
            'web' => hash('sha256', 'web|'.$this->company->id.'|'.$this->actor->id),
            default => $this->binding,
        };
    }

    public static function sender(Company $company, User $actor, string $binding): self
    {
        app(SenderAuthority::class)->requireCurrent($company, $actor, $binding);

        return new self($company, $actor, 'messaging', $binding);
    }

    /** Read-only revalidation of a reserved message. Never use this to admit new work.
     * @return array{self,list<string>} */
    public static function lockedDelivery(Company $company, User $actor, string $binding, bool $requirePrivate): array
    {
        if (! DB::transactionLevel()) {
            throw AssistantFault::denied();
        }
        $company = Company::whereKey($company->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
        CompanyUser::where('company_id', $company->id)->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
        $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        $who = new self($company, $actor, 'messaging', $binding);
        $who->lockAssignments();
        app(SenderAuthority::class)->lockDeliveryLink($company, $actor, $binding, $requirePrivate);
        $permissions = app(ReportingGuard::class)->readPermissions($who->company, $who->actor, 'ai.assistant.use');

        return [$who, $permissions];
    }

    /** @return array{company_id:int,actor_id:int} */
    public function ids(): array
    {
        return ['company_id' => $this->company->id, 'actor_id' => $this->actor->id];
    }

    /** @return array<string,mixed> */
    public function labels(): array
    {
        return ['company' => SaleCandidates::named($this->company, app()->getLocale()),
            'actor' => ['id' => $this->actor->public_id, 'label' => SaleCandidates::label($this->actor->name)]];
    }

    /** Lock in the same order as ordinary financial commands. Discard and lookup still require current identity.
     * @return list<string>
     */
    public function lock(bool $work): array
    {
        if (! DB::transactionLevel() || app(SupportViewContext::class)->active()
            || ! Company::whereKey($this->company->id)->where('status', 'active')->lockForUpdate()->first()
            || ! CompanyUser::where('company_id', $this->company->id)->where('user_id', $this->actor->id)->where('status', 'active')->lockForUpdate()->first()) {
            throw AssistantFault::denied();
        }
        if ($this->channel === 'web') {
            app(CommandSessionGuard::class)->authorize($this->actor);
            // A concurrent switch may have completed while we waited for the database session lock.
            $session = clone request()->session();
            $session->flush();
            $session->start();
            if ((int) $session->get('active_company_id') !== (int) $this->company->id
                || $session->get('assistant_company_generation') !== session('assistant_company_generation')) {
                throw AssistantFault::denied();
            }
        } elseif ($this->channel === 'native') {
            $this->checkDevice();
        } else {
            app(SenderAuthority::class)->requireCurrent($this->company, $this->actor, $this->binding, true);
        }
        $this->lockAssignments();
        $permissions = app(ReportingGuard::class)->readPermissions($this->company, $this->actor, $work ? 'ai.assistant.use' : []);
        if ($work) {
            app(AssistantAccess::class)->requireAvailable($this->company, $this->actor, $this->channel, true);
        }

        return $permissions;
    }

    private function checkDevice(): void
    {
        $user = User::whereKey($this->actor->id)->lockForUpdate()->first();
        $device = MobileDevice::whereKey($this->device?->id)->lockForUpdate()->first();
        $token = MobileAccessToken::whereKey($this->token?->id)->lockForUpdate()->first();
        if (! $user || ! $device || ! $token || $device->isRevoked() || ! $token->isValid() ||
            $token->device_id !== $device->device_id || $token->user_id !== $user->id || $device->user_id !== $user->id ||
            ($token->company_id !== null && $token->company_id !== $this->company->id)
            || ! hash_equals($token->password_epoch, $user->mobilePasswordEpoch())
            || ! hash_equals($token->token_hash, (string) $this->token?->token_hash)) {
            throw AssistantFault::denied();
        }
    }

    private function lockAssignments(): void
    {
        $scope = ['model_type' => $this->actor->getMorphClass(), 'model_id' => $this->actor->id, 'company_id' => $this->company->id];
        $roles = DB::table('model_has_roles')->where($scope)->orderBy('role_id')->lockForUpdate()->pluck('role_id');
        DB::table('model_has_permissions')->where($scope)->orderBy('permission_id')->lockForUpdate()->get();
        DB::table('roles')->whereIn('id', $roles)->orderBy('id')->lockForUpdate()->get();
        DB::table('role_has_permissions')->whereIn('role_id', $roles)->orderBy('role_id')->orderBy('permission_id')->lockForUpdate()->get();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** @param list<string> $permissions */
    public function maySell(array $permissions): bool
    {
        return config('assistant_platform.workflows_enabled') === true
            && ! array_diff(self::SALE, $permissions) && $this->company->base_currency_code === 'ILS'
            && ($this->channel !== 'native' || (config('mobile.v2_cash_slice_enabled') === true && config('mobile.merchant_api_enabled') === true));
    }

    /** @param list<string> $permissions */
    public function requireSale(array $permissions, bool $viewOnly = false): void
    {
        if ($viewOnly ? array_diff(self::VIEW, $permissions) : ! $this->maySell($permissions)) {
            throw AssistantFault::denied();
        }
        if ($this->device) {
            app(NativeOnlineCashFinancialExecutionAdapter::class)->authorize($this->company, $this->actor, $this->device,
                $viewOnly ? 'lookup' : 'execute', ['payment' => ['settlement_mode' => 'partial']]);
        }
    }

    /** @param list<string> $permissions */
    public function authority(array $permissions): string
    {
        // The dashboard revision tracks concurrent edits across all shops. A sale depends
        // on global service policy and its own shop only, never other shops' coverage.
        $service = DB::table('assistant_platform')->where('id', 1)->lockForUpdate()
            ->first(['authority_revision', 'source', 'ceiling', 'buffer', 'enabled']);
        $shop = DB::table('assistant_entitlements')->where('company_id', $this->company->id)->lockForUpdate()
            ->first(['authority_revision', 'paid', 'starts_on', 'ends_on', 'ceiling']);

        $policy = DB::table('ai_company_policies')->where('company_id', $this->company->id)->lockForUpdate()
            ->first(['id', 'revision', 'enabled']);

        return hash('sha256', json_encode([$this->ids(), $this->channel, $this->binding, $permissions, $service, $shop, $policy], JSON_THROW_ON_ERROR));
    }
}
