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
        Schema::create('assistant_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('channel', 16);
            $table->string('purpose', 16);
            $table->char('scope', 64);
            $table->boolean('allowed');
            $table->uuid('revision');
            $table->uuid('last_request');
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'actor_id', 'channel', 'purpose'], 'assistant_purpose');
        });
        Schema::create('assistant_handoffs', function (Blueprint $table) {
            $table->uuid('operation_ref')->primary();
            $table->foreign('operation_ref')->references('operation_ref')->on('assistant_operations')->restrictOnDelete();
            $table->uuid('review_ref');
            $table->unsignedInteger('revision');
            $table->uuid('request_key');
            $table->char('destination', 64);
            $table->char('ticket_hash', 64);
            $table->dateTime('expires_at')->index();
        });
    }

    public function down(): void
    {
        if (DB::table('assistant_preferences')->exists() || DB::table('assistant_handoffs')->exists()) {
            throw new RuntimeException('Preserve consent and handoff evidence. Disable the profiles instead.');
        }
        Schema::dropIfExists('assistant_handoffs');
        Schema::dropIfExists('assistant_preferences');
    }
};
