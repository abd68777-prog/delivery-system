<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\CancelReasonRequest;
use App\Http\Resources\CancelReasonResource;
use App\Models\CancelReason;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Cancellation reasons (SRS §2.5): listed for the cancel picker, managed from
 * the settings. Never deleted: deactivating hides a reason from the picker
 * and keeps it on old orders.
 */
class CancelReasonController extends Controller
{
    public function __construct(private readonly ActivityLogger $logger) {}

    /**
     * Active reasons by default. Only whoever manages the settings can ask
     * for the inactive ones too (active_only=false).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $activeOnly = $request->boolean('active_only', true)
            || ! $request->user()?->hasPermission(Permission::SettingsManage);

        return CancelReasonResource::collection(
            CancelReason::query()
                ->when($activeOnly, fn ($query) => $query->where('is_active', true))
                ->orderBy('id')
                ->get(),
        );
    }

    public function store(CancelReasonRequest $request): JsonResponse
    {
        $reason = DB::transaction(function () use ($request) {
            $reason = CancelReason::create($request->reason());
            $this->logger->logCreated($reason);

            return $reason;
        });

        return (new CancelReasonResource($reason->refresh()))->response()->setStatusCode(201);
    }

    public function update(CancelReasonRequest $request, CancelReason $reason): CancelReasonResource
    {
        DB::transaction(function () use ($request, $reason) {
            $reason->update($request->reason());
            $this->logger->logChanges($reason);
        });

        return new CancelReasonResource($reason);
    }
}
