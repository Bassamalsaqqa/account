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
        Schema::create('assistant_customer_aliases', function (Blueprint $table) {
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->char('nickname_hash', 64);
            $table->uuid('revision')->primary();
            $table->uuid('request_key');
            $table->uuid('memory_revision');
            $table->ulid('party_id');
            $table->char('identity_hash', 64);
            $table->string('source', 6);
            $table->dateTime('confirmed_at');
            $table->dateTime('expires_at');
            $table->unique(['company_id', 'actor_id', 'nickname_hash'], 'assistant_alias_owner');
        });
    }

    public function down(): void
    {
        if (DB::table('assistant_customer_aliases')->exists()) {
            throw new RuntimeException('Preserve customer shortcuts. Disable aliases instead.');
        }
        Schema::dropIfExists('assistant_customer_aliases');
    }
};
