<?php

declare(strict_types=1);

namespace App\Support\Assistant;

use App\Application\AI\AssistantRecordContext;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\Platform\SupportViewContext;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class WorkspaceContext
{
    private const RECORDS = 'assistant_workspace_records';

    /** @return array{enabled:bool, profiles:bool, full:bool, company:string, actor:string, key:string, canChangePrice:bool, context:?array{ref:string,type:string}}|null */
    public static function forRequest(Request $request, bool $full = false): ?array
    {
        $tenant = app(CompanyContext::class);
        $actor = $request->user();
        if (! $tenant->hasCompany() || ! $actor instanceof User || app(SupportViewContext::class)->active()) {
            return null;
        }

        $company = $tenant->company();
        $enabled = config('assistant_platform.enabled', false) === true
            && $actor->can('ai.assistant.use')
            && app(AssistantAccess::class)->available($company, $actor, 'web');

        // The dedicated destination can recover an interrupted sale during a
        // stop. Ordinary pages get neither a new entry nor any new assets.
        if (! $enabled && (! $full || ! $actor->can('sales.invoice.view') || ! $actor->can('money.receipt.view'))) {
            return null;
        }

        $scope = self::scope($request);

        return [
            'enabled' => $enabled,
            'profiles' => config('assistant_platform.profiles_enabled') === true,
            'full' => $full,
            'company' => $company->public_id,
            'actor' => $actor->public_id,
            'key' => base64_encode(hash_hmac('sha256', 'assistant.workspace.v1:'.$scope, app('encrypter')->getKey(), true)),
            'canChangePrice' => $enabled && $actor->can('sales.invoice.change_price'),
            'context' => $full ? null : self::capture($request),
        ];
    }

    /** Capture only the originating route. No closed-panel record query.
     *
     * @return array{ref:string,type:string}|null
     */
    public static function capture(Request $request): ?array
    {
        $record = AssistantRecordContext::fromRoute($request->route());
        if (! $record || ! Str::isUlid($record['public_id'])) {
            return null;
        }

        $ref = (string) Str::uuid();
        $records = $request->session()->get(self::RECORDS, []);
        $records[$ref] = ['scope' => self::scope($request), 'record' => $record, 'expires' => time() + 1200];
        $request->session()->put(self::RECORDS, array_slice($records, -8, null, true));

        return ['ref' => $ref, 'type' => $record['type']];
    }

    /** A hint only. The turn handler reauthorizes and resolves the current record.
     *
     * @return array{type:string,public_id:string}|null
     */
    public static function find(Request $request, string $ref): ?array
    {
        if (! $request->hasSession() || ! $request->user() instanceof User
            || ! app(CompanyContext::class)->hasCompany() || app(SupportViewContext::class)->active()) {
            return null;
        }

        $item = $request->session()->get(self::RECORDS, [])[$ref] ?? null;
        if (! $item || $item['expires'] <= time() || $item['scope'] !== self::scope($request)) {
            return null;
        }

        return $item['record'];
    }

    public static function forget(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::RECORDS);
        }
    }

    private static function scope(Request $request): string
    {
        return hash('sha256', implode(':', [
            $request->session()->getId(), $request->user()->public_id, app(CompanyContext::class)->company()->public_id,
        ]));
    }
}
