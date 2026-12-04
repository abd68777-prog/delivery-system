<?php

namespace App\Services;

use App\Enums\ActivityEvent;
use App\Enums\ErrorCode;
use App\Enums\OrderStatus;
use App\Events\CaptainStatusChanged;
use App\Exceptions\ApiException;
use App\Models\Captain;
use App\Models\Order;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Adding, editing, deactivating and reactivating captains (SRS §3.1), admin
 * only. Never deleted: a deactivated captain leaves the pickers and stays in
 * reports and accounting.
 */
class CaptainService
{
    public function __construct(private readonly ActivityLogger $logger) {}

    /**
     * A new captain is present and available at once.
     *
     * @param  array{name: string, mobile: string, notes?: string|null}  $data
     */
    public function create(array $data): Captain
    {
        $this->ensureMobileIsFree($data['mobile']);

        return $this->refusingTakenMobile($data['mobile'], fn () => DB::transaction(function () use ($data) {
            $captain = Captain::create($data + ['is_active' => true]);
            $this->logger->logCreated($captain->refresh());
            event(new CaptainStatusChanged($captain->id));

            return $captain;
        }));
    }

    /**
     * @param  array{name: string, mobile: string, notes?: string|null}  $data
     */
    public function update(Captain $captain, array $data): Captain
    {
        $this->ensureMobileIsFree($data['mobile'], $captain);

        return $this->refusingTakenMobile($data['mobile'], fn () => DB::transaction(function () use ($captain, $data) {
            $captain->update($data);
            $this->logger->logChanges($captain);

            if ($captain->wasChanged()) {
                event(new CaptainStatusChanged($captain->id));
            }

            return $captain;
        }));
    }

    /**
     * Only without an open order. The captain row is locked, so an assignment
     * running at the same moment (which locks it too) cannot slip in between.
     */
    public function deactivate(Captain $captain): Captain
    {
        return DB::transaction(function () use ($captain) {
            $locked = Captain::query()->lockForUpdate()->findOrFail($captain->id);

            if (! $locked->is_active) {
                return $locked;
            }

            $hasOpenOrder = Order::query()
                ->where('captain_id', $locked->id)
                ->where('status', OrderStatus::CaptainWith)
                ->exists();

            if ($hasOpenOrder) {
                throw new ApiException(ErrorCode::CaptainHasOpenOrder, context: ['captain_id' => $locked->id]);
            }

            $locked->update(['is_active' => false]);
            $this->logger->logChanges($locked, ActivityEvent::Deactivated);
            event(new CaptainStatusChanged($locked->id));

            return $locked;
        });
    }

    public function activate(Captain $captain): Captain
    {
        return DB::transaction(function () use ($captain) {
            $locked = Captain::query()->lockForUpdate()->findOrFail($captain->id);

            if ($locked->is_active) {
                return $locked;
            }

            $locked->update(['is_active' => true]);
            $this->logger->logChanges($locked, ActivityEvent::Activated);
            event(new CaptainStatusChanged($locked->id));

            return $locked;
        });
    }

    private function ensureMobileIsFree(string $mobile, ?Captain $except = null): void
    {
        $owner = Captain::query()
            ->where('mobile', $mobile)
            ->when($except, fn ($query) => $query->whereKeyNot($except->getKey()))
            ->first();

        if ($owner !== null) {
            throw $this->mobileTaken($owner);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $save
     * @return T
     */
    private function refusingTakenMobile(string $mobile, callable $save): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException $e) {
            $owner = Captain::query()->where('mobile', $mobile)->first();

            throw $owner === null ? $e : $this->mobileTaken($owner);
        }
    }

    private function mobileTaken(Captain $owner): ApiException
    {
        return new ApiException(
            ErrorCode::CaptainMobileTaken,
            context: ['captain_id' => $owner->id],
            replace: ['name' => $owner->name],
        );
    }
}
