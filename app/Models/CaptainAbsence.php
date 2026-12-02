<?php

namespace App\Models;

use Database\Factories\CaptainAbsenceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A captain's absence for one work day (SRS §3.2). It ends by itself when the
 * next work day starts; "present" keeps the row and fills returned_at.
 *
 * @property int $id
 * @property int $captain_id
 * @property Carbon $work_day
 * @property string|null $note
 * @property int $recorded_by
 * @property Carbon|null $returned_at
 * @property Carbon $created_at
 */
#[Fillable(['captain_id', 'work_day', 'note', 'recorded_by', 'returned_at'])]
class CaptainAbsence extends Model
{
    /** @use HasFactory<CaptainAbsenceFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Captain, $this>
     */
    public function captain(): BelongsTo
    {
        return $this->belongsTo(Captain::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * Still absent: not marked present again.
     */
    public function isOngoing(): bool
    {
        return $this->returned_at === null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'work_day' => 'date:Y-m-d',
            'returned_at' => 'datetime',
        ];
    }
}
