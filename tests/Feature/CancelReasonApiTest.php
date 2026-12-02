<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Models\ActivityLog;
use App\Models\CancelReason;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * Cancellation reasons (SRS §2.5): the picker for everyone, managed by the admin.
 */
class CancelReasonApiTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $admin;

    private User $staff;

    private CancelReason $active;

    private CancelReason $inactive;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->admin = User::factory()->admin()->linked()->create();
        $this->staff = User::factory()->linked()->create();
        $this->active = CancelReason::create(['text' => 'الزبون ألغى']);
        $this->inactive = CancelReason::create(['text' => 'سبب قديم', 'is_active' => false]);
    }

    #[Test]
    public function the_picker_lists_active_reasons_only(): void
    {
        foreach ([$this->admin, $this->staff] as $user) {
            $this->actingAsClerkUser($user)
                ->getJson('/api/v1/cancel-reasons')
                ->assertOk()
                ->assertExactJson(['data' => [
                    ['id' => $this->active->id, 'text' => 'الزبون ألغى', 'is_active' => true],
                ]]);
        }
    }

    #[Test]
    public function the_admin_sees_inactive_reasons_too_but_staff_does_not(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/cancel-reasons?active_only=false')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.is_active', false);

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/cancel-reasons?active_only=false')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    #[Test]
    public function an_admin_adds_a_reason_and_it_is_logged(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->postJson('/api/v1/cancel-reasons', ['text' => '  العنوان   غير واضح '])
            ->assertCreated()
            ->assertJsonPath('data.text', 'العنوان غير واضح')
            ->assertJsonPath('data.is_active', true);

        $log = ActivityLog::query()->sole();
        $this->assertSame(EntityType::CancelReason, $log->entity_type);
        $this->assertSame(ActivityEvent::Created, $log->event);
        $this->assertSame($this->admin->id, $log->user_id);
    }

    #[Test]
    public function an_admin_renames_and_deactivates_a_reason(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->putJson("/api/v1/cancel-reasons/{$this->active->id}", ['text' => 'الزبون ألغى الطلب', 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.text', 'الزبون ألغى الطلب')
            ->assertJsonPath('data.is_active', false);

        $log = ActivityLog::query()->sole();
        $this->assertSame(ActivityEvent::Updated, $log->event);
        $this->assertSame(['text' => 'الزبون ألغى', 'is_active' => true], $log->before);
        $this->assertSame(['text' => 'الزبون ألغى الطلب', 'is_active' => false], $log->after);
    }

    #[Test]
    public function an_admin_reactivates_a_reason(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->putJson("/api/v1/cancel-reasons/{$this->inactive->id}", ['text' => 'سبب قديم', 'is_active' => true])
            ->assertOk()
            ->assertJsonPath('data.is_active', true);

        $this->assertSame(['is_active' => true], ActivityLog::query()->sole()->after);
    }

    #[Test]
    public function the_same_text_cannot_be_used_twice(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->postJson('/api/v1/cancel-reasons', ['text' => 'سبب قديم'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.text.0', 'هذا السبب موجود من قبل.');

        // Saving a reason with its own text is fine.
        $this->actingAsClerkUser($this->admin)
            ->putJson("/api/v1/cancel-reasons/{$this->active->id}", ['text' => 'الزبون ألغى'])
            ->assertOk();

        $this->actingAsClerkUser($this->admin)
            ->postJson('/api/v1/cancel-reasons', ['text' => ''])
            ->assertUnprocessable()
            ->assertJsonPath('errors.text.0', 'حقل نص السبب مطلوب.');
    }

    #[Test]
    public function reasons_cannot_be_deleted(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->deleteJson("/api/v1/cancel-reasons/{$this->active->id}")
            ->assertStatus(405);

        $this->assertNotNull($this->active->fresh());
    }

    #[Test]
    public function staff_cannot_add_or_edit_reasons(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->postJson('/api/v1/cancel-reasons', ['text' => 'سبب'])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->actingAsClerkUser($this->staff)
            ->putJson("/api/v1/cancel-reasons/{$this->active->id}", ['text' => 'سبب', 'is_active' => false])
            ->assertForbidden();

        $this->assertTrue($this->active->fresh()?->is_active);
        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function an_unknown_reason_returns_not_found(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->putJson('/api/v1/cancel-reasons/999999', ['text' => 'سبب'])
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    }
}
