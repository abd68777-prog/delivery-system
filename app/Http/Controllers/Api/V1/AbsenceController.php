<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\MarkAbsentRequest;
use App\Http\Resources\CaptainResource;
use App\Models\Captain;
use App\Services\AbsenceService;
use App\Services\CaptainStatusService;
use Illuminate\Support\Facades\Gate;

/**
 * Absent / present (SRS §3.2), for both roles (absences.manage). Both return
 * the captain with the new status.
 */
class AbsenceController extends Controller
{
    public function __construct(
        private readonly AbsenceService $absences,
        private readonly CaptainStatusService $statuses,
    ) {}

    public function absent(MarkAbsentRequest $request, Captain $captain): CaptainResource
    {
        $this->absences->markAbsent($captain, $request->user(), $request->note());

        return new CaptainResource($this->statuses->load($captain->refresh()));
    }

    public function present(Captain $captain): CaptainResource
    {
        Gate::authorize(Permission::AbsencesManage->value);

        $this->absences->markPresent($captain);

        return new CaptainResource($this->statuses->load($captain->refresh()));
    }
}
