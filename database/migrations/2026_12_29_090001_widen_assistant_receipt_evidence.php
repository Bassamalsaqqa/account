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
            $table->longText('sealed_receipt')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('assistant_operations')->whereRaw('OCTET_LENGTH(sealed_receipt) > 65535')->exists()) {
            throw new RuntimeException('Keep the wider column to preserve existing receipt evidence.');
        }
        Schema::table('assistant_operations', function (Blueprint $table) {
            $table->text('sealed_receipt')->nullable()->change();
        });
    }
};
