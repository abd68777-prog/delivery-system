<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_creates_an_active_admin_without_a_password(): void
    {
        $this->artisan('app:create-admin', ['email' => ' Boss@Example.com ', '--name' => 'المدير'])
            ->expectsOutputToContain('Admin created: boss@example.com')
            ->assertSuccessful();

        $admin = User::query()->sole();
        $this->assertSame('boss@example.com', $admin->email);
        $this->assertSame('المدير', $admin->name);
        $this->assertSame(UserRole::Admin, $admin->role);
        $this->assertTrue($admin->is_active);
        $this->assertNull($admin->clerk_id);
    }

    #[Test]
    public function it_makes_an_existing_user_an_active_admin(): void
    {
        $user = User::factory()->inactive()->create(['email' => 'staff@example.com']);

        $this->artisan('app:create-admin', ['email' => 'staff@example.com'])
            ->expectsOutputToContain('already existed and is now an active admin')
            ->assertSuccessful();

        $user->refresh();
        $this->assertSame(UserRole::Admin, $user->role);
        $this->assertTrue($user->is_active);
        $this->assertSame(1, User::query()->count());
    }

    #[Test]
    public function it_rejects_an_invalid_email(): void
    {
        $this->artisan('app:create-admin', ['email' => 'not-an-email'])->assertFailed();

        $this->assertSame(0, User::query()->count());
    }
}
