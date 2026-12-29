<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_media', function (Blueprint $table): void {
            $table->text('sealed_review')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assistant_media', function (Blueprint $table): void {
            $table->dropColumn('sealed_review');
        });
    }
};
