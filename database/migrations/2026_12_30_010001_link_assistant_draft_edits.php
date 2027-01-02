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
        // An earlier approval must stay retired even when a later edit restores the same amounts.
        Schema::table('assistant_operations', function (Blueprint $table) {
            // Retain only a source fingerprint while pending or cancelled. Multiple
            // abandoned attempts must not reserve the unique committed successor.
            $table->char('draft_source_digest', 64)->nullable();
            $table->uuid('draft_source_ref')->nullable()->unique();
            $table->foreign('draft_source_ref')->references('operation_ref')->on('assistant_operations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('assistant_operations')->whereNotNull('draft_source_ref')->orWhereNotNull('draft_source_digest')->exists()) {
            throw new RuntimeException('Keep the draft chain while any review or receipt depends on it.');
        }
        Schema::table('assistant_operations', function (Blueprint $table) {
            $table->dropForeign(['draft_source_ref']);
            $table->dropUnique(['draft_source_ref']);
            $table->dropColumn(['draft_source_ref', 'draft_source_digest']);
        });
    }
};
