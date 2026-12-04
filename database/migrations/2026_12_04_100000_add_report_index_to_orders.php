<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The orders report (SRS §4.6) groups the delivered orders of a period by
 * captain and sums their fee and office share. With every column it reads in
 * the index, MySQL answers from the index range alone, without touching the
 * order rows, however long the period. The cancellations report uses its
 * (status, created_at) prefix.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['status', 'created_at', 'captain_id', 'fee', 'office_share'], 'orders_report_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_report_index');
        });
    }
};
