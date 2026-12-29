<?php

namespace App\Livewire\Pages;

use App\Actions\Company\AddCompanyMemberAction;
use App\Actions\Company\ToggleCompanyMemberStatusAction;
use App\Actions\Company\UpdateCompanyCurrenciesAction;
use App\Actions\Company\UpdateCompanyIdentityAction;
use App\Actions\Company\UpdateCompanyLocalizationAction;
use App\Actions\Company\UpdateCompanyMemberRoleAction;
use App\Actions\Company\UpdateCompanySecurityAction;
use App\Actions\Company\UpdateRolePermissionsAction;
use App\Application\AI\AiGovernance;
use App\Application\AI\AssistantUnavailable;
use App\Application\AI\DeepSeekQuickConnect;
use App\Application\AI\Platform\AssistantAccess;
use App\Domain\Accounting\Exceptions\BaseCurrencyLockedException;
use App\Livewire\Concerns\HasTablePageSize;
use App\Models\AiCompanyPolicy;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\PostingBatch;
use App\Models\User;
use App\Services\Tenancy\CompanyRoleService;
use App\Support\Settings\SettingsLabels;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use SensitiveParameter;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

#[Layout('layouts.app')]
class SettingsIndex extends Component
{
    use HasTablePageSize;
    use WithPagination;

    private const TEAM_ROLES = ['Administrator', 'Manager', 'Sales', 'Purchasing', 'Warehouse', 'Cashier', 'Viewer'];

    #[Locked]
    public ?int $settingsCompanyId = null;

    #[Locked]
    public int $aiPolicyRevision = 0;

    public string $auditFrom = '';

    public string $auditUntil = '';

    public string $auditGroup = '';

    public string $auditEvent = '';

    public const VALID_SECTIONS = [
        'identity',
        'localization',
        'currencies',
        'security',
        'users',
        'members',
        'roles',
        'audit',
        'ai',
        'data',
        'documents',
        'taxes',
        'catalogs',
        'profile',
        'overview',
    ];

    #[Url(as: 'section')]
    public string $activeSection = 'identity';

    // Search query on overview
    public string $search = '';

    // Feedback messages
    public ?string $successMessage = null;

    public ?string $errorMessage = null;

    // Company Identity
    public string $name_ar = '';

    public string $name_en = '';

    public string $legal_name_ar = '';

    public string $legal_name_en = '';

    public string $registration_number = '';

    public string $tax_number = '';

    public string $phone = '';

    public string $whatsapp = '';

    public string $email = '';

    public string $website = '';

    public string $address_ar = '';

    public string $address_en = '';

    // Localization
    public string $default_locale = 'ar';

    public string $timezone = 'Asia/Hebron';

    public bool $english_enabled = true;

    // Currencies
    public string $base_currency = 'ILS';

    /** @var array<string, bool> */
    public array $currencies_enabled = [
        'ILS' => true,
        'USD' => true,
        'JOD' => true,
    ];

    // Security Settings
    public bool $require_2fa_for_owner = true;

    public bool $require_2fa_for_admin = false;

    public ?int $public_share_default_expiry_days = 30;

    // User Administration
    public string $new_user_name = '';

    public string $new_user_email = '';

    public string $new_user_password = '';

    public string $new_user_role = 'Viewer';

    public string $new_user_locale = 'ar';

    // Role Permissions Editor
    public ?string $selectedRoleName = null;

    /** @var array<string, bool> */
    public array $rolePermissions = [];

    private function verifiedCompany(CompanyContext $context): Company
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        abort_unless($context->hasCompany(), 403);
        abort_if($this->settingsCompanyId !== null && $this->settingsCompanyId !== $context->companyId(), 403);
        $company = Company::query()->findOrFail($context->companyId());
        $context->setCompany($company, $user);
        $this->authorize('view', $company);

