<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use Illuminate\Contracts\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Livewire\Attributes\Locked;

trait HandlesBilingualPartyName
{
    #[Locked]
    public ?string $pinnedPrimaryNameLocale = null;

    protected function initPinnedPrimaryNameLocale(?string $nameAr, ?string $nameEn): void
    {
        $hasAr = self::isNonBlankPartyName($nameAr);
        $hasEn = self::isNonBlankPartyName($nameEn);

        if ($hasAr && ! $hasEn) {
            $this->pinnedPrimaryNameLocale = 'ar';
        } elseif ($hasEn && ! $hasAr) {
            $this->pinnedPrimaryNameLocale = 'en';
        } else {
            $this->pinnedPrimaryNameLocale = null;
        }
    }

    /**
     * @return array{
     *     ui_locale: 'ar'|'en',
     *     primary_locale: 'ar'|'en',
     *     secondary_locale: 'ar'|'en',
     *     show_translation: bool
     * }
     */
    protected function resolvePartyNameState(
        ?string $nameAr,
        ?string $nameEn,
        MessageBag|ViewErrorBag $errors,
        string $arErrorKey = 'name_ar',
        string $enErrorKey = 'name_en',
    ): array {
        $uiLocale = app()->getLocale() === 'en' ? 'en' : 'ar';
        $primaryLocale = $this->pinnedPrimaryNameLocale === 'en'
            ? 'en'
            : ($this->pinnedPrimaryNameLocale === 'ar' ? 'ar' : $uiLocale);
        $secondaryLocale = $primaryLocale === 'en' ? 'ar' : 'en';
        $secondaryValue = $secondaryLocale === 'en' ? $nameEn : $nameAr;
        $secondaryErrorKey = $secondaryLocale === 'en' ? $enErrorKey : $arErrorKey;

        return [
            'ui_locale' => $uiLocale,
            'primary_locale' => $primaryLocale,
            'secondary_locale' => $secondaryLocale,
            'show_translation' => $errors->has($secondaryErrorKey) || self::isNonBlankPartyName($secondaryValue),
        ];
    }

    private static function isNonBlankPartyName(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }
}
