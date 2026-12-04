<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the order last entered the waiting queue (SRS §6, alert 03 "waiting
 * for a captain"): on creation without a captain, and again when it is taken
 * back from its captain. Counting from created_at would raise the alert at
 * once for an order that has just come back to the queue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('queued_at')->nullable()->after('assigned_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('queued_at');
        });
    }
};
