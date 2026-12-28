<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Purchasing;

use App\Livewire\Concerns\HandlesBilingualPartyName;
use App\Livewire\Pages\Purchasing\Concerns\AuthorizesPurchasingPages;
use App\Models\Vendor;
use App\Services\Purchasing\VendorCatalogService;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class VendorForm extends Component
{
    use AuthorizesPurchasingPages;
    use HandlesBilingualPartyName;

    #[Locked]
    public ?int $vendorId = null;

    #[Locked]
    public ?string $vendorPublicId = null;

    public ?string $name_ar = null;

    public ?string $name_en = null;

    public ?string $business_name_ar = null;

    public ?string $business_name_en = null;

    public ?string $code = null;

    public ?string $phone = null;

    public ?string $whatsapp = null;

    public ?string $email = null;

    public ?string $tax_number = null;

    public ?string $address_ar = null;

    public ?string $address_en = null;

    public ?string $city_ar = null;

    public ?string $city_en = null;

    public ?string $postal_code = null;

    public string $country_code = 'PS';

    public ?string $preferred_locale = null;

    public ?string $default_currency_code = null;

    public ?string $notes = null;

    public bool $active = true;

    private const FIELDS = [
        'name_ar', 'name_en', 'business_name_ar', 'business_name_en', 'code',
        'phone', 'whatsapp', 'email', 'tax_number', 'address_ar', 'address_en',
        'city_ar', 'city_en', 'postal_code', 'country_code', 'preferred_locale',
        'default_currency_code', 'notes', 'active',
    ];

    public function mount(CompanyContext $context, ?string $publicId = null): void
    {
        $this->pageCompanyId = $context->companyId();
        $company = $this->authorizePurchasingReadOnly('vendors.manage');
        if ($publicId !== null) {
            $vendor = Vendor::where('company_id', $company->id)->where('public_id', $publicId)->firstOrFail();
            $this->vendorId = $vendor->id;
            $this->vendorPublicId = $vendor->public_id;
            foreach (self::FIELDS as $field) {
                $this->{$field} = $vendor->{$field};
            }
        }

        $this->initPinnedPrimaryNameLocale($this->name_ar, $this->name_en);
    }

    public function save(VendorCatalogService $service): mixed
    {
        $company = $this->authorizePurchasing('vendors.manage');
        // The catalog validates outside Livewire. A retry must show only this result.
        $this->resetValidation();
        $payload = [];
        foreach (self::FIELDS as $field) {
            $payload[$field] = $this->{$field};
        }
        try {
            $vendor = $service->save($company, auth()->user(), $payload, $this->vendorId);
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $primary = $this->resolvePartyNameState($this->name_ar, $this->name_en, $this->getErrorBag())['primary_locale'];
            if (trim((string) $this->name_ar) === '' && trim((string) $this->name_en) === '' && isset($errors['name_ar'])) {
                unset($errors['name_ar']);
                $errors['name_'.$primary][] = __('purchasing.at_least_one_name_required');
                throw ValidationException::withMessages($errors);
            }
            throw $exception;
        }
        session()->flash('success', __($this->vendorId === null ? 'purchasing.created_successfully' : 'purchasing.updated_successfully'));

        return redirect()->route(auth()->user()->hasPermissionTo('vendors.view') ? 'vendors.show' : 'vendors.edit', $vendor->public_id);
    }

    public function render(): View
    {
        $company = $this->authorizePurchasingReadOnly('vendors.manage');
        $user = auth()->user();
        $canView = $user->hasPermissionTo('vendors.view');
        $openingParty = null;
        if (! $canView && $this->vendorId !== null && $user->hasPermissionTo('settings.accounting.manage') && $user->hasPermissionTo('purchasing.cost.view')) {
            $openingParty = Vendor::where('company_id', $company->id)->whereKey($this->vendorId)
                ->where('status', 'active')->value('public_id');
        }

        return view('livewire.pages.purchasing.vendor-form', [
            'currencies' => $company->currencies()->where('enabled', true)->get(),
            'locales' => $company->languages()->where('enabled', true)->get(),
            'canView' => $canView,
            'openingParty' => $openingParty,
            'companyDefaultCurrencyCode' => $company->base_currency_code,
            'companyDefaultLocale' => $company->default_locale,
            'partyNameState' => $this->resolvePartyNameState($this->name_ar, $this->name_en, $this->getErrorBag()),
        ]);
    }
}
