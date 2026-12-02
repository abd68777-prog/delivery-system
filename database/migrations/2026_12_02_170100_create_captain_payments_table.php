<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Payments a captain hands to the office (SRS §4.5, §4.9).
     *
     * The balance is NOT stored anywhere: it is the sum of office shares of the
     * captain's DELIVERED orders minus the sum of non-cancelled payments.
     * A payment is never deleted; a mistaken one is cancelled and stays in the
     * history, struck through.
     */
    public function up(): void
    {
        Schema::create('captain_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('captain_id')->constrained('captains')->restrictOnDelete();
            $table->unsignedInteger('amount'); // new Syrian pounds, whole numbers
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->string('note', 500)->nullable();

            $table->boolean('is_cancelled')->default(false);
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();

            $table->timestamps(); // created_at = when the payment was received

            $table->index(['captain_id', 'is_cancelled']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('captain_payments');
    }
};
