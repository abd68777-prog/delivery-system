<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\UserManagement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The users screen, admin only (SRS §4.3, screen 13).
 */
class UserController extends Controller
{
    public function __construct(private readonly UserManagement $users) {}

    public function index(): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', User::class);

        return UserResource::collection(User::query()->orderBy('email')->get());
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        /** @var array{email: string, role: string, name?: string|null} $data */
        $data = $request->validated();

        return (new UserResource($this->users->create($data)))->response()->setStatusCode(201);
    }

    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        /** @var array{role: string, name?: string|null} $data */
        $data = $request->validated();

        return new UserResource($this->users->update($user, $data));
    }

    public function deactivate(Request $request, User $user): UserResource
    {
        Gate::authorize('update', $user);

        return new UserResource($this->users->deactivate($user, $request->user()));
    }

    public function activate(User $user): UserResource
    {
        Gate::authorize('update', $user);

        return new UserResource($this->users->activate($user));
    }
}
