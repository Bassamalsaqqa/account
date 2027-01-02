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
        Schema::create('assistant_platform', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->boolean('enabled')->default(false);
            $t->boolean('alerts')->default(false);
            $t->string('source')->nullable();
            $t->dateTime('verified_at')->nullable();
            $t->bigInteger('buffer')->default(0);
            $t->unsignedBigInteger('revision')->default(1);
            $this->counters($t);
        });
        DB::table('assistant_platform')->insert(['id' => 1]);
        Schema::create('assistant_entitlements', function (Blueprint $t) {
            $t->foreignId('company_id')->primary()->constrained()->restrictOnDelete();
            $t->boolean('paid')->default(false);
            $t->date('starts_on');
            $t->date('ends_on');
            $this->counters($t);
        });
        Schema::create('assistant_provider_routes', function (Blueprint $t) {
            $t->string('purpose', 24)->primary();
            $t->string('primary_profile')->nullable();
            $t->string('fallback_profile')->nullable();
        });
        Schema::create('assistant_charge_attempts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('actor_id');
            $t->string('channel', 16);
            $t->string('purpose', 24);
            $t->string('kind', 12);
            $t->char('job', 64);
            $t->char('attempt', 64)->unique();
            $t->char('fingerprint', 64);
            $t->string('profile');
            $t->char('route_digest', 64);
            $t->unsignedSmallInteger('attempt_limit');
            $t->bigInteger('reserved');
            $t->bigInteger('charged')->nullable();
            $t->string('state', 16);
            $t->timestamps();
            $t->index(['company_id', 'job', 'id']);
            $t->index(['state', 'created_at']);
        });
        Schema::create('assistant_operator_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('actor_id');
            $t->unsignedBigInteger('grant_revision');
            $t->unsignedBigInteger('revision')->unique();
            $t->string('operation', 32);
            $t->json('changes');
            $t->dateTime('created_at');
        });
    }

    private function counters(Blueprint $t): void
    {
        $t->bigInteger('ceiling')->default(0);
        $t->bigInteger('held')->default(0);
        $t->bigInteger('settled')->default(0);
    }

    public function down(): void
    {
        if (DB::table('assistant_charge_attempts')->exists() || DB::table('assistant_operator_events')->exists()) {
            throw new RuntimeException('Preserve assistant billing history. Disable rollout instead.');
        }
        foreach (['assistant_operator_events', 'assistant_charge_attempts', 'assistant_provider_routes', 'assistant_entitlements', 'assistant_platform'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
