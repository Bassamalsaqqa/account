<?php

declare(strict_types=1);

namespace App\Application\AI\Platform;

use Illuminate\Support\Facades\DB;

final class ProviderProfiles
{
    public const PURPOSES = ['text', 'vision', 'audio', 'delivery', 'alert'];

    /** @return array<string,mixed>|null */
    public function selected(string $purpose, bool $fallback = false, bool $lock = false): ?array
    {
        $row = DB::table('assistant_provider_routes')->where('purpose', $purpose)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $primary = $this->verified($purpose, $row->primary_profile ?? null);
        if (! $primary || ! $fallback) {
            return $primary;
        }
        $other = $this->verified($purpose, $row->fallback_profile);

        return $this->compatible($primary, $other) ? $other : null;
    }

    /** @param array<string,mixed> $primary
     * @param array<string,mixed>|null $other */
    public function compatible(array $primary, ?array $other): bool
    {
        if (! $other || $primary['id'] === $other['id']) {
            return false;
        }
        foreach (['region', 'terms', 'input', 'output', 'reasoning', 'media', 'delivery'] as $key) {
            if ($primary[$key] !== $other[$key]) {
                return false;
            }
        }

        return true;
    }

    /** Trusted catalog supplies tested hard limits and the all-inclusive price bound.
     * @return array<string,mixed>|null */
    public function verified(string $purpose, ?string $id): ?array
    {
        $p = config('assistant_platform.profiles')[$id] ?? null;
        if (! $id || ! is_array($p) || ! in_array($purpose, self::PURPOSES, true) || ($p['purpose'] ?? null) !== $purpose
            || ($p['tested'] ?? false) !== true || ($p['source'] ?? null) !== config('assistant_platform.source')) {
            return null;
        }
        foreach (['source', 'provider', 'model', 'version', 'region', 'credential', 'terms', 'price'] as $key) {
            if (! is_string($p[$key] ?? null) || trim($p[$key]) === '') {
                return null;
            }
        }
        foreach (['verified_at', 'expires_at', 'input', 'output', 'reasoning', 'media', 'delivery', 'maximum_units'] as $key) {
            if (! is_int($p[$key] ?? null) || $p[$key] < 0) {
                return null;
            }
        }
        if ($p['verified_at'] < 1 || $p['verified_at'] > now()->timestamp || $p['expires_at'] <= now()->timestamp
            || ! $p['maximum_units'] || ! $p['input']
            || (in_array($purpose, ['audio', 'vision'], true) && ! $p['media'])
            || (in_array($purpose, ['delivery', 'alert'], true) ? ! $p['delivery'] : ! $p['output'])) {
            return null;
        }

        return ['id' => $id] + $p;
    }
}
