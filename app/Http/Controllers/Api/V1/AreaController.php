<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\AreaRequest;
use App\Http\Resources\AreaResource;
use App\Models\Area;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Delivery areas: listed for the address picker, managed from the settings.
 * Never deleted: deactivating hides an area from the picker and keeps it on
 * old addresses and orders.
 */
class AreaController extends Controller
{
    public function __construct(private readonly ActivityLogger $logger) {}

    /**
     * Active areas by name by default. Only whoever manages the settings can
     * ask for the inactive ones too (active_only=false).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $activeOnly = $request->boolean('active_only', true)
            || ! $request->user()?->hasPermission(Permission::SettingsManage);

        return AreaResource::collection(
            Area::query()
                ->when($activeOnly, fn ($query) => $query->where('is_active', true))
                ->orderBy('name')
                ->get(),
        );
    }

    public function store(AreaRequest $request): JsonResponse
    {
        $area = DB::transaction(function () use ($request) {
            $area = Area::create($request->area());
            $this->logger->logCreated($area);

            return $area;
        });

        return (new AreaResource($area->refresh()))->response()->setStatusCode(201);
    }

    public function update(AreaRequest $request, Area $area): AreaResource
    {
        DB::transaction(function () use ($request, $area) {
            $area->update($request->area());
            $this->logger->logChanges($area);
        });

        return new AreaResource($area);
    }
}
