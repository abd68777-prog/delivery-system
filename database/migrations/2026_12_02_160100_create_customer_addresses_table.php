<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Customer addresses (SRS §2.1, §2.9): free text with an optional label,
     * unlimited per customer. "Deleting" one only hides it, because old orders
     * keep pointing at it. The last used address is shown first.
     */
    public function up(): void
    {
        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('label', 50)->nullable(); // home, work...
            $table->string('text', 500);
            $table->boolean('is_hidden')->default(false);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            // The address picker: a customer's visible addresses, last used first.
            $table->index(['customer_id', 'is_hidden', 'last_used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_addresses');
    }
};
