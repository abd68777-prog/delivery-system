<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a print was a duplicate ("نسخة مكررة") is decided when it is
 * recorded, under the order row lock, and kept: the print history needs no
 * extra query per line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_prints', function (Blueprint $table) {
            $table->boolean('is_duplicate')->default(false)->after('type');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_prints', function (Blueprint $table) {
            $table->dropColumn('is_duplicate');
        });
    }
};
