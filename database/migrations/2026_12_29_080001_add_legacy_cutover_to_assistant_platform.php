<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MariaDB DDL commits before the data update. A retry must still do the backfill.
        if (! Schema::hasColumn('assistant_platform', 'legacy_cutover_at')) {
            Schema::table('assistant_platform', function (Blueprint $table): void {
                $table->dateTime('legacy_cutover_at')->nullable();
            });
        }
        $this->backfill();
    }

    public function backfill(): void
    {
        DB::transaction(function (): void {
            $pool = DB::table('assistant_platform')->where('id', 1)->lockForUpdate()->firstOrFail();
            if ($pool->legacy_cutover_at !== null) {
                return;
            }

            $cutoverAt = null;
            $events = DB::table('assistant_operator_events')->where('operation', 'service')
                ->select(['id', 'changes', 'created_at'])->lazyById(100);
            foreach ($events as $event) {
                $decoded = json_decode($event->changes, true, flags: JSON_THROW_ON_ERROR);
                if (in_array($decoded['enabled'] ?? null, [true, 1, '1'], true)) {
                    $cutoverAt = $event->created_at;
                    break;
                }
            }
            if ($cutoverAt === null && (
                (bool) $pool->enabled
                || (string) ($pool->held ?? '0') !== '0'
                || (string) ($pool->settled ?? '0') !== '0'
                || DB::table('assistant_entitlements')->where('held', '<>', 0)->orWhere('settled', '<>', 0)->exists()
                || DB::table('assistant_charge_attempts')->exists()
                || DB::table('assistant_operations')->exists()
            )) {
                $cutoverAt = now()->toDateTimeString();
            }

            if ($cutoverAt !== null) {
                DB::table('assistant_platform')
                    ->where('id', 1)
                    ->whereNull('legacy_cutover_at')
                    ->update(['legacy_cutover_at' => $cutoverAt]);
            }
        });
    }

    public function down(): void
    {
        if (DB::table('assistant_platform')->whereNotNull('legacy_cutover_at')->exists()) {
            throw new RuntimeException('Preserve assistant legacy cutover evidence. Disable rollout instead.');
        }

        Schema::table('assistant_platform', function (Blueprint $table): void {
            $table->dropColumn('legacy_cutover_at');
        });
    }
};
