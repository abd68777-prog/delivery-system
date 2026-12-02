<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\FirstManagerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FirstManagerSeederTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_creates_the_first_manager_once(): void
    {
        config(['auth.first_manager' => ['email' => 'Boss@Example.com', 'name' => 'المدير']]);

        $this->seed(FirstManagerSeeder::class);
        $this->seed(FirstManagerSeeder::class);

        $this->assertDatabaseCount('users', 1);

        $manager = User::query()->sole();
        $this->assertSame('boss@example.com', $manager->email);
        $this->assertSame(UserRole::Manager, $manager->role);
        $this->assertTrue($manager->is_active);
        $this->assertNull($manager->clerk_id);
    }

    #[Test]
    public function it_does_nothing_without_an_email(): void
    {
        config(['auth.first_manager.email' => null]);

        $this->seed(FirstManagerSeeder::class);

        $this->assertDatabaseCount('users', 0);
    }
}
