<?php

declare(strict_types=1);

namespace App\Services\Catalogs;

use App\Models\Catalog;
use App\Models\PublicShare;
use App\Services\Sales\ManagedPublicUrl;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Read an already-issued publication link; never creates or renews a grant. */
final class CatalogBrowserShare
{
    public function existingUrl(int $catalogId): ?string
    {
        return $this->current($catalogId)['url'] ?? null;
    }

    /** @return array{url:?string,settings:array{expires:?string,has_password:bool,state:string,expires_at:?string,timezone:string,legacy_expiry:bool}}|null */
    public function current(int $catalogId): ?array
    {
        return DB::transaction(function () use ($catalogId): ?array {
            $service = app(CatalogService::class);
            $company = $service->authorize('catalogs.share');
            $catalog = Catalog::where('company_id', $company->id)->whereKey($catalogId)->firstOrFail();
            if ($catalog->status !== 'active' || $catalog->published_payload === null) {
                return null;
            }
            if (array_key_exists('currency_code', $catalog->published_payload)) {
                $service->authorize('catalogs.show_prices');
            }
            $grant = PublicShare::where('company_id', $company->id)
                ->where('subject_type', CatalogService::SUBJECT)->where('subject_id', $catalogId)
                ->where('is_active', true)->whereNull('revoked_at')->orderByDesc('id')->lockForUpdate()->first();
            if ($grant === null) {
                return null;
            }

            return [
                'url' => $grant->isValid() ? app(ManagedPublicUrl::class)->make('catalog', Crypt::decryptString($grant->encrypted_token)) : null,
                'settings' => $service->linkSummary($grant, $company->timezone),
            ];
        });
    }
}
