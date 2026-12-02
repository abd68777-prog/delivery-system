<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every invoice print or PDF download (SRS §2.6, §2.9). Any print after the
     * first one for an order is a duplicate ("نسخة مكررة"). Append only.
     */
    public function up(): void
    {
        Schema::create('invoice_prints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->string('type', 10); // print / pdf
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_prints');
    }
};