        return $company;
    }

    public function hydrate(): void
    {
        $context = app(CompanyContext::class);
        abort_if($this->settingsCompanyId !== null && ! $context->hasCompany(), 403);
        if ($context->hasCompany()) {
            $this->verifiedCompany($context);
        }
    }

    public function applyAuditFilters(CompanyContext $context): void
    {
        $this->verifiedCompany($context);
        abort_unless(auth()->user()?->can('audit.events.view'), 403);
        $this->validateAuditFilters();
        $this->resetPage('auditPage');
    }

    public function clearAuditFilters(CompanyContext $context): void
    {
        $this->verifiedCompany($context);
        abort_unless(auth()->user()?->can('audit.events.view'), 403);
        $fields = ['auditFrom', 'auditUntil', 'auditGroup', 'auditEvent'];
        $this->reset($fields);
        $this->resetValidation($fields);
        $this->resetPage('auditPage');
    }

    private function validateAuditFilters(): void
    {
        $this->validate([
            'auditFrom' => ['nullable', 'date_format:Y-m-d'],
            'auditGroup' => ['nullable', 'string', Rule::in(array_keys(trans('audit.groups')))],
            'auditUntil' => ['nullable', 'date_format:Y-m-d', ...($this->auditFrom !== '' ? ['after_or_equal:auditFrom'] : [])],
            'auditEvent' => ['nullable', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_.-]*$/'],
        ]);
    }

    public function prepareCompanyDataDownload(CompanyContext $context): void
    {
        $company = $this->verifiedCompany($context);
        abort_unless(CompanyUser::query()->where('company_id', $company->id)
            ->where('user_id', auth()->id())->where('status', 'active')->where('is_owner', true)->exists(), 403);
        $this->ensurePasswordIsConfirmed('data');
    }

    protected function resetMessages(): void
    {
        $this->errorMessage = null;
        $this->successMessage = null;
    }

    /** @param  'data'|'security'|'users'  $returnSection */
    protected function ensurePasswordIsConfirmed(string $returnSection): bool
    {
        $confirmedAt = (int) session('auth.password_confirmed_at', 0);
        $timeout = (int) config('auth.password_timeout', 10800);

        if ($confirmedAt <= 0 || (time() - $confirmedAt) >= $timeout) {
            session()->put('url.intended', route('settings.index', ['section' => $returnSection]));
            $this->errorMessage = __('settings.password_confirmation_required');
            $this->redirect(route('password.confirm'));

            return false;
        }

        return true;
    }

    public function mount(CompanyContext $context): void
    {
        if (! $context->hasCompany()) {
            return;
        }

        $company = $this->verifiedCompany($context);

        // Enforce settings read permission
        $this->authorize('view', $company);
        $this->settingsCompanyId = (int) $company->id;
        $this->loadBusinessSettings($company);

        if ($this->activeSection === 'taxes') {
            $this->redirect(route('settings.taxes'));

            return;
        }

        if ($this->activeSection === 'catalogs') {
            $this->redirect(route('catalogs.index'));

            return;
        }

        if ($this->activeSection === 'profile') {
            $this->redirect(route('profile'));

            return;
        }

        if ($this->activeSection === 'overview' || ! in_array($this->activeSection, self::VALID_SECTIONS, true)) {
            $this->activeSection = 'identity';
        }
        $this->setSection($this->activeSection, $context);
    }

    private function loadBusinessSettings(Company $company): void
    {
        // Identity
        $this->name_ar = (string) $company->name_ar;
        $this->name_en = (string) ($company->name_en ?? '');
        $this->legal_name_ar = (string) ($company->legal_name_ar ?? '');
        $this->legal_name_en = (string) ($company->legal_name_en ?? '');
        $this->registration_number = (string) ($company->registration_number ?? '');
        $this->tax_number = (string) ($company->tax_number ?? '');
        $this->phone = (string) ($company->phone ?? '');
        $this->whatsapp = (string) ($company->whatsapp ?? '');
        $this->email = (string) ($company->email ?? '');
        $this->website = (string) ($company->website ?? '');
        $this->address_ar = (string) ($company->address_ar ?? '');
        $this->address_en = (string) ($company->address_en ?? '');

        // Localization
        $this->default_locale = (string) $company->default_locale;
        $this->timezone = (string) $company->timezone;
        $this->english_enabled = $company->isLanguageEnabled('en');

        // Currencies
        $this->base_currency = (string) $company->base_currency_code;
        $companyCurrencies = $company->companyCurrencies;
        foreach ($companyCurrencies as $cc) {
            $this->currencies_enabled[$cc->currency_code] = (bool) $cc->enabled;
        }

        // Security
        $security = $company->securitySettings;
        if ($security) {
            $this->require_2fa_for_owner = (bool) $security->require_2fa_for_owner;
            $this->require_2fa_for_admin = (bool) $security->require_2fa_for_admin;
            $this->public_share_default_expiry_days = $security->public_share_default_expiry_days;
        }
    }

    public function updatingActiveSection(string $value): void
    {
        $context = app(CompanyContext::class);
        if ($context->hasCompany()) {
            $this->setSection($value, $context);
        }
    }

    public function setSection(string $section, CompanyContext $context): void
    {
        if ($section === 'taxes') {
            $this->redirect(route('settings.taxes'));

            return;
        }

        if ($section === 'catalogs') {
            $this->redirect(route('catalogs.index'));

            return;
        }

        if ($section === 'profile') {
            $this->redirect(route('profile'));

            return;
        }

        if ($section === 'overview') {
            $section = 'identity';
        }

        $company = $this->verifiedCompany($context);

        // Authorize per-section read
        /** @var User $user */
        $user = auth()->user();

        match ($section) {
            'overview', 'identity', 'localization', 'currencies', 'security' => $this->authorize('view', $company),
            'users', 'members' => $user->hasAnyPermission(['settings.users.view', 'settings.users.manage'])
                ? true
                : throw new AuthorizationException('Unauthorized to view users.'),
            'roles' => $user->hasAnyPermission(['settings.roles.view', 'settings.roles.manage'])
                ? true
                : throw new AuthorizationException('Unauthorized to view roles.'),
            'audit' => $user->hasPermissionTo('audit.events.view')
                ? true
                : throw new AuthorizationException('Unauthorized to view audit log.'),
            'ai' => $user->hasPermissionTo('ai.settings.manage')
                ? true
                : throw new AuthorizationException('Unauthorized to view AI settings.'),
            'data' => CompanyUser::query()->where('company_id', $company->id)
                ->where('user_id', $user->id)->where('status', 'active')->where('is_owner', true)->exists()
                ? true
                : throw new AuthorizationException('Unauthorized to view company data export.'),
            'documents' => ($user->hasPermissionTo('settings.company.view') && $user->hasPermissionTo('settings.documents.manage'))
                ? true
                : throw new AuthorizationException('Unauthorized to view document settings.'),
            default => throw new AuthorizationException('Invalid settings section.'),
        };

        $this->activeSection = ($section === 'members') ? 'users' : $section;
        $this->resetMessages();

        if ($section === 'roles' && empty($this->selectedRoleName)) {
            $this->selectRole('Administrator', $context);
        }
    }

    public function selectRole(string $roleName, CompanyContext $context): void
    {
        $this->verifiedCompany($context);
        /** @var User $user */
        $user = auth()->user();
        if (! $user->hasAnyPermission(['settings.roles.view', 'settings.roles.manage'])) {
            throw new AuthorizationException('Unauthorized to view role details.');
        }

        $companyId = $context->companyId();
        setPermissionsTeamId($companyId);
        app(PermissionRegistrar::class)->setPermissionsTeamId($companyId);

        $role = Role::where('company_id', $companyId)->where('name', $roleName)->first();
        if (! $role) {
            $this->rolePermissions = [];

            return;
        }

        $this->selectedRoleName = $roleName;
        $this->rolePermissions = [];
        foreach ($role->permissions as $perm) {
            $this->rolePermissions[$perm->name] = true;
        }
    }

    public function saveIdentity(CompanyContext $context, UpdateCompanyIdentityAction $action): void
    {
        $company = $this->verifiedCompany($context);
        $this->authorize('update', $company);

        $validated = $this->validate([
            'name_ar' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'legal_name_ar' => ['nullable', 'string', 'max:255'],
            'legal_name_en' => ['nullable', 'string', 'max:255'],
            'registration_number' => ['nullable', 'string', 'max:128'],
            'tax_number' => ['nullable', 'string', 'max:128'],
            'phone' => ['nullable', 'string', 'max:64'],
            'whatsapp' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'website' => ['nullable', 'string', 'url', 'max:255'],
            'address_ar' => ['nullable', 'string'],
            'address_en' => ['nullable', 'string'],
        ]);

        /** @var User $actor */
        $actor = auth()->user();
        $action->execute($company, $validated, $actor);

        $this->successMessage = __('settings.identity_saved_success') ?: 'Company details saved successfully.';
    }

    public function updatedEnglishEnabled(bool $value): void
    {
        if (! $value && $this->default_locale === 'en') {
            $this->default_locale = 'ar';
        }
    }

    public function saveLocalization(CompanyContext $context, UpdateCompanyLocalizationAction $action): void
    {
        $company = $this->verifiedCompany($context);
        $this->authorize('update', $company);

        $validated = $this->validate([
            'default_locale' => ['required', 'string', Rule::in(['ar', 'en'])],
            'timezone' => ['required', 'string', 'timezone'],
            'english_enabled' => ['required', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = auth()->user();
        $action->execute(
            $company,
            $validated['default_locale'],
            $validated['timezone'],
            (bool) $this->english_enabled,
            $actor
        );

        if (! $this->english_enabled) {
            $this->default_locale = 'ar';
        }

        $this->successMessage = __('settings.localization_saved_success') ?: 'Localization settings saved.';
    }

    public function saveCurrencies(CompanyContext $context, UpdateCompanyCurrenciesAction $action): void
    {
        $company = $this->verifiedCompany($context);
        $this->authorize('update', $company);

        $this->validate([
            'base_currency' => ['required', 'string', Rule::in(['ILS', 'USD', 'JOD'])],
        ]);

        /** @var User $actor */
        $actor = auth()->user();

        try {
            $action->execute($company, $this->base_currency, $this->currencies_enabled, $actor);
            $this->currencies_enabled[$this->base_currency] = true;
            $this->successMessage = __('settings.currencies_saved_success') ?: 'Currency settings saved.';
            $this->errorMessage = null;
        } catch (BaseCurrencyLockedException $e) {
            $this->errorMessage = __('settings.base_currency_locked_notice') ?: $e->getMessage();
            $this->base_currency = $company->fresh()->base_currency_code;
        }
    }

    public function saveSecurity(CompanyContext $context, UpdateCompanySecurityAction $action): void
    {
        $company = $this->verifiedCompany($context);
        $this->authorize('update', $company);

        if (! $this->ensurePasswordIsConfirmed('security')) {
            return;
        }

        $validated = $this->validate([
            'public_share_default_expiry_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        /** @var User $actor */
        $actor = auth()->user();
        $action->execute($company, $validated, $actor);

        $this->successMessage = __('settings.security_saved_success') ?: 'Security settings saved.';
    }

    /** @return array<string, array{label: string, disabled: bool}> */
    private function teamRoleOptions(int $companyId, bool $isCompanyOwner): array
    {
        // Mirror ProtectedDocumentDelegation's grant check in one query. The actions recheck under lock.
        $roles = Role::query()->where('company_id', $companyId)->whereIn('name', self::TEAM_ROLES)
            ->select('name')->withExists([
                'permissions as has_protected_grants' => fn ($query) => $query->whereIn('name', CompanyRoleService::PROTECTED_PERMISSIONS),
            ])->get()->keyBy('name');

        $options = [];
        foreach (self::TEAM_ROLES as $name) {
            $role = $roles->get($name);
            if (! $role) {
                continue;
            }
            $disabled = ! $isCompanyOwner && $role->getAttribute('has_protected_grants');
            $label = SettingsLabels::role($name);
            $options[$name] = [
                'label' => $disabled ? __('settings.role_owner_only', ['role' => $label]) : $label,
                'disabled' => $disabled,
            ];
        }

        return $options;
    }

    public function createUser(CompanyContext $context, AddCompanyMemberAction $action): void
    {
        $this->authorize('create', CompanyUser::class);
        $company = $this->verifiedCompany($context);
        $this->resetMessages();

        $validated = $this->validate([
            'new_user_name' => ['required', 'string', 'max:255'],
            'new_user_email' => ['required', 'string', 'email', 'max:255'],
            'new_user_password' => ['required', 'string', 'min:8'],
            'new_user_role' => ['required', 'string', Rule::in(self::TEAM_ROLES)],
            'new_user_locale' => ['required', 'string', Rule::in(['ar', 'en'])],
        ]);

        /** @var User $actor */
        $actor = auth()->user();

        try {
            $action->execute(
                $company,
                [
                    'name' => $validated['new_user_name'],
                    'email' => $validated['new_user_email'],
                    'password' => $validated['new_user_password'],
                    'locale' => $validated['new_user_locale'],
                ],
                $validated['new_user_role'],
                $actor
            );

            // Reset form
            $this->new_user_name = '';
            $this->new_user_email = '';
            $this->new_user_password = '';
            $this->new_user_role = 'Viewer';

            $this->successMessage = __('settings.user_added_success') ?: 'User successfully added to company.';
        } catch (AuthorizationException|ModelNotFoundException) {
            $this->errorMessage = __('settings.role_assignment_denied');
            $this->addError('new_user_role', $this->errorMessage);
        } catch (\Exception $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    public function toggleUserStatus(int $membershipId, CompanyContext $context, ToggleCompanyMemberStatusAction $action): void
    {
        $company = $this->verifiedCompany($context);

        /** @var CompanyUser|null $membership */
        $membership = CompanyUser::with('user')
            ->where('company_id', $company->id)
            ->where('id', $membershipId)
            ->first();

        if (! $membership) {
            return;
        }

        $this->authorize('update', $membership);
        $this->resetMessages();

        // Destructive account deactivation (or modifying an Owner) requires recent password confirmation
        if ($membership->status === 'active' || $membership->is_owner) {
            if (! $this->ensurePasswordIsConfirmed('users')) {
                return;
            }
        }

        /** @var User $actor */
        $actor = auth()->user();

        try {
            $updated = $action->execute($company, $membership, $actor);
            $this->successMessage = __('settings.user_status_updated', ['status' => $updated->status])
                ?: "User status updated to {$updated->status}.";
        } catch (\Exception $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    public function updateUserRole(int $membershipId, string $newRoleName, CompanyContext $context, UpdateCompanyMemberRoleAction $action): void
    {
        $company = $this->verifiedCompany($context);

        /** @var CompanyUser|null $membership */
        $membership = CompanyUser::with('user')
            ->where('company_id', $company->id)
            ->where('id', $membershipId)
            ->first();

        if (! $membership) {
            return;
        }

        $this->authorize('update', $membership);
        $this->resetMessages();
        $this->resetValidation('memberRole.'.$membershipId);

        /** @var User $actor */
        $actor = auth()->user();

        // Non-owner cannot alter owner status
        $actorMembership = CompanyUser::where('company_id', $company->id)
            ->where('user_id', $actor->id)
            ->where('status', 'active')
            ->first();

        if (($membership->is_owner || $newRoleName === 'Owner') && (! $actorMembership || ! $actorMembership->is_owner)) {
            $this->errorMessage = 'Only an existing company owner can assign the Owner role.';

            return;
        }

        // Changing a membership to or from Owner requires recent password confirmation
        if ($membership->is_owner || $newRoleName === 'Owner') {
            if (! $this->ensurePasswordIsConfirmed('users')) {
                return;
            }
        }

        try {
            $action->execute($company, $membership, $newRoleName, $actor);
            $this->successMessage = __('settings.user_role_updated', ['role' => SettingsLabels::role($newRoleName)])
                ?: "Role updated to {$newRoleName}.";
        } catch (AuthorizationException|ModelNotFoundException) {
            $this->errorMessage = __('settings.role_assignment_denied');
            $this->addError('memberRole.'.$membershipId, $this->errorMessage);
        } catch (\Exception $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    public function toggleRolePermission(string $permissionName, CompanyContext $context, UpdateRolePermissionsAction $action): void
    {
        if (! $this->selectedRoleName) {
            return;
        }

        $company = $this->verifiedCompany($context);
        setPermissionsTeamId($company->id);
        app(PermissionRegistrar::class)->setPermissionsTeamId($company->id);

        /** @var Role|null $role */
        $role = Role::where('company_id', $company->id)->where('name', $this->selectedRoleName)->first();
        if (! $role) {
            return;
        }

        $this->authorize('update', $role);
        $this->resetMessages();

        $currentState = (bool) ($this->rolePermissions[$permissionName] ?? false);
        $newState = ! $currentState;

        /** @var User $actor */
        $actor = auth()->user();

        try {
            $action->execute($company, $role, $permissionName, $newState, $actor);
            $this->rolePermissions[$permissionName] = $newState;
            $this->successMessage = __('settings.role_permission_updated', ['permission' => SettingsLabels::permission($permissionName)]);
        } catch (\Exception $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    public function disableCompanyAi(#[SensitiveParameter] string $password = ''): void
    {
        $context = app(CompanyContext::class);
        $company = $this->verifiedCompany($context);
        $actor = auth()->user();
        abort_unless($actor instanceof User && app(DeepSeekQuickConnect::class)->isOwner($company, $actor), 403);
        $policy = AiCompanyPolicy::where('company_id', $company->id)->first();
        if ($policy === null) {
            $this->errorMessage = __('assistant_policy.setup_first');

            return;
        }
        try {
            app(DeepSeekQuickConnect::class)->disableCompany($company, $actor, $password, $this->aiPolicyRevision);
            $this->resetMessages();
            session()->flash('ai_switch_success', __('ai_product.disabled_done'));
            $this->redirect($this->activeSection === 'ai'
                ? route('settings.index', ['section' => 'ai'])
                : route('settings.index'));
        } catch (AssistantUnavailable $e) {
            $this->resetMessages();
            $this->errorMessage = __('ai_product.result_'.$e->diagnosticReason());
        } catch (AuthorizationException) {
            $this->resetMessages();
            $this->errorMessage = __('settings.owner_password_invalid') ?: 'Invalid password.';
        }
    }

    public function enableCompanyAi(#[SensitiveParameter] string $password = ''): void
    {
        $context = app(CompanyContext::class);
        $company = $this->verifiedCompany($context);
        $actor = auth()->user();
        abort_unless($actor instanceof User && app(DeepSeekQuickConnect::class)->isOwner($company, $actor), 403);
        $policy = AiCompanyPolicy::where('company_id', $company->id)->first();
        if ($policy === null) {
            $this->redirect(route('settings.index', ['section' => 'ai']));

            return;
        }
        if (app(DeepSeekQuickConnect::class)->needsTransition($company)) {
            $this->redirect(route('settings.index', ['section' => 'ai']));

            return;
        }
        try {
            app(DeepSeekQuickConnect::class)->enableCompany($company, $actor, $password, $this->aiPolicyRevision);
            $this->resetMessages();
            session()->flash('ai_switch_success', __('ai_product.enabled_done'));
            $this->redirect($this->activeSection === 'ai'
                ? route('settings.index', ['section' => 'ai'])
                : route('settings.index'));
        } catch (AssistantUnavailable $e) {
            $this->resetMessages();
            $this->errorMessage = __('ai_product.result_'.$e->diagnosticReason());
        } catch (AuthorizationException) {
            $this->resetMessages();
            $this->errorMessage = __('settings.owner_password_invalid') ?: 'Invalid password.';
        }
    }

    public function render(): View
    {
        $context = app(CompanyContext::class);
        $hasCompany = $context->hasCompany();
        abort_if($this->settingsCompanyId !== null && ! $hasCompany, 403);
        $company = $hasCompany ? $this->verifiedCompany($context) : null;

        $memberships = collect();
        $teamRoles = [];
        $roles = collect();
        $auditEvents = collect();
        $allPermissions = collect();
        $canUpdateRole = false;
        $memberCount = $roleCount = 0;
        $aiStatus = 'globally_disabled';
        $this->aiPolicyRevision = 0;
        $aiNeedsTransition = false;
        $canManageAi = false;

        $isCompanyOwner = false;

        if ($hasCompany && $company && auth()->check()) {
            /** @var User $user */
            $user = auth()->user();
            $isCompanyOwner = CompanyUser::query()->where('company_id', $company->id)
                ->where('user_id', $user->id)->where('status', 'active')->where('is_owner', true)->exists();

            $canManageAi = $user->can('ai.settings.manage');
            $isGloballyDisabled = in_array((string) $company->id, config('ai_assistant.disabled_company_ids', []), true)
                || (! AiGovernance::legacyEnabled() && ! app(AssistantAccess::class)->fundedForSettings($company, $user));
            if ($isGloballyDisabled) {
                $aiStatus = 'globally_disabled';
            } else {
                $policy = AiCompanyPolicy::where('company_id', $company->id)->first();
                if ($policy === null) {
                    $aiStatus = 'not_configured';
                } elseif (! $policy->enabled) {
                    $aiStatus = 'disabled';
                    $this->aiPolicyRevision = (int) $policy->revision;
                    $aiNeedsTransition = app(DeepSeekQuickConnect::class)->needsTransition($company);
                } else {
                    $aiStatus = 'enabled';
                    $this->aiPolicyRevision = (int) $policy->revision;
                }
            }

            // Public Livewire state is not section authorization.
            if ($this->activeSection === 'audit') {
                abort_unless($user->can('audit.events.view'), 403);
            }
            if ($this->activeSection === 'roles') {
                abort_unless($user->hasAnyPermission(['settings.roles.view', 'settings.roles.manage']), 403);
            }
            if ($this->activeSection === 'users') {
                abort_unless($user->hasAnyPermission(['settings.users.view', 'settings.users.manage']), 403);
            }
            if ($this->activeSection === 'data') {
                abort_unless($isCompanyOwner, 403);
            }

            // Guard member list serialization
            if ($user->hasAnyPermission(['settings.users.view', 'settings.users.manage'])) {
                if ($this->activeSection === 'overview') {
                    $memberCount = CompanyUser::where('company_id', $company->id)->count();
                }
                if ($this->activeSection === 'users') {
                    $memberships = CompanyUser::with('user.roles')
                        ->where('company_id', $company->id)
                        ->orderBy('is_owner', 'desc')
                        ->get();
                    if ($user->can('settings.users.manage')) {
                        $teamRoles = $this->teamRoleOptions($company->id, $isCompanyOwner);
                    }
                }
            }

            // Guard roles & permissions serialization
            if ($user->hasAnyPermission(['settings.roles.view', 'settings.roles.manage'])) {
                setPermissionsTeamId($company->id);
                app(PermissionRegistrar::class)->setPermissionsTeamId($company->id);

                if ($this->activeSection === 'overview') {
                    $roleCount = Role::where('company_id', $company->id)->count();
                }
                if ($this->activeSection === 'roles') {
                    $roles = Role::where('company_id', $company->id)->get();
                    $selectedRole = $roles->firstWhere('name', $this->selectedRoleName);
                    $canUpdateRole = $selectedRole !== null && $user->can('update', $selectedRole);
                    $allPermissions = Permission::where('guard_name', 'web')->whereIn('name', CompanyRoleService::allPermissions())
                        ->orderBy('name')->get();
                }
            }

            // Guard audit event serialization
            if (in_array($this->activeSection, ['overview', 'audit'], true) && $user->hasPermissionTo('audit.events.view')) {
                $auditQuery = AuditEvent::query()
                    ->select(['id', 'company_id', 'actor_user_id', 'event_key', 'summary', 'created_at'])
                    ->with('actor:id,name')
                    ->where('company_id', $company->id)
                    ->orderByDesc('created_at')->orderByDesc('id');
                if ($this->activeSection === 'audit') {
                    try {
                        $this->validateAuditFilters();
                        $filtersValid = true;
                    } catch (ValidationException $exception) {
                        $this->setErrorBag($exception->validator->errors());
                        $filtersValid = false;
                    }
                    if ($filtersValid) {
                        if ($this->auditFrom !== '') {
                            $from = CarbonImmutable::parse($this->auditFrom, $company->timezone)->startOfDay();
                            $auditQuery->where('created_at', '>=', $from->utc());
                        }
                        if ($this->auditUntil !== '') {
                            $until = CarbonImmutable::parse($this->auditUntil, $company->timezone)->addDay()->startOfDay();
                            $auditQuery->where('created_at', '<', $until->utc());
                        }
                        foreach ([$this->auditGroup === '' ? '' : $this->auditGroup.'.', $this->auditEvent] as $prefix) {
                            if ($prefix !== '') {
                                $auditQuery->where('event_key', 'like', str_replace('_', '\\_', $prefix).'%');
                            }
                        }
                    } else {
                        $auditQuery->whereRaw('1 = 0');
                    }
                    $auditEvents = $auditQuery->simplePaginate($this->tablePageSize(), ['*'], 'auditPage', max(1, min(10000, $this->getPage('auditPage'))));
                } else {
                    $auditEvents = $auditQuery->limit(4)->get();
                }
            }
        }

        $canEditBusiness = false;
        if ($company !== null && in_array($this->activeSection, ['identity', 'localization', 'currencies', 'security'], true)) {
            $canEditBusiness = auth()->user()->can('update', $company);
            if (! $canEditBusiness) {
                // A Livewire draft may predate revocation. Display only the verified company's saved values.
                $this->reset('currencies_enabled', 'require_2fa_for_owner', 'require_2fa_for_admin', 'public_share_default_expiry_days');
                $this->loadBusinessSettings($company);
            }
        }

        $isBaseCurrencyLocked = false;
        if ($hasCompany && $company && $this->activeSection === 'currencies') {
            $isBaseCurrencyLocked = PostingBatch::where('company_id', $company->id)->exists();
        }

        return view('livewire.pages.settings-index', [
            'isCompanyOwner' => $isCompanyOwner,
            'canEditBusiness' => $canEditBusiness,
            'teamRoles' => $teamRoles,
            'personalTwoFactorEnabled' => auth()->user()->two_factor_secret !== null && auth()->user()->two_factor_confirmed_at !== null,
            'passwordConfirmed' => (int) session('auth.password_confirmed_at', 0) > time() - (int) config('auth.password_timeout', 10800),
            'hasCompany' => $hasCompany,
            'company' => $company,
            'memberCount' => $memberCount,
            'roleCount' => $roleCount,
            'memberships' => $memberships,
            'roles' => $roles,
            'allPermissions' => $allPermissions,
            'canUpdateRole' => $canUpdateRole,
            'auditEvents' => $auditEvents,
            'isBaseCurrencyLocked' => $isBaseCurrencyLocked,
            'aiStatus' => $aiStatus,
            'aiPolicyRevision' => $this->aiPolicyRevision,
            'aiNeedsTransition' => $aiNeedsTransition,
            'canManageAi' => $canManageAi,
        ]);
    }
}
