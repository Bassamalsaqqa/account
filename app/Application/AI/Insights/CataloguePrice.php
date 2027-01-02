<?php

declare(strict_types=1);

namespace App\Application\AI\Insights;

use App\Application\AI\AssistantUnavailable;
use App\Application\Reporting\Security\ReportingGuard;
use App\Exceptions\NoActiveCompanyException;
use App\Models\Company;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Policies\ProductPolicy;
use App\Services\Sales\SalesDocumentRules;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class CataloguePrice
{
    public function __construct(
        private ReportingGuard $guard,
        private ProductPolicy $policy,
        private SalesDocumentRules $rules,
    ) {}

    public function available(Company $company, User $actor): bool
    {
        try {
            $this->authorize($company, $actor);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /** Reserve lookup attempts before sale parsing, including unsupported qualifiers. */
    public static function recognizes(string $text): bool
    {
        $text = preg_replace('/[\x{0640}\x{064B}-\x{065F}]/u', '', trim($text)) ?? '';

        return preg_match('~^(?:please\s+)?(?:the\s+)?(?:prices?|(?:sale|selling|catalog(?:ue)?|last|purchase|unit|current)\s+prices?|cost)\b~iu', $text) === 1
            || preg_match('~^(?:please\s+)?(?:what|show|get|tell|give|find|check|look up|how much|can you)\b.*\b(?:prices?|cost)\b~isu', $text) === 1
            || preg_match('~^(?:(?:طلع|اعطي|أعطي|هات|فرجي|شو|كم|ما هو|آخر|اخر).*?)?(?:ال)?(?:سعر|أسعار|اسعار|تكلفة)\b~su', $text) === 1
            || preg_match('~(?:price|سعر).*(?:without (?:an? )?invoice|من غير فاتورة|بدون فاتورة)~isu', $text) === 1;
    }

    /** @return array{metric:string,title:string,as_of:string,rows:list<array{label:string,value:string,currency:?string}>}|null */
    public function answer(Company $company, User $actor, string $text): ?array
    {
        if (! self::recognizes($text)) {
            return null;
        }

        $this->authorize($company, $actor);
        $name = $this->reference(trim($text));
        $matches = Product::query()->where('company_id', $company->id)->active()
            ->where(fn ($query) => $query->where('name_ar', $name)->orWhere('name_en', $name)->orWhere('sku', $name))
            ->limit(2)->get(['id', 'company_id', 'name_ar', 'name_en', 'sku', 'default_sale_price_base']);
        if ($matches->count() !== 1) {
            throw new AssistantUnavailable($matches->isEmpty() ? 'entity_missing' : 'entity_ambiguous');
        }
        $product = $matches->sole();
        if (! in_array(mb_strtolower($name), [mb_strtolower((string) $product->name_ar), mb_strtolower((string) $product->name_en)], true)
            && $name !== $product->sku) {
            throw new AssistantUnavailable('entity_missing');
        }

        $defaults = $product->productUnits()->where('company_id', $company->id)
            ->where('active', true)->where('is_default_sale', true)->limit(2)
            ->get(['unit_id', 'conversion_to_base', 'default_sale_price_base']);
        if ($defaults->count() !== 1) {
            throw new AssistantUnavailable($defaults->isEmpty() ? 'entity_missing' : 'entity_ambiguous');
        }
        $default = $defaults->sole();
        $unit = Unit::query()->where('company_id', $company->id)->active()->find($default->unit_id);
        if ($unit === null || ! BigDecimal::of($default->conversion_to_base)->isPositive()) {
            throw new AssistantUnavailable('entity_missing');
        }

        $price = $this->rules->suggestedPrice($product, $default, BigDecimal::one());
        $currency = $this->authorize($company, $actor, $product)->base_currency_code;
        if (! preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new AssistantUnavailable('output_limit_exceeded');
        }

        return [
            'metric' => 'catalogue.sale-price',
            'title' => __('assistant_price.title'),
            'as_of' => now('UTC')->toIso8601ZuluString(),
            'rows' => [
                $this->row('product', $product->name()),
                $this->row('unit', $unit->name()),
                $this->row('price', $price === null ? __('assistant_price.missing') : (string) $price, $price === null ? null : $currency),
            ],
        ];
    }

    private function reference(string $text): string
    {
        $arabic = '~^(?:طلّ?علي |شو |كم )?سعر (?:بيع )?(.+?)(?: من غير فاتورة| بدون فاتورة)?[?؟]?\z~u';
        $english = "~^(?:(?:show|get|give|tell) me |what is |what’s |what's )?(?:the )?(?:sale |selling |catalog(?:ue)? )?price (?:of|for) (.+?)(?: without (?:an? )?invoice)?[?؟]?\\z~iu";
        if (! preg_match($arabic, $text, $parts) && ! preg_match($english, $text, $parts)) {
            throw new AssistantUnavailable('question_invalid');
        }

        $name = $parts[1];
        if (mb_strlen($name) > 200 || preg_match('~^[\p{L}\p{N}][\p{L}\p{M}\p{N} ._/-]*\z~u', $name) !== 1) {
            throw new AssistantUnavailable('question_invalid');
        }

        return $name;
    }

    private function authorize(Company $company, User $actor, ?Product $product = null): Company
    {
        try {
            $fresh = $this->guard->company($company, $actor, 'ai.assistant.use');
        } catch (NoActiveCompanyException) {
            throw new AuthorizationException;
        }
        $user = auth()->user();
        if (! $user instanceof User || ! $this->policy->viewAny($user)
            || ($product !== null && ! $this->policy->view($user, $product))) {
            throw new AuthorizationException;
        }

        return $fresh;
    }

    /** @return array{label:string,value:string,currency:?string} */
    private function row(string $key, string $value, ?string $currency = null): array
    {
        if (trim($value) === '' || mb_strlen($value) > 200
            || preg_match('~[<>\p{C}]|//|www\.|(?:javascript|data|mailto|tel):|\b[\p{L}\d-]+(?:\.[\p{L}\d-]+)*\.[a-z]{2,}(?:[/?#]|\s|\z)~iu', $value) !== 0) {
            throw new AssistantUnavailable('output_limit_exceeded');
        }

        return ['label' => __('assistant_price.'.$key), 'value' => $value, 'currency' => $currency];
    }
}
