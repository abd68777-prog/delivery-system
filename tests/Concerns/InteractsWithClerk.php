<?php

namespace Tests\Concerns;

use App\Models\User;
use Firebase\JWT\JWT;

/**
 * Signs Clerk-like session tokens with a test-only RSA key
 * (tests/Fixtures/clerk), so the real verification code runs in tests.
 */
trait InteractsWithClerk
{
    protected const CLERK_ISSUER = 'https://test-app.clerk.accounts.dev';

    protected const FRONTEND_ORIGIN = 'http://localhost:3000';

    protected function setUpClerk(): void
    {
        config([
            'services.clerk.issuer' => self::CLERK_ISSUER,
            'services.clerk.jwt_key' => $this->clerkPublicKey(),
            'services.clerk.authorized_parties' => [self::FRONTEND_ORIGIN],
        ]);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    protected function clerkToken(array $claims = []): string
    {
        $now = time();

        $payload = array_merge([
            'iss' => self::CLERK_ISSUER,
            'sub' => 'user_test',
            'azp' => self::FRONTEND_ORIGIN,
            'iat' => $now,
            'nbf' => $now - 5,
            'exp' => $now + 60,
        ], $claims);

        return JWT::encode($payload, $this->clerkPrivateKey(), 'RS256', 'test-kid');
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    protected function withClerkToken(array $claims = []): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withToken($this->clerkToken($claims));
    }

    protected function actingAsClerkUser(User $user): static
    {
        return $this->withClerkToken(['sub' => $user->clerk_id]);
    }

    /**
     * The app instance is shared between requests in a test, and the guard
     * caches the user it resolved. Forget it so each request is authenticated
     * from its own token, as in production.
     */
    protected function forgetAuthenticatedUser(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    protected function clerkPrivateKey(): string
    {
        return file_get_contents(base_path('tests/Fixtures/clerk/test-private.pem'));
    }

    protected function clerkPublicKey(): string
    {
        return file_get_contents(base_path('tests/Fixtures/clerk/test-public.pem'));
    }
}
