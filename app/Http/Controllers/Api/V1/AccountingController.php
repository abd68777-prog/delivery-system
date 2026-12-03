<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\CancelLastPaymentRequest;
use App\Http\Requests\StorePaymentRequest;
use App\Http\Resources\CaptainAccountDetailResource;
use App\Http\Resources\CaptainAccountResource;
use App\Models\Captain;
use App\Models\CaptainPayment;
use App\Services\BalanceService;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The accounting screens (SRS §4.5, screens 10): admin only. Balances are
 * computed on every read and never cached, so a payment shows at once.
 */
class AccountingController extends Controller
{
    public function __construct(
        private readonly BalanceService $balances,
        private readonly PaymentService $payments,
    ) {}

    /**
     * Every active captain, and a deactivated one while they still owe (or
     * are owed) money. Active first, then by name. Three queries in all.
     */
    public function index(): AnonymousResourceCollection
    {
        Gate::authorize(Permission::AccountingManage->value);

        $captains = $this->balances->withAccount(Captain::query())
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->filter(fn (Captain $captain) => $captain->is_active || $this->balances->balance($captain) !== 0)
            ->values();

        return CaptainAccountResource::collection($captains);
    }

    /**
     * The same numbers and every payment, newest first (cancelled ones too).
     */
    public function show(Captain $captain): CaptainAccountDetailResource
    {
        Gate::authorize(Permission::AccountingManage->value);

        return new CaptainAccountDetailResource($this->forAccount($captain));
    }

    /**
     * 201 with the account after the payment; 200 with the account as it is
     * now when this client_uuid was already used (a retry): nothing is
     * deducted twice.
     */
    public function storePayment(StorePaymentRequest $request, Captain $captain): JsonResponse
    {
        [$payment, $created] = $this->payments->record($captain, $request->amount(), $request->note(), $request->clientUuid(), $request->user());

        $account = Captain::query()->findOrFail($payment->captain_id);

        return (new CaptainAccountDetailResource($this->forAccount($account)))
            ->response()
            ->setStatusCode($created ? 201 : 200);
    }

    /**
     * The account after the cancel: the balance is back and the orders the
     * payment locked are open again.
     */
    public function cancelLastPayment(CancelLastPaymentRequest $request, Captain $captain): CaptainAccountDetailResource
    {
        $this->payments->cancelLast($captain, $request->paymentId(), $request->reason(), $request->user());

        return new CaptainAccountDetailResource($this->forAccount($captain->fresh() ?? $captain));
    }

    private function forAccount(Captain $captain): Captain
    {
        $this->balances->load($captain)->load(['payments' => fn ($query) => $query
            ->with(['receivedBy', 'cancelledBy'])
            ->withCount('lockedOrders')
            ->latest('id')]);

        $captain->payments->each(fn (CaptainPayment $payment) => $payment->setRelation('captain', $captain));

        return $captain;
    }
}
