<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Delivery areas, managed from the settings and picked for each address,
     * so the orders can be counted per area. Never deleted: deactivating
     * hides an area from the picker and keeps it on old addresses and orders.
     *
     * The order keeps its own copy of the address's area (like address_text):
     * editing the address later never moves old orders to another area.
     */
    public function up(): void
    {
        Schema::create('areas', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('customer_addresses', function (Blueprint $table) {
            $table->foreignId('area_id')->nullable()->after('text')->constrained('areas')->restrictOnDelete();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('area_id')->nullable()->after('address_text')->constrained('areas')->restrictOnDelete();
            // Orders per area for a period (GET /stats).
            $table->index(['created_at', 'area_id'], 'orders_area_stats_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_area_stats_index');
            $table->dropConstrainedForeignId('area_id');
        });

        Schema::table('customer_addresses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('area_id');
        });

        Schema::dropIfExists('areas');
    }
};
