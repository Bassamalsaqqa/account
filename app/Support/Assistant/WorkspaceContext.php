<?php

declare(strict_types=1);

namespace App\Support\Assistant;

use App\Application\AI\AssistantRecordContext;
use App\Application\AI\Messaging\MessagingChannel;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\AI\Profiles\Preferences;
use App\Application\AI\Records\RecordProfile;
use App\Application\Platform\SupportViewContext;
use App\Models\User;
use App\Services\Purchasing\VendorFinancialRead;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class WorkspaceContext
{
    private const RECORDS = 'assistant_workspace_records';

    /** @return array{enabled:bool, profiles:bool, statements:bool, staffReports:bool, baseCurrency:string, privacy:bool, workflows:bool, records:bool, recordMenu:bool, updates:bool, drafts:bool, catalog:bool, directories:bool, staff:bool, payroll:bool, payrollReversals:bool, quotes:bool, purchases:bool, inventory:bool, corrections:bool, stockOpenings:bool, openings:bool, returns:bool, purchaseReturns:bool, posting:bool, receiving:bool, amendments:bool, messaging:bool, linkedReview:?string, full:bool, company:string, actor:string, key:string, proof:string, canChangePrice:bool, context:?array{ref:string,type:string}}|null */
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

        // Recovery remains accessible during a stop. Each lookup separately
        // locks the current membership and reauthorizes the exact document.
        $privacy = $full && $actor->exists && $company->exists &&
            (self::linkedReview($request) || app(Preferences::class)->hasRecovery($company, $actor, 'web'));
        if (! $enabled && ! $privacy && (! $full || ! self::canRecover($actor, $company->id))) {
            return null;
        }

        // Only read-only recovery evidence outlives a login. Approval, record
        // context and handoff authority remain bound to the current session.
        $recovery = implode('|', ['assistant-recovery-v1', $actor->public_id, $company->public_id]);

        return [
            'enabled' => $enabled,
            'privacy' => $privacy,
            'messaging' => MessagingChannel::enabled(),
            'linkedReview' => $full ? self::linkedReview($request) : null,
            'workflows' => config('assistant_platform.workflows_enabled') === true,
            'records' => RecordProfile::Records->enabled(),
            'recordMenu' => true,
            'updates' => RecordProfile::Updates->enabled(),
            'drafts' => RecordProfile::Drafts->enabled(),
            'catalog' => RecordProfile::Catalog->enabled(),
            'directories' => RecordProfile::Directories->enabled(),
            'staff' => RecordProfile::Staff->enabled(),
            'payroll' => RecordProfile::Payroll->enabled(),
            'payrollReversals' => RecordProfile::PayrollReversals->enabled(),
            'quotes' => RecordProfile::Quotes->enabled(),
            'purchases' => RecordProfile::Purchases->enabled(),
            'inventory' => RecordProfile::Inventory->enabled(),
            'amendments' => RecordProfile::Amendments->enabled(),
            'corrections' => RecordProfile::Corrections->enabled(),
            'stockOpenings' => RecordProfile::StockOpenings->enabled(),
            'receiving' => RecordProfile::Receiving->enabled(),
            'posting' => RecordProfile::Posting->enabled(),
            'openings' => RecordProfile::Openings->enabled(),
            'returns' => RecordProfile::Returns->enabled(),
            'purchaseReturns' => RecordProfile::Returns->enabled() && config('assistant_platform.purchase_returns_enabled') === true,
            'profiles' => config('assistant_platform.profiles_enabled') === true,
            'statements' => $enabled && config('assistant_platform.profiles_enabled') === true
                && config('assistant_platform.statements_enabled') === true,
            'staffReports' => $enabled && config('assistant_platform.profiles_enabled') === true
                && config('assistant_platform.statements_enabled') === true && config('assistant_platform.staff_reports_enabled') === true,
            'baseCurrency' => (string) $company->base_currency_code,
            'full' => $full,
            'company' => $company->public_id,
            'actor' => $actor->public_id,
            'proof' => self::proof($request->session()->getId(), $actor->public_id, $company->public_id,
                (string) $request->session()->get('assistant_company_generation')),
            'key' => base64_encode(hash_hmac('sha256', $recovery, app('encrypter')->getKey(), true)),
            'canChangePrice' => $enabled && $actor->can('sales.invoice.change_price'),
            'context' => $full ? null : self::capture($request),
        ];
    }

    // Intentionally distinct from the encryption key used for recovering an original outcome.
    public static function proof(string $sessionId, string $actor, string $company, string $selection): string
    {
        return hash_hmac('sha256', implode('|', ['assistant-origin-v1', $sessionId, $actor, $company, $selection]), app('encrypter')->getKey());
    }

    private static function canRecover(User $actor, int $companyId): bool
    {
        if ($actor->can('money.receipt.view') && $actor->can('sales.invoice.view')) {
            return true;
        }
        if (config('assistant_platform.profiles_enabled') === true && $actor->can('ai.assistant.use')) {
            return true;
        }
        $cash = $actor->can('money.cash.view');

        if (($actor->can('money.transfer.view') && ($cash || $actor->can('money.bank.view')))
            || ($cash && ($actor->can('money.expense.view')
                || ($actor->can('money.receipt.view') && $actor->can('customers.view'))
                || ($actor->can('vendors.view') && VendorFinancialRead::matchesPermissions($actor->can(...)))))) {
            return true;
        }

        // A catalogue grant alone does not expose a disabled workspace. Only
        // an existing operation can need a final lookup or cancellation.
        $actions = [];
        if ($actor->can('employees.view')) {
            array_push($actions, ...RecordProfile::Staff->actions());
            $salary = $actor->can('payroll.salary.view');
            if ($salary) {
                $actions[] = 'salary.entry';
                if ($cash) {
                    $actions[] = 'salary.payment';
                }
            }
            if ($cash && ($salary || $actor->can('payroll.advance.manage'))) {
                $actions[] = 'employee.advance';
            }
        }
        if ($actor->can('customers.view')) {
            $actions[] = 'customer.create';
            $actions[] = 'customer.edit';
            if ($actor->can('settings.accounting.manage') && $actor->can('customers.manage')) {
                $actions[] = 'customer.opening';
            }
            if ($actor->can('sales.invoice.view')) {
                $actions[] = 'sale.draft';
                $actions[] = 'sale.edit';
                if ($actor->can('sales.return.view') && $actor->can('inventory.stock.view')) {
                    $actions[] = 'sale.return';
                }
            }
            if ($actor->can('sales.quote.view')) {
                $actions[] = 'quotation.draft';
                $actions[] = 'quotation.edit';
                array_push($actions, ...RecordProfile::Quotes->actions());
                if ($actor->can('sales.invoice.view')) {
                    $actions[] = 'quotation.convert';
                }
            }
        }
        if ($actor->can('vendors.view')) {
            $actions[] = 'vendor.create';
            $actions[] = 'vendor.edit';
            if ($actor->can('settings.accounting.manage') && $actor->can('vendors.manage') && $actor->can('purchasing.cost.view')) {
                $actions[] = 'vendor.opening';
            }
            if ($actor->can('purchasing.purchase.view') && $actor->can('purchasing.cost.view')) {
                $actions[] = 'purchase.draft';
                $actions[] = 'purchase.edit';
                if ($actor->can('purchasing.return.view') && $actor->can('inventory.stock.view')) {
                    $actions[] = 'purchase.return';
                }
            }
        }
        if ($actor->can('inventory.stock.view')) {
            $actions[] = 'product.create';
            $actions[] = 'product.edit';
            $actions[] = 'stock.transfer';
            array_push($actions, ...RecordProfile::Corrections->actions());
            if ($actor->can('inventory.cost.view')) {
                array_push($actions, ...RecordProfile::StockOpenings->actions());
            }
            array_push($actions, ...RecordProfile::Directories->actions());
        }

        return $actions !== [] && DB::table('assistant_operations')->where('company_id', $companyId)
            ->where('actor_id', $actor->id)->where('channel', 'web')->whereIn('action_family', $actions)->exists();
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

    /** The link selects an operation for display. Every action still rechecks the original verified sender. */
    public static function selectMessagingReview(Request $request, string $operation): void
    {
        $request->session()->put('assistant_linked_review', [
            'scope' => self::scope($request), 'operation' => $operation, 'expires' => time() + 300,
        ]);
    }

    public static function linkedReview(Request $request): ?string
    {
        $item = $request->hasSession() ? $request->session()->get('assistant_linked_review') : null;

        return $item && $item['expires'] > time() && $item['scope'] === self::scope($request)
            ? $item['operation'] : null;
    }

    public static function forget(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget([self::RECORDS, 'assistant_linked_review']);
        }
    }

    private static function scope(Request $request): string
    {
        return hash('sha256', implode(':', [
            $request->session()->getId(), $request->user()->public_id, app(CompanyContext::class)->company()->public_id,
        ]));
    }
}
