<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Customers (SRS §2.1, §2.9): one normalized mobile per customer ("09…").
     * Never deleted, because orders point at them.
     */
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('mobile', 20)->unique();

            // Empty for now; for the customer app later.
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->restrictOnDelete();

            $table->timestamps(); // created_at = when the customer was added

            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
