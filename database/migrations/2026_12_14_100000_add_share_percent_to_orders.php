<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The percentage of the fee the office share was taken at (0-100), kept
     * on the order so a later change to the settings never touches it. Null
     * for a fixed share, and for every order made before percentages.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedTinyInteger('share_percent')->nullable()->after('office_share');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('share_percent');
        });
    }
};
