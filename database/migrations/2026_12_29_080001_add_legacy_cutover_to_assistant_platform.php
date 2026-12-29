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
        Schema::table('assistant_platform', function (Blueprint $table): void {
            $table->dateTime('legacy_cutover_at')->nullable();
        });

        DB::transaction(function (): void {
            $pool = DB::table('assistant_platform')->where('id', 1)->lockForUpdate()->first([
                'id', 'enabled', 'held', 'settled', 'legacy_cutover_at',
            ]);
            if ($pool === null || $pool->legacy_cutover_at !== null) {
                return;
            }

            $cutoverAt = null;
            $lastId = 0;
            while (true) {
                $events = DB::table('assistant_operator_events')
                    ->where('operation', 'service')
                    ->where('id', '>', $lastId)
                    ->orderBy('id')
                    ->limit(100)
                    ->get(['id', 'changes', 'created_at']);
                if ($events->isEmpty()) {
                    break;
                }
                foreach ($events as $event) {
                    $lastId = (int) $event->id;
                    $decoded = json_decode((string) $event->changes, true);
                    if (is_array($decoded) && in_array($decoded['enabled'] ?? null, [true, 1, '1'], true)) {
                        $cutoverAt = is_string($event->created_at) && $event->created_at !== ''
                            ? $event->created_at
                            : now()->toDateTimeString();
                        break 2;
                    }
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
