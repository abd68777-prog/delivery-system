<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

class BroadcastingAndCorsTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();

        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);

        // Channels were registered on the default (null) driver at boot.
        Broadcast::purge();
        require base_path('routes/channels.php');
    }

    #[Test]
    public function private_channels_authorize_with_the_clerk_bearer_token(): void
    {
        $user = User::factory()->linked()->create();

        $this->actingAsClerkUser($user)
            ->postJson('/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-user.{$user->id}",
            ])
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    #[Test]
    public function a_user_cannot_join_another_users_private_channel(): void
    {
        $user = User::factory()->linked()->create();
        $other = User::factory()->create();

        $this->actingAsClerkUser($user)
            ->postJson('/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-user.{$other->id}",
            ])
            ->assertForbidden();
    }

    #[Test]
    public function admin_and_staff_join_the_office_channel_and_a_deactivated_user_cannot(): void
    {
        foreach ([User::factory()->linked()->create(), User::factory()->admin()->linked()->create()] as $user) {
            $this->actingAsClerkUser($user)
                ->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-office'])
                ->assertOk()
                ->assertJsonStructure(['auth']);
        }

        $deactivated = User::factory()->linked()->inactive()->create();

        $this->actingAsClerkUser($deactivated)
            ->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-office'])
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    }

    #[Test]
    public function broadcasting_auth_requires_a_token(): void
    {
        $this->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-user.1',
        ])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    #[Test]
    public function cors_allows_only_the_frontend_origin(): void
    {
        $preflight = fn (string $origin, string $uri) => $this->call('OPTIONS', $uri, server: [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization',
        ]);

        $preflight(self::FRONTEND_ORIGIN, '/api/v1/me')
            ->assertHeader('Access-Control-Allow-Origin', self::FRONTEND_ORIGIN);

        $preflight(self::FRONTEND_ORIGIN, '/broadcasting/auth')
            ->assertHeader('Access-Control-Allow-Origin', self::FRONTEND_ORIGIN);

        // With a single allowed origin the header always names that origin,
        // so the browser blocks any other site.
        $this->assertNotSame(
            'https://evil.example',
            $preflight('https://evil.example', '/api/v1/me')->headers->get('Access-Control-Allow-Origin'),
        );
    }

    #[Test]
    public function the_frontend_can_read_the_server_time_and_the_file_name(): void
    {
        $user = User::factory()->linked()->create();

        // Content-Disposition: the Excel file name of the report export.
        $this->actingAsClerkUser($user)
            ->getJson('/api/v1/me', ['Origin' => self::FRONTEND_ORIGIN])
            ->assertHeader('Access-Control-Expose-Headers', 'X-Server-Time, Content-Disposition');
    }

    #[Test]
    public function reverb_allows_the_frontend_host(): void
    {
        $this->assertSame(['localhost'], config('reverb.apps.apps.0.allowed_origins'));
    }

    #[Test]
    public function reverb_accepts_a_handshake_carrying_large_cookies(): void
    {
        // Clerk's cookies alone passed the old 10KB limit (413 on the handshake).
        $this->assertGreaterThanOrEqual(65_536, config('reverb.servers.reverb.max_request_size'));
    }
}
