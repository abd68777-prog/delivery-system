<?php

namespace App\Services;

use App\Enums\ActivityEvent;
use App\Enums\ErrorCode;
use App\Enums\UserRole;
use App\Events\UserDeactivated;
use App\Exceptions\ApiException;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The users screen (SRS §4.3, screen 13): add, edit, deactivate, activate.
 *
 * Users sign in with Clerk, so no password is ever stored or set here.
 * Every change is logged in the same transaction. The system can never be
 * locked: the last active admin can't be deactivated or demoted, and an
 * admin can't deactivate themselves.
 */
class UserManagement
{
    public function __construct(private readonly ActivityLogger $logger) {}

    /**
     * @param  array{email: string, role: string, name?: string|null}  $data
     */
    public function create(array $data): User
    {
        return DB::transaction(function () use ($data) {
            $user = User::create($data);
            $this->logger->logCreated($user);

            return $user;
        });
    }

    /**
     * @param  array{role: string, name?: string|null}  $data
     */
    public function update(User $user, array $data): User
    {
        return DB::transaction(function () use ($user, $data) {
            $user = $this->lock($user);

            if ($data['role'] !== UserRole::Admin->value && $user->isAdmin() && $user->is_active) {
                $this->ensureAnotherActiveAdmin($user);
            }

            $user->update($data);
            $this->logger->logChanges($user);

            return $user;
        });
    }

    /**
     * Deactivated users are rejected on their very next request, on every device.
     */
    public function deactivate(User $user, User $by): User
    {
        if ($user->is($by)) {
            throw new ApiException(ErrorCode::SelfDeactivation);
        }

        return DB::transaction(function () use ($user) {
            $user = $this->lock($user);

            if (! $user->is_active) {
                return $user;
            }

            if ($user->isAdmin()) {
                $this->ensureAnotherActiveAdmin($user);
            }

            $user->update(['is_active' => false]);
            $this->logger->logChanges($user, ActivityEvent::Deactivated);
            event(new UserDeactivated($user->id));

            return $user;
        });
    }

    public function activate(User $user): User
    {
        return DB::transaction(function () use ($user) {
            $user = $this->lock($user);

            if ($user->is_active) {
                return $user;
            }

            $user->update(['is_active' => true]);
            $this->logger->logChanges($user, ActivityEvent::Activated);

            return $user;
        });
    }

    /**
     * Locks the active admins, so two requests can't remove the last two
     * admins at the same moment.
     */
    private function ensureAnotherActiveAdmin(User $user): void
    {
        $others = User::query()
            ->where('role', UserRole::Admin)
            ->where('is_active', true)
            ->whereKeyNot($user->getKey())
            ->lockForUpdate()
            ->count();

        if ($others === 0) {
            throw new ApiException(ErrorCode::LastActiveAdmin);
        }
    }

    private function lock(User $user): User
    {
        return User::query()->lockForUpdate()->findOrFail($user->getKey());
    }
}
