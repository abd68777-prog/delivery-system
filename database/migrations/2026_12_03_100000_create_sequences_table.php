<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Gap-free counters (the order number, SRS §2.2). The row is locked while
     * the next value is taken, inside the transaction that saves the record,
     * so two devices never get the same number and a refused save gives its
     * number back.
     */
    public function up(): void
    {
        Schema::create('sequences', function (Blueprint $table) {
            $table->string('name', 50)->primary();
            $table->unsignedBigInteger('value')->default(0);
        });

        // The order counter, after any existing order.
        DB::table('sequences')->insert([
            'name' => 'orders',
            'value' => (int) DB::table('orders')->max('number'),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('sequences');
    }
};
