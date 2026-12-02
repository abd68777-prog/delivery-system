<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Captains (SRS §3.1, §3.6). Never deleted: deactivation replaces it,
     * because captains are linked to orders and payments.
     *
     * The status (available / busy / full / absent) is NOT stored: it is
     * computed from today's absence and the number of open orders, which is
     * itself counted from orders with status CAPTAIN_WITH. So it can never
     * disagree with reality.
     */
    public function up(): void
    {
        Schema::create('captains', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('mobile', 20)->unique(); // also used for WhatsApp
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);

            // When the captain's last open order was closed: the queue order
            // for available captains (longest waiting first).
            $table->timestamp('last_freed_at')->nullable();

            // Empty for now; for the captain app later.
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->restrictOnDelete();

            $table->timestamps();

            $table->index(['is_active', 'last_freed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('captains');
    }
};
