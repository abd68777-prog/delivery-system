<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The activity log (SRS §4.8, §4.9): append only, nobody edits or deletes
     * from it, not even the admin. So there is no updated_at.
     */
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();

            // The entity: order, customer, address, captain, absence, payment,
            // settings, cancel_reason, user (openapi: EntityType).
            $table->string('entity_type', 50);
            $table->unsignedBigInteger('entity_id')->nullable();

            // Denormalized so the admin can filter the log by order number.
            $table->unsignedBigInteger('order_number')->nullable();

            // created, updated, assigned, delivered... (openapi: ActivityEvent)
            $table->string('event', 50);

            // Only the fields that changed.
            $table->json('before')->nullable();
            $table->json('after')->nullable();

            // Who did it; null for system actions (e.g. absences ending with the work day).
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['entity_type', 'entity_id']);
            $table->index('user_id');
            $table->index('created_at');
            $table->index('order_number');
            $table->index('event');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};
