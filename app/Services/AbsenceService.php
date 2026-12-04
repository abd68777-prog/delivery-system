<?php

namespace App\Services;

use App\Enums\ActivityEvent;
use App\Enums\ErrorCode;
use App\Enums\OrderStatus;
use App\Events\CaptainStatusChanged;
use App\Exceptions\ApiException;
use App\Models\Captain;
use App\Models\CaptainAbsence;
use App\Models\Order;
use App\Models\User;
use App\Support\WorkDay;
use Illuminate\Support\Facades\DB;

/**
 * "Absent today" and "present" (SRS §3.2, §3.6). Captains are present by
 * default; only absences are stored, one per captain per work day.
 *
 * There is no scheduled job to bring absent captains back: an absence only
 * counts while its work_day is the current work day, so it ends by itself
 * when the next work day starts (06:00), not at midnight.
 */
class AbsenceService
{
    public function __construct(
        private readonly ActivityLogger $logger,
        private readonly WorkDay $workDay,
    ) {}

    /**
     * Record the captain absent for the current work day. Refused for a
     * deactivated captain, one with an open order, or one already absent.
     * Marking absent again after "present" on the same day reopens that
     * day's absence.
     */
    public function markAbsent(Captain $captain, User $by, ?string $note = null): CaptainAbsence
    {
        return DB::transaction(function () use ($captain, $by, $note) {
            // The same lock as assignment and deactivation, so no order can be
            // given to the captain while they are being marked absent.
            $locked = Captain::query()->lockForUpdate()->findOrFail($captain->id);

            if (! $locked->is_active) {
                throw new ApiException(ErrorCode::CaptainInactive, context: ['captain_id' => $locked->id]);
            }

            $hasOpenOrder = Order::query()
                ->where('captain_id', $locked->id)
                ->where('status', OrderStatus::CaptainWith)
                ->exists();

            if ($hasOpenOrder) {
                throw new ApiException(ErrorCode::CaptainHasOpenOrder, context: ['captain_id' => $locked->id]);
            }

            $today = $this->workDay->current()->toDateString();
            $absence = CaptainAbsence::query()
                ->where('captain_id', $locked->id)
                ->where('work_day', $today)
                ->first();

            if ($absence?->isOngoing()) {
                throw new ApiException(ErrorCode::CaptainAlreadyAbsent, context: ['captain_id' => $locked->id]);
            }

            if ($absence !== null) {
                $absence->update(['returned_at' => null, 'note' => $note, 'recorded_by' => $by->id]);
                $this->logger->logChanges($absence, ActivityEvent::Absent);
                event(new CaptainStatusChanged($locked->id));

                return $absence;
            }

            $absence = CaptainAbsence::create([
                'captain_id' => $locked->id,
                'work_day' => $today,
                'note' => $note,
                'recorded_by' => $by->id,
            ]);
            $this->logger->log($absence, ActivityEvent::Absent, null, [
                'captain_id' => $locked->id,
                'work_day' => $today,
                'note' => $note,
            ]);
            event(new CaptainStatusChanged($locked->id));

            return $absence;
        });
    }

    /**
     * The captain came back: available again. The absence stays on record
     * with the time they returned.
     */
    public function markPresent(Captain $captain): CaptainAbsence
    {
        return DB::transaction(function () use ($captain) {
            $absence = CaptainAbsence::query()
                ->where('captain_id', $captain->id)
                ->where('work_day', $this->workDay->current()->toDateString())
                ->whereNull('returned_at')
                ->lockForUpdate()
                ->first()
                ?? throw new ApiException(ErrorCode::CaptainNotAbsent, context: ['captain_id' => $captain->id]);

            $absence->update(['returned_at' => now()]);
            $this->logger->logChanges($absence, ActivityEvent::Present);
            event(new CaptainStatusChanged($absence->captain_id));

            return $absence;
        });
    }
}
