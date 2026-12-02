<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Enums\ErrorCode;
use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\UserManagement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * The users screen (SRS §4.3, screen 13), admin only.
 */
class UserManagementTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->admin = User::factory()->admin()->linked()->create();
    }

    #[Test]
    public function an_admin_lists_users(): void
    {
        User::factory()->count(2)->create();

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/users')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonStructure(['data' => [['id', 'name', 'email', 'role', 'is_active', 'has_signed_in', 'created_at']]]);
    }

    #[Test]
    public function an_admin_adds_a_user_by_email_and_role_and_it_is_logged(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->postJson('/api/v1/users', ['email' => '  New.Staff@Example.com ', 'role' => 'staff', 'name' => ' سامر '])
            ->assertCreated()
            ->assertJson(['data' => [
                'email' => 'new.staff@example.com',
                'name' => 'سامر',
                'role' => 'staff',
                'is_active' => true,
                'has_signed_in' => false,
            ]]);

        $user = User::query()->where('email', 'new.staff@example.com')->sole();
        $log = ActivityLog::query()->sole();
        $this->assertSame(EntityType::User, $log->entity_type);
        $this->assertSame($user->id, $log->entity_id);
        $this->assertSame(ActivityEvent::Created, $log->event);
        $this->assertSame($this->admin->id, $log->user_id);
    }

    #[Test]
    public function validation_messages_are_in_arabic(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->actingAsClerkUser($this->admin)
            ->postJson('/api/v1/users', ['email' => 'TAKEN@example.com', 'role' => 'pilot'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonPath('errors.email.0', 'البريد الإلكتروني مستخدم من قبل.')
            ->assertJsonPath('errors.role.0', 'قيمة الدور المختارة غير صالحة.');
    }

    #[Test]
    public function an_admin_edits_the_name_and_role_and_only_the_changes_are_logged(): void
    {
        $user = User::factory()->create(['name' => 'قديم', 'email' => 'staff@example.com']);

        $this->actingAsClerkUser($this->admin)
            ->putJson("/api/v1/users/{$user->id}", ['role' => 'admin', 'name' => 'جديد', 'email' => 'ignored@example.com'])
            ->assertOk()
            ->assertJsonPath('data.name', 'جديد')
            ->assertJsonPath('data.role', 'admin')
            ->assertJsonPath('data.email', 'staff@example.com'); // the email is not editable

        $log = ActivityLog::query()->sole();
        $this->assertSame(ActivityEvent::Updated, $log->event);
        $this->assertSame(['name' => 'قديم', 'role' => 'staff'], $log->before);
        $this->assertSame(['name' => 'جديد', 'role' => 'admin'], $log->after);
    }

    #[Test]
    public function the_role_is_required_when_editing(): void
    {
        $user = User::factory()->create();

        $this->actingAsClerkUser($this->admin)
            ->putJson("/api/v1/users/{$user->id}", ['name' => 'x'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.role.0', 'حقل الدور مطلوب.');
    }

    #[Test]
    public function a_deactivated_users_token_is_refused_immediately(): void
    {
        $staff = User::factory()->linked()->create();

        $this->actingAsClerkUser($staff)->getJson('/api/v1/me')->assertOk();

        $this->actingAsClerkUser($this->admin)
            ->postJson("/api/v1/users/{$staff->id}/deactivate")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        // The same valid Clerk token, right after.
        $this->actingAsClerkUser($staff)
            ->getJson('/api/v1/me')
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');

        $log = ActivityLog::query()->where('event', ActivityEvent::Deactivated)->sole();
        $this->assertSame(['is_active' => true], $log->before);
        $this->assertSame(['is_active' => false], $log->after);
    }

    #[Test]
    public function an_admin_reactivates_a_user(): void
    {
        $staff = User::factory()->linked()->inactive()->create();

        $this->actingAsClerkUser($this->admin)
            ->postJson("/api/v1/users/{$staff->id}/activate")
            ->assertOk()
            ->assertJsonPath('data.is_active', true);

        $this->actingAsClerkUser($staff)->getJson('/api/v1/me')->assertOk();
        $this->assertSame(1, ActivityLog::query()->where('event', ActivityEvent::Activated)->count());
    }

    #[Test]
    public function deactivating_twice_changes_nothing(): void
    {
        $staff = User::factory()->inactive()->create();

        $this->actingAsClerkUser($this->admin)
            ->postJson("/api/v1/users/{$staff->id}/deactivate")
            ->assertOk();

        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function an_admin_cannot_deactivate_themselves(): void
    {
        User::factory()->admin()->create(); // not the last admin, so only the self rule applies

        $this->actingAsClerkUser($this->admin)
            ->postJson("/api/v1/users/{$this->admin->id}/deactivate")
            ->assertConflict()
            ->assertExactJson([
                'message' => 'لا يمكنك إيقاف حسابك بنفسك.',
                'code' => 'SELF_DEACTIVATION',
            ]);

        $this->assertTrue($this->admin->fresh()?->is_active);
    }

    #[Test]
    public function the_last_active_admin_cannot_demote_themselves(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->putJson("/api/v1/users/{$this->admin->id}", ['role' => 'staff'])
            ->assertConflict()
            ->assertExactJson([
                'message' => 'لا يمكن إيقاف آخر حساب مدير فعّال أو تغيير دوره.',
                'code' => 'LAST_ACTIVE_ADMIN',
            ]);

        $this->assertTrue($this->admin->fresh()?->isAdmin());
        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function the_last_active_admin_cannot_be_deactivated(): void
    {
        // Over HTTP the acting admin is itself an active admin, so this guard
        // protects against two admins deactivating each other at the same
        // moment (the active admins are locked). Check the rule in the service.
        $this->actingAs($this->admin);
        $someoneElse = User::factory()->admin()->inactive()->create();

        try {
            app(UserManagement::class)->deactivate($this->admin, $someoneElse);
            $this->fail('Deactivating the last active admin should be refused');
        } catch (ApiException $e) {
            $this->assertSame(ErrorCode::LastActiveAdmin, $e->errorCode);
        }

        $this->assertTrue($this->admin->fresh()?->is_active);
    }

    #[Test]
    public function an_admin_can_demote_themselves_when_another_admin_exists(): void
    {
        User::factory()->admin()->create();

        $this->actingAsClerkUser($this->admin)
            ->putJson("/api/v1/users/{$this->admin->id}", ['role' => 'staff'])
            ->assertOk()
            ->assertJsonPath('data.role', 'staff');
    }

    #[Test]
    public function staff_cannot_use_the_users_screen(): void
    {
        $staff = User::factory()->linked()->create();
        $other = User::factory()->create();

        $requests = [
            ['getJson', '/api/v1/users', []],
            ['postJson', '/api/v1/users', ['email' => 'x@example.com', 'role' => 'staff']],
            ['putJson', "/api/v1/users/{$other->id}", ['role' => 'admin']],
            ['postJson', "/api/v1/users/{$other->id}/deactivate", []],
            ['postJson', "/api/v1/users/{$other->id}/activate", []],
        ];

        foreach ($requests as [$method, $uri, $data]) {
            $this->actingAsClerkUser($staff)->{$method}($uri, $data)
                ->assertForbidden()
                ->assertJsonPath('code', 'FORBIDDEN');
        }

        $this->assertSame(UserRole::Staff, $other->fresh()?->role);
        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function an_unknown_user_returns_not_found(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->postJson('/api/v1/users/999999/deactivate')
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    }
}
