<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The orders table filters «modified fee / share / either» (screen 04).
 * Without indexes the filter and its count scan every order (measured on
 * 200k orders: a full scan, growing with the table). "Either" is a virtual
 * generated column with its own index, because OR over two indexes merges
 * and sorts every modified order (measured: 40 ms vs well under 1 ms).
 * Each index also carries the id, so the newest first page reads in index
 * order. The database keeps is_modified in step; the code never writes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('is_modified')->virtualAs('fee_modified or share_modified')->after('share_modified');

            $table->index('fee_modified');
            $table->index('share_modified');
            $table->index('is_modified');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['fee_modified']);
            $table->dropIndex(['share_modified']);
            $table->dropIndex(['is_modified']);
            $table->dropColumn('is_modified');
        });
    }
};
