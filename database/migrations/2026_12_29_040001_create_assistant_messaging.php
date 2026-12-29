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
        Schema::create('assistant_message_enrollments', function (Blueprint $t) {
            $t->unsignedBigInteger('actor_id')->primary();
            $t->unsignedBigInteger('company_id');
            $t->char('challenge', 64)->unique();
            $t->char('session', 64);
            $t->char('authority', 64);
            $t->char('sender', 64)->nullable()->index();
            $t->char('phone', 64)->nullable()->index();
            $t->text('destination')->nullable();
            $t->string('masked', 32)->nullable();
            $t->char('proof', 64)->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->dateTime('proved_at')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('expires_at')->index();
        });

        Schema::create('assistant_message_links', function (Blueprint $t) {
            $t->unsignedBigInteger('actor_id')->primary();
            $t->unsignedBigInteger('company_id');
            $t->char('binding', 64)->unique();
            $t->unsignedBigInteger('epoch');
            $t->char('authority', 64);
            $t->char('sender', 64)->unique();
            $t->char('phone', 64)->nullable()->unique();
            $t->text('destination')->nullable();
            $t->string('masked', 32);
            $t->boolean('private_device');
            $t->boolean('alerts');
            $t->dateTime('linked_at');
            $t->dateTime('last_inbound_at');
            $t->dateTime('expires_at');
            $t->dateTime('revoked_at')->nullable();
            $t->index(['alerts', 'actor_id']);
        });

        Schema::create('assistant_message_suppressions', function (Blueprint $t) {
            $t->char('sender', 64)->primary();
            $t->string('reason', 20);
            $t->dateTime('created_at');
        });

        Schema::create('assistant_message_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('actor_id');
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('epoch');
            $t->string('event', 24);
            $t->dateTime('created_at');
        });

        Schema::create('assistant_message_inbox', function (Blueprint $t) {
            $t->id();
            $t->char('provider_id', 64)->unique();
            $t->char('fingerprint', 64);
            $t->char('binding', 64)->nullable()->index();
            $t->string('state', 16);
            $t->text('payload')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('expires_at');
            $t->index(['state', 'id']);
        });

        Schema::create('assistant_message_outbox', function (Blueprint $t) {
            $t->id();
            $t->char('delivery', 64)->unique();
            $t->char('binding', 64)->index();
            $t->string('kind', 16);
            $t->string('state', 16);
            $t->char('context', 64)->nullable()->unique();
            $t->uuid('operation')->nullable();
            $t->unsignedInteger('revision')->nullable();
            $t->mediumText('payload')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('expires_at');
            $t->index(['state', 'id']);
            $t->index(['binding', 'operation', 'revision']);
        });
    }

    public function down(): void
    {
        $tables = ['outbox', 'inbox', 'events', 'suppressions', 'links', 'enrollments'];
        foreach ($tables as $name) {
            if (DB::table('assistant_message_'.$name)->exists()) {
                throw new RuntimeException('Preserve sender consent, suppression and delivery history. Disable messaging instead.');
            }
        }
        foreach ($tables as $name) {
            Schema::drop('assistant_message_'.$name);
        }
    }
};
