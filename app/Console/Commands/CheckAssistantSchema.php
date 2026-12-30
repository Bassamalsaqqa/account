<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CheckAssistantSchema extends Command
{
    protected $signature = 'assistant:check-schema';

    protected $description = 'Verify required assistant schema and cutover state without changing data';

    private const TABLES = [
        'assistant_platform', 'assistant_entitlements', 'assistant_provider_routes', 'assistant_charge_attempts',
        'assistant_operator_events', 'assistant_operations', 'assistant_operation_requests', 'assistant_delivery_intents',
        'assistant_media', 'assistant_message_enrollments', 'assistant_message_links', 'assistant_message_suppressions',
        'assistant_message_events', 'assistant_message_inbox', 'assistant_message_outbox', 'assistant_preferences', 'assistant_handoffs',
    ];

    public function handle(): int
    {
        $files = array_merge(
            glob(database_path('migrations/2026_12_29_*assistant*.php')) ?: [],
            glob(database_path('migrations/2026_12_30_*assistant*.php')) ?: [],
        );
        $required = array_map(static fn (string $file): string => basename($file, '.php'), $files);
        if (count($required) !== 10 || ! Schema::hasTable('migrations')
            || DB::table('migrations')->whereIn('migration', $required)->distinct()->count('migration') !== count($required)
            || array_diff(self::TABLES, Schema::getTableListing(null, false))
            || ! Schema::hasColumns('assistant_platform', ['authority_revision', 'legacy_cutover_at'])
            || ! Schema::hasColumn('assistant_entitlements', 'authority_revision')
            || ! Schema::hasColumns('assistant_media', ['sealed_review', 'owner_scope', 'channel', 'sealed_read'])
            || ! Schema::hasColumns('assistant_operations', ['action_family', 'sealed_receipt', 'draft_source_ref', 'draft_source_digest'])
            || ! Schema::hasIndex('assistant_operations', ['draft_source_ref'], 'unique')
            || ! array_any(Schema::getForeignKeys('assistant_operations'), static fn (array $key): bool => $key['columns'] === ['draft_source_ref']
                && $key['foreign_table'] === 'assistant_operations' && $key['foreign_columns'] === ['operation_ref'] && $key['on_delete'] === 'restrict')
            || Schema::getColumnType('assistant_operations', 'sealed_receipt') !== 'longtext'
            || ! Schema::hasIndex('assistant_operations', ['company_id', 'client_event_id'], 'unique')) {
            $this->error('Incomplete assistant schema. Keep maintenance in place and verify the approved forward migrations.');

            return self::FAILURE;
        }
        $pool = DB::table('assistant_platform')->where('id', 1)->first();
        if (! $pool || ($pool->legacy_cutover_at === null && ($pool->enabled || $pool->held || $pool->settled
            || DB::table('assistant_operations')->exists() || DB::table('assistant_charge_attempts')->exists()
            || DB::table('assistant_entitlements')->where('held', '<>', 0)->orWhere('settled', '<>', 0)->exists()
            || $this->previouslyActivated()))) {
            $this->error('Assistant activation history is inconsistent. Keep maintenance in place and reconcile the evidence.');

            return self::FAILURE;
        }
        $this->info('Required assistant migrations, tables, event index and platform state verified.');

        return self::SUCCESS;
    }

    private function previouslyActivated(): bool
    {
        $events = DB::table('assistant_operator_events')->where('operation', 'service')
            ->select(['id', 'changes'])->lazyById(100);
        foreach ($events as $event) {
            $changes = json_decode($event->changes, true, flags: JSON_THROW_ON_ERROR);
            if (! in_array($changes['enabled'] ?? null, [false, 0, '0'], true)) {
                return true;
            }
        }

        return false;
    }
}
