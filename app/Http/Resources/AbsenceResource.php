<?php

namespace App\Http\Resources;

use App\Models\CaptainAbsence;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CaptainAbsence
 */
class AbsenceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'captain_id' => $this->captain_id,
            'work_day' => $this->work_day->toDateString(),
            'note' => $this->note,
            // recorded_by is NOT NULL with a foreign key: always a user.
            'recorded_by' => [
                'id' => $this->recordedBy->id,
                'name' => $this->recordedBy->name,
            ],
            'recorded_at' => $this->created_at,
            'returned_at' => $this->returned_at,
        ];
    }
}
