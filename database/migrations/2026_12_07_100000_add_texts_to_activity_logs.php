<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The readable text of the fields that point at another record (a
     * captain's name, an address, "#12"), taken when the line was written:
     * {field: {before: string|null, after: string|null}}. Null for older lines.
     */
    public function up(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->json('texts')->nullable()->after('after');
        });
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropColumn('texts');
        });
    }
};
