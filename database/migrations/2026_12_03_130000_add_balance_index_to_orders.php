<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The captain's balance is computed on every read, never stored (SRS §4.5):
 * the sum of office_share over their DELIVERED orders. With office_share in
 * the (status, captain_id) index the sum and the count are read from the
 * index alone, without touching the order rows, however many years of
 * orders there are. The old index is a prefix of the new one, so the queue
 * and dashboard queries keep using it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['status', 'captain_id', 'office_share']);
            $table->dropIndex(['status', 'captain_id']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['status', 'captain_id']);
            $table->dropIndex(['status', 'captain_id', 'office_share']);
        });
    }
};
