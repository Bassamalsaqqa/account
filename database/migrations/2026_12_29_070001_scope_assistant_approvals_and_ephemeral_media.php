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
        Schema::table('assistant_operations', function (Blueprint $table) {
            $table->string('action_family', 32)->default('sale.cash.partial');
            $table->index(['company_id', 'actor_id', 'state', 'expires_at'], 'assistant_pending');
        });
        foreach (['assistant_platform', 'assistant_entitlements'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('authority_revision')->default(1);
            });
        }
        Schema::table('assistant_media', function (Blueprint $table) {
            // Older unlabelled permits remain bound to their original scope until the five-minute expiry.
            $table->char('owner_scope', 64)->nullable()->index();
            $table->string('channel', 16)->nullable();
            $table->text('sealed_read')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('assistant_operations')->where('action_family', '<>', 'sale.cash.partial')->exists()
            || DB::table('assistant_media')->exists()
            || DB::table('assistant_platform')->where('authority_revision', '>', 1)->exists()
            || DB::table('assistant_entitlements')->where('authority_revision', '>', 1)->exists()) {
            throw new RuntimeException('Keep scoped approval and recovery evidence. Disable rollout instead.');
        }
        Schema::table('assistant_media', function (Blueprint $table) {
            $table->dropIndex(['owner_scope']);
            $table->dropColumn(['owner_scope', 'channel', 'sealed_read']);
        });
        foreach (['assistant_platform', 'assistant_entitlements'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('authority_revision'));
        }
        Schema::table('assistant_operations', function (Blueprint $table) {
            $table->dropIndex('assistant_pending');
            $table->dropColumn('action_family');
        });
    }
};
