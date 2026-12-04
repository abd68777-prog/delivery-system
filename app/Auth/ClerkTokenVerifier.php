<?php

namespace App\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * Verifies a Clerk session token (RS256 JWT) and returns its claims.
 */
class ClerkTokenVerifier
{
    private const JWKS_CACHE_KEY = 'clerk:jwks';

    /**
     * @return array<string, mixed>|null The claims, or null when the token is not valid.
     */
    public function verify(string $token): ?array
    {
        $issuer = rtrim((string) config('services.clerk.issuer'), '/');

        if ($issuer === '') {
            Log::error('CLERK_ISSUER is not configured; rejecting all tokens.');

            return null;
        }

        $claims = $this->decode($token, $issuer);

        // A token must expire: php-jwt checks "exp" only when it is there.
        if ($claims === null
            || ! is_int($claims['exp'] ?? null)
            || ($claims['iss'] ?? null) !== $issuer
            || ! is_string($claims['sub'] ?? null)
            || $claims['sub'] === '') {
            return null;
        }

        $parties = config('services.clerk.authorized_parties', []);

        if (isset($claims['azp']) && $parties !== [] && ! in_array($claims['azp'], $parties, true)) {
            return null;
        }

        return $claims;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $token, string $issuer): ?array
    {
        JWT::$leeway = (int) config('services.clerk.leeway', 5);

        try {
            return (array) JWT::decode($token, $this->keys($issuer));
        } catch (UnexpectedValueException $e) {
            // Clerk rotated its signing key: refresh the cached JWKS once and retry.
            if ($this->usesJwks() && str_contains($e->getMessage(), '"kid"')) {
                Cache::forget(self::JWKS_CACHE_KEY);

                try {
                    return (array) JWT::decode($token, $this->keys($issuer));
                } catch (UnexpectedValueException|\DomainException|\InvalidArgumentException) {
                    return null;
                }
            }

            return null;
        } catch (\DomainException|\InvalidArgumentException) {
            // Malformed token or unsupported algorithm.
            return null;
        }
    }

    /**
     * @return Key|array<string, Key>
     */
    private function keys(string $issuer): Key|array
    {
        if (! $this->usesJwks()) {
            // Allow the PEM to be stored on one line with literal "\n".
            $pem = str_replace('\n', "\n", (string) config('services.clerk.jwt_key'));

            return new Key($pem, 'RS256');
        }

        $jwks = Cache::remember(
            self::JWKS_CACHE_KEY,
            (int) config('services.clerk.jwks_cache_ttl', 3600),
            fn () => Http::connectTimeout(3)
                ->timeout(5)
                ->retry([100, 500])
                ->get($issuer.'/.well-known/jwks.json')
                ->throw()
                ->json(),
        );

        return JWK::parseKeySet($jwks, 'RS256');
    }

    private function usesJwks(): bool
    {
        return blank(config('services.clerk.jwt_key'));
    }
}
