<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Captain absences (SRS §3.2, §3.6). Captains are present by default; only
     * absences are recorded. An absence belongs to one work day (which starts
     * at 06:00, not midnight), so it ends by itself when the next work day
     * starts. "Present" keeps the row and fills returned_at.
     */
    public function up(): void
    {
        Schema::create('captain_absences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('captain_id')->constrained('captains')->restrictOnDelete();
            $table->date('work_day');
            $table->string('note', 255)->nullable(); // "sick", "travelling"...
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('returned_at')->nullable();
            $table->timestamps(); // created_at = when the absence was recorded

            // One absence per captain per work day.
            $table->unique(['captain_id', 'work_day']);
            $table->index('work_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('captain_absences');
    }
};
