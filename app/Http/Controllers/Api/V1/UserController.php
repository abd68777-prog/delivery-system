<?php

namespace App\Http\Controllers\Api\V1;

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

        // A manager must not lock themselves out.
        if ($user->is($request->user())
            && ((isset($data['role']) && $data['role'] !== $user->role->value)
                || (isset($data['is_active']) && ! $data['is_active']))) {
            throw ApiException::conflict('CANNOT_MODIFY_SELF');
        }

        $user->update($data);

        return new UserResource($user);
    }
}
