<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Models\Company;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class CompanyChoiceLabels
{
    /**
     * The chooser always shows currency and time zone. The workspace only needs
     * the shortest detail that distinguishes otherwise identical visible names.
     *
     * @param  Collection<int, Company>  $companies  Only companies the actor can open
     * @return array<int, array{detail: string, reference: ?string}>
     */
    public static function forCompanies(Collection $companies): array
    {
        if ($companies->count() < 2) {
            return [];
        }

        $suffixes = $companies->countBy(static fn (Company $company) => substr($company->public_id, -6));
        $labels = [];
        foreach ($companies->groupBy(static fn (Company $company) => Str::squish($company->displayName())) as $group) {
            if ($group->count() < 2) {
                continue;
            }

            $currencies = $group->countBy('base_currency_code');
            $zones = $group->countBy('timezone');
            $choices = $group->countBy(static fn (Company $company) => $company->base_currency_code.'|'.$company->timezone);
            foreach ($group as $company) {
                $currency = $company->base_currency_code;
                $zone = $company->timezone;
                $reference = null;
                if ($choices[$currency.'|'.$zone] > 1) {
                    $suffix = substr($company->public_id, -6);
                    $reference = $suffixes[$suffix] > 1 ? $company->public_id : '…'.$suffix;
                }

                $labels[$company->id] = [
                    'reference' => $reference,
                    'detail' => $reference ?? match (true) {
                        $currencies[$currency] === 1 => $currency,
                        $zones[$zone] === 1 => $zone,
                        default => $currency.' · '.$zone,
                    },
                ];
            }
        }

        return $labels;
    }
}
