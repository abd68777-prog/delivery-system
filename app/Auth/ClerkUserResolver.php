<?php

namespace App\Auth;

use App\Enums\ErrorCode;
use App\Exceptions\ApiException;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Resolves the authenticated user for the "clerk" guard.
 *
 * - No / invalid token            -> null (401 UNAUTHENTICATED)
 * - Token valid, user not in list -> 403 ACCOUNT_NOT_AUTHORIZED
 * - User deactivated              -> 403 ACCOUNT_INACTIVE (checked on every request)
 *
 * On first sign-in the Clerk user id is linked to our user by the *verified*
 * email from the token. An unverified email is never used for linking.
 */
class ClerkUserResolver
{
    /** The users.name limit of the users screen (StoreUserRequest). */
    private const NAME_LENGTH = 100;

    public function __construct(private readonly ClerkTokenVerifier $verifier) {}

    public function __invoke(Request $request): ?User
    {
        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            return null;
        }

        $claims = $this->verifier->verify($token);

        if ($claims === null) {
            return null;
        }

        $user = User::query()->where('clerk_id', $claims['sub'])->first()
            ?? $this->linkByVerifiedEmail($claims);

        if ($user === null) {
            throw new ApiException(ErrorCode::AccountNotAuthorized);
        }

        if (! $user->is_active) {
            throw new ApiException(ErrorCode::AccountInactive);
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function linkByVerifiedEmail(array $claims): ?User
    {
        $email = $claims['email'] ?? null;
        $verified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if (! is_string($email) || trim($email) === '' || $verified !== true) {
            return null;
        }

        return DB::transaction(function () use ($claims, $email): ?User {
            $user = User::query()
                ->whereNull('clerk_id')
                ->where('email', Str::lower(trim($email)))
                ->lockForUpdate()
                ->first();

            if ($user === null) {
                return null;
            }

            $user->clerk_id = $claims['sub'];

            if (blank($user->name) && is_string($claims['name'] ?? null) && trim($claims['name']) !== '') {
                $user->name = mb_substr(trim($claims['name']), 0, self::NAME_LENGTH);
            }

            $user->save();

            return $user;
        });
    }
}
