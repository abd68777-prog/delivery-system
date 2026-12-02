<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class UserController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', User::class);

        return UserResource::collection(User::query()->orderBy('email')->get());
    }

    /**
     * Add a user by email + role. They can sign in with Clerk using that email.
     */
    public function store(StoreUserRequest $request): JsonResponse
    {
        $user = User::create($request->validated());

        return (new UserResource($user))->response()->setStatusCode(201);
    }

    /**
     * Change a user's role or (de)activate them.
     */
    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        $data = $request->validated();
        $deactivating = isset($data['is_active']) && ! $data['is_active'];
        $demoting = isset($data['role']) && $data['role'] !== UserRole::Admin->value;

        // Never lock the system: an admin can't deactivate themselves, and the
        // last active admin can't be deactivated or demoted (SRS 4.3).
        if ($deactivating && $user->is($request->user())) {
            throw new ApiException(ErrorCode::SelfDeactivation);
        }

        if (($deactivating || $demoting) && $user->isAdmin() && $user->is_active && $this->isLastActiveAdmin($user)) {
            throw new ApiException(ErrorCode::LastActiveAdmin);
        }

        $user->update($data);

        return new UserResource($user);
    }

    private function isLastActiveAdmin(User $user): bool
    {
        return ! User::query()
            ->where('role', UserRole::Admin)
            ->where('is_active', true)
            ->whereKeyNot($user->getKey())
            ->exists();
    }
}
