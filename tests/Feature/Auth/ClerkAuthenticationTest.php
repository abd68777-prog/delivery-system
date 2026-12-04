<?php

namespace Tests\Feature\Auth;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

class ClerkAuthenticationTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
    }

    #[Test]
    public function me_returns_the_signed_in_user(): void
    {
        $user = User::factory()->admin()->linked('user_abc')->create([
            'name' => 'سارة',
            'email' => 'sara@example.com',
        ]);

        $this->actingAsClerkUser($user)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertExactJson([
                'id' => $user->id,
                'name' => 'سارة',
                'email' => 'sara@example.com',
                'role' => 'admin',
                'permissions' => array_map(fn (Permission $p) => $p->value, Permission::cases()),
            ]);
    }

    #[Test]
    public function first_sign_in_links_the_clerk_id_by_verified_email(): void
    {
        $user = User::factory()->create(['email' => 'new.driver@example.com', 'name' => null]);

        $this->withClerkToken([
            'sub' => 'user_first',
            'email' => 'New.Driver@Example.com',
            'email_verified' => true,
            'name' => 'أحمد',
        ])
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJson(['id' => $user->id, 'name' => 'أحمد']);

        $this->assertSame('user_first', $user->fresh()->clerk_id);
    }

    #[Test]
    public function a_long_clerk_name_is_cut_to_fit(): void
    {
        $user = User::factory()->create(['email' => 'long@example.com', 'name' => null]);

        $this->withClerkToken(['sub' => 'user_long', 'email' => 'long@example.com', 'email_verified' => true, 'name' => str_repeat('ب', 300)])
            ->getJson('/api/v1/me')
            ->assertOk();

        $this->assertSame(str_repeat('ب', 100), $user->fresh()->name);
    }

    #[Test]
    public function an_unverified_email_is_never_linked(): void
    {
        $user = User::factory()->create(['email' => 'driver@example.com']);

        $this->withClerkToken([
            'sub' => 'user_attacker',
            'email' => 'driver@example.com',
            'email_verified' => false,
        ])
            ->getJson('/api/v1/me')
            ->assertForbidden()
            ->assertExactJson([
                'code' => 'ACCOUNT_NOT_AUTHORIZED',
                'message' => __('errors.ACCOUNT_NOT_AUTHORIZED'),
            ]);

        $this->assertNull($user->fresh()->clerk_id);
    }

    #[Test]
    public function a_token_without_the_email_verified_claim_is_not_linked(): void
    {
        $user = User::factory()->create(['email' => 'driver@example.com']);

        $this->withClerkToken(['sub' => 'user_x', 'email' => 'driver@example.com'])
            ->getJson('/api/v1/me')
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_NOT_AUTHORIZED');

        $this->assertNull($user->fresh()->clerk_id);
    }

    #[Test]
    public function an_email_already_linked_to_another_clerk_user_is_not_relinked(): void
    {
        $user = User::factory()->linked('user_original')->create(['email' => 'driver@example.com']);

        $this->withClerkToken([
            'sub' => 'user_other',
            'email' => 'driver@example.com',
            'email_verified' => true,
        ])
            ->getJson('/api/v1/me')
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_NOT_AUTHORIZED');

        $this->assertSame('user_original', $user->fresh()->clerk_id);
    }

    #[Test]
    public function an_email_not_in_the_list_is_not_authorized(): void
    {
        $this->withClerkToken([
            'sub' => 'user_stranger',
            'email' => 'stranger@example.com',
            'email_verified' => true,
        ])
            ->getJson('/api/v1/me')
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_NOT_AUTHORIZED');

        $this->assertDatabaseCount('users', 0);
    }

    #[Test]
    public function a_deactivated_user_is_rejected_on_every_request(): void
    {
        $user = User::factory()->linked()->inactive()->create();

        foreach (['/api/v1/me', '/api/v1/users'] as $uri) {
            $this->actingAsClerkUser($user)
                ->getJson($uri)
                ->assertForbidden()
                ->assertExactJson([
                    'code' => 'ACCOUNT_INACTIVE',
                    'message' => __('errors.ACCOUNT_INACTIVE'),
                ]);
        }
    }

    #[Test]
    public function a_deactivated_user_is_rejected_on_first_sign_in_too(): void
    {
        User::factory()->inactive()->create(['email' => 'driver@example.com']);

        $this->withClerkToken(['sub' => 'user_new', 'email' => 'driver@example.com', 'email_verified' => true])
            ->getJson('/api/v1/me')
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    }

    #[Test]
    public function requests_without_a_valid_token_are_unauthenticated(): void
    {
        $user = User::factory()->linked('user_abc')->create();

        $tampered = $this->clerkToken(['sub' => 'user_abc']);
        [$header, , $signature] = explode('.', $tampered);
        $forgedPayload = rtrim(strtr(base64_encode(json_encode([
            'iss' => self::CLERK_ISSUER, 'sub' => 'user_abc', 'exp' => time() + 3600,
        ])), '+/', '-_'), '=');

        $cases = [
            'no token' => null,
            'garbage' => 'not-a-jwt',
            'expired' => $this->clerkToken(['sub' => 'user_abc', 'exp' => time() - 120, 'iat' => time() - 180, 'nbf' => time() - 180]),
            'wrong issuer' => $this->clerkToken(['sub' => 'user_abc', 'iss' => 'https://evil.clerk.accounts.dev']),
            'wrong azp' => $this->clerkToken(['sub' => 'user_abc', 'azp' => 'https://evil.example']),
            'never expires' => JWT::encode(
                ['iss' => self::CLERK_ISSUER, 'sub' => 'user_abc', 'azp' => self::FRONTEND_ORIGIN, 'iat' => time()],
                $this->clerkPrivateKey(),
                'RS256',
                'test-kid',
            ),
            'forged payload' => "{$header}.{$forgedPayload}.{$signature}",
            'HS256 with public key' => JWT::encode(
                ['iss' => self::CLERK_ISSUER, 'sub' => 'user_abc', 'exp' => time() + 60],
                $this->clerkPublicKey(),
                'HS256',
            ),
        ];

        foreach ($cases as $case => $token) {
            $this->flushHeaders()->forgetAuthenticatedUser();

            if ($token !== null) {
                $this->withToken($token);
            }

            $this->getJson('/api/v1/me')
                ->assertUnauthorized()
                ->assertExactJson([
                    'code' => 'UNAUTHENTICATED',
                    'message' => __('errors.UNAUTHENTICATED'),
                ]);
        }

        $this->assertSame('user_abc', $user->fresh()->clerk_id);
    }

    #[Test]
    public function a_request_without_an_accept_header_still_gets_a_json_401(): void
    {
        $this->get('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    #[Test]
    public function all_tokens_are_rejected_when_the_issuer_is_not_configured(): void
    {
        $user = User::factory()->linked('user_abc')->create();
        config(['services.clerk.issuer' => null]);

        $this->actingAsClerkUser($user)->getJson('/api/v1/me')->assertUnauthorized();
    }

    #[Test]
    public function tokens_can_be_verified_with_clerks_jwks(): void
    {
        config(['services.clerk.jwt_key' => null]);

        $details = openssl_pkey_get_details(openssl_pkey_get_public($this->clerkPublicKey()));
        $b64url = fn (string $bin) => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');

        Http::preventStrayRequests();
        Http::fake([
            self::CLERK_ISSUER.'/.well-known/jwks.json' => Http::response(['keys' => [[
                'kty' => 'RSA',
                'kid' => 'test-kid',
                'use' => 'sig',
                'alg' => 'RS256',
                'n' => $b64url($details['rsa']['n']),
                'e' => $b64url($details['rsa']['e']),
            ]]]),
        ]);

        $user = User::factory()->linked('user_abc')->create();

        $this->actingAsClerkUser($user)->getJson('/api/v1/me')->assertOk();
        $this->actingAsClerkUser($user)->getJson('/api/v1/me')->assertOk();

        Http::assertSentCount(1); // the key set is cached
    }

    #[Test]
    public function responses_carry_the_server_time(): void
    {
        $this->travelTo('2026-12-02 10:30:00');
        $user = User::factory()->linked()->create(['role' => UserRole::Admin]);

        $this->actingAsClerkUser($user)->getJson('/api/v1/me')
            ->assertHeader('X-Server-Time', now()->toIso8601String());

        $this->flushHeaders()->forgetAuthenticatedUser()->getJson('/api/v1/me')
            ->assertUnauthorized()
            ->assertHeader('X-Server-Time');
    }
}
