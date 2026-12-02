<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->manager = User::factory()->admin()->linked()->create();
    }

    #[Test]
    public function a_manager_adds_a_user_by_email_and_role(): void
    {
        $this->actingAsClerkUser($this->manager)
            ->postJson('/api/v1/users', ['email' => '  New.Driver@Example.com ', 'role' => 'staff'])
            ->assertCreated()
            ->assertJson(['data' => [
                'email' => 'new.driver@example.com',
                'role' => 'staff',
                'is_active' => true,
                'has_signed_in' => false,
            ]]);

        $this->assertDatabaseHas('users', ['email' => 'new.driver@example.com', 'clerk_id' => null]);
    }

    #[Test]
    public function validation_messages_are_in_arabic(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->actingAsClerkUser($this->manager)
            ->postJson('/api/v1/users', ['email' => 'TAKEN@example.com', 'role' => 'pilot'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'البريد الإلكتروني مستخدم من قبل.')
            ->assertJsonPath('errors.role.0', 'قيمة الدور المختارة غير صالحة.')
            ->assertJsonPath('message', 'البريد الإلكتروني مستخدم من قبل. (وخطأ آخر)');

        $this->actingAsClerkUser($this->manager)
            ->postJson('/api/v1/users', [])
            ->assertJsonPath('errors.email.0', 'حقل البريد الإلكتروني مطلوب.');
    }

    #[Test]
    public function staff_cannot_manage_users(): void
    {
        $staff = User::factory()->linked()->create();

        $this->actingAsClerkUser($staff)->getJson('/api/v1/users')
            ->assertForbidden()
            ->assertExactJson(['code' => 'FORBIDDEN', 'message' => __('errors.FORBIDDEN')]);

        $this->actingAsClerkUser($staff)->postJson('/api/v1/users', ['email' => 'x@example.com', 'role' => 'staff'])
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'x@example.com']);
    }

    #[Test]
    public function a_manager_lists_users(): void
    {
        User::factory()->count(2)->create();

        $this->actingAsClerkUser($this->manager)
            ->getJson('/api/v1/users')
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    #[Test]
    public function a_deactivated_user_loses_access_immediately(): void
    {
        $driver = User::factory()->linked()->create();

        $this->actingAsClerkUser($this->manager)
            ->patchJson("/api/v1/users/{$driver->id}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->actingAsClerkUser($driver)
            ->getJson('/api/v1/me')
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    }

    #[Test]
    public function a_manager_cannot_deactivate_themselves(): void
    {
        $this->actingAsClerkUser($this->manager)
            ->patchJson("/api/v1/users/{$this->manager->id}", ['is_active' => false])
            ->assertConflict()
            ->assertExactJson([
                'code' => 'CANNOT_MODIFY_SELF',
                'message' => 'لا يمكنك تغيير دورك أو إيقاف حسابك بنفسك.',
            ]);

        $this->assertTrue($this->manager->fresh()->is_active);
    }

    #[Test]
    public function an_unknown_user_returns_not_found_with_a_code(): void
    {
        $this->actingAsClerkUser($this->manager)
            ->patchJson('/api/v1/users/999', ['is_active' => false])
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    }
}
