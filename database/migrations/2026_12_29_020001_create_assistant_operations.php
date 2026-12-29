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
        Schema::create('assistant_operations', function (Blueprint $table) {
            $table->uuid('operation_ref')->primary();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('channel', 16);
            $table->char('binding', 64);
            $table->char('workspace', 64);
            $table->char('authority', 64);
            $table->string('state', 32);
            $table->uuid('review_ref')->unique();
            $table->unsignedInteger('revision');
            $table->string('review_digest', 71)->nullable();
            $table->dateTime('expires_at');
            $table->longText('sealed_review')->nullable();
            $table->uuid('request_key')->nullable();
            $table->uuid('client_event_id')->nullable();
            $table->string('payload_digest', 71)->nullable();
            $table->text('sealed_receipt')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'client_event_id']);
            $table->unique(['company_id', 'actor_id', 'request_key'], 'assistant_confirm_request');
            $table->index(['state', 'expires_at']);
        });
        Schema::create('assistant_operation_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('request_key');
            $table->char('fingerprint', 64);
            $table->uuid('operation_ref')->nullable();
            $table->unsignedInteger('revision')->nullable();
            $table->timestamp('created_at');
            $table->unique(['company_id', 'actor_id', 'request_key'], 'assistant_operation_request_key');
            $table->foreign('operation_ref')->references('operation_ref')->on('assistant_operations')->restrictOnDelete();
        });
        Schema::create('assistant_delivery_intents', function (Blueprint $table) {
            $table->uuid('operation_ref')->primary();
            $table->foreign('operation_ref')->references('operation_ref')->on('assistant_operations')->restrictOnDelete();
            $table->string('channel', 16);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('assistant_operations')->exists()) {
            throw new RuntimeException('Preserve operation and receipt evidence. Disable the rollout instead.');
        }
        Schema::dropIfExists('assistant_delivery_intents');
        Schema::dropIfExists('assistant_operation_requests');
        Schema::dropIfExists('assistant_operations');
    }
};
