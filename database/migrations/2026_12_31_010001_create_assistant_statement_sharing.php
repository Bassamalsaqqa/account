<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_statement_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('share_id')->unique()->constrained('public_shares');
            $table->uuid('epoch')->unique();
            $table->char('sender', 64)->index();
            $table->char('phone', 64)->index();
            $table->char('content_hash', 64);
            $table->date('from_date');
            $table->date('to_date');
            $table->dateTime('verified_at');
            $table->dateTime('expires_at');
            $table->dateTime('withdrawn_at')->nullable();
        });
        Schema::create('assistant_statement_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('actor_id')->constrained('users');
            $table->foreignId('consent_id')->constrained('assistant_statement_consents');
            $table->char('binding', 64);
            $table->uuid('review_ref');
            $table->char('share_ref', 26);
            $table->char('review_digest', 71);
            $table->dateTime('expires_at');
            $table->uuid('approval_key')->nullable();
            $table->string('state', 20);
            $table->dateTime('simulated_at')->nullable();
            $table->unique(['company_id', 'actor_id', 'review_ref'], 'statement_review_identity');
        });
        Schema::create('assistant_statement_simulations', function (Blueprint $table) {
            $table->foreignId('share_id')->primary()->constrained('public_shares');
            $table->foreignId('review_id')->unique()->constrained('assistant_statement_reviews');
            $table->char('recipient_digest', 64);
            $table->char('content_hash', 64);
            $table->dateTime('simulated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_statement_simulations');
        Schema::dropIfExists('assistant_statement_reviews');
        Schema::dropIfExists('assistant_statement_consents');
    }
};
