<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_media', function (Blueprint $table): void {
            $table->uuid('operation')->primary();
            $table->char('scope', 64);
            $table->char('request_hash', 64)->unique();
            $table->char('consent', 64);
            $table->string('mime', 16);
            $table->unsignedInteger('bytes');
            $table->text('permit')->nullable();
            $table->char('reference_hash', 64)->nullable();
            $table->mediumText('ciphertext')->nullable();
            $table->char('content_hash', 64)->nullable()->unique();
            $table->char('invoice_hash', 64)->nullable()->unique();
            $table->unsignedBigInteger('expires')->index();
            $table->index(['scope', 'expires']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_media');
    }
};
