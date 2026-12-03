<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\CaptainRequest;
use App\Http\Resources\CaptainDetailResource;
use App\Http\Resources\CaptainResource;
use App\Models\Captain;
use App\Services\BalanceService;
use App\Services\CaptainService;
use App\Services\CaptainStatusService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Captains (SRS §3.1, screens 08 and 09). Both roles read; only the admin
 * (captains.manage) adds, edits, deactivates and reactivates. No delete.
 */
class CaptainController extends Controller
{
    public function __construct(
        private readonly CaptainService $captains,
        private readonly CaptainStatusService $statuses,
        private readonly BalanceService $balances,
    ) {}

    /**
     * Active captains by name. include_inactive=true adds the deactivated
     * ones, for whoever manages captains.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'include_inactive' => ['sometimes', 'boolean'],
        ]);

        $withInactive = $request->boolean('include_inactive')
            && $request->user()?->hasPermission(Permission::CaptainsManage);
        $search = trim((string) $request->input('q', ''));
        $withBalance = $request->user()?->hasPermission(Permission::AccountingManage) === true;

        $captains = $this->statuses->withStatusData(Captain::query())
            ->when($withBalance, fn (Builder $query) => $this->balances->withAccount($query))
            ->when(! $withInactive, fn (Builder $query) => $query->where('is_active', true))
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search) {
                $escaped = addcslashes($search, '%_\\');
                $query->where('name', 'like', "%{$escaped}%")->orWhere('mobile', 'like', "%{$escaped}%");
            }))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        // Number the queue (available captains) when the whole list is shown.
        if ($search === '') {
            $this->statuses->inQueueOrder($captains);
        }

        return CaptainResource::collection($captains);
    }

    /**
     * The assignment picker: available captains in queue order, then busy,
     * then full (selectable=false). No absent or deactivated captain.
     */
    public function selectable(): AnonymousResourceCollection
    {
        return CaptainResource::collection($this->statuses->selectable());
    }

    public function store(CaptainRequest $request): JsonResponse
    {
        $captain = $this->captains->create($request->captain());

        return (new CaptainResource($this->statuses->load($captain)))->response()->setStatusCode(201);
    }

    /**
     * Data, open orders and absence history; the balance for the admin.
     */
    public function show(Request $request, Captain $captain): CaptainDetailResource
    {
        $captain = $this->statuses->load($captain)->load(['absences' => fn ($query) => $query->with('recordedBy')->latest('work_day')]);

        if ($request->user()?->hasPermission(Permission::AccountingManage) === true) {
            $this->balances->load($captain);
        }

        $captain->openOrders->each->setRelation('captain', $captain);

        return new CaptainDetailResource($captain);
    }

    public function update(CaptainRequest $request, Captain $captain): CaptainResource
    {
        return new CaptainResource($this->statuses->load($this->captains->update($captain, $request->captain())));
    }

    public function deactivate(Captain $captain): CaptainResource
    {
        Gate::authorize(Permission::CaptainsManage->value);

        return new CaptainResource($this->statuses->load($this->captains->deactivate($captain)));
    }

    public function activate(Captain $captain): CaptainResource
    {
        Gate::authorize(Permission::CaptainsManage->value);

        return new CaptainResource($this->statuses->load($this->captains->activate($captain)));
    }
}
