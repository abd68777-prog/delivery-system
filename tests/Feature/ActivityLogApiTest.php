<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * The activity log screen (SRS §4.8, screen 14): admin only, read only.
 */
class ActivityLogApiTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->admin = User::factory()->admin()->linked()->create(['name' => 'المدير']);
        $this->staff = User::factory()->linked()->create(['name' => 'الموظف']);
    }

    #[Test]
    public function each_line_shows_the_event_who_when_and_before_after(): void
    {
        $log = $this->logAt('2026-12-01 10:00:00', [
            'entity_type' => EntityType::Order,
            'entity_id' => 7,
            'order_number' => 1042,
            'event' => ActivityEvent::Updated,
            'before' => ['fee' => 150],
            'after' => ['fee' => 200],
            'user_id' => $this->staff->id,
        ]);

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/activity-logs')
            ->assertOk()
            ->assertExactJson([
                'data' => [[
                    'id' => $log->id,
                    'entity_type' => 'order',
                    'entity_id' => 7,
                    'order_number' => 1042,
                    'event' => 'updated',
                    'before' => ['fee' => 150],
                    'after' => ['fee' => 200],
                    'changes' => [['field' => 'fee', 'label' => 'الأجرة', 'before' => 150, 'after' => 200]],
                    'user' => ['id' => $this->staff->id, 'name' => 'الموظف'],
                    'created_at' => '2026-12-01T10:00:00+03:00',
                ]],
                'meta' => ['current_page' => 1, 'per_page' => 25, 'total' => 1, 'last_page' => 1],
            ]);
    }

    #[Test]
    public function each_change_has_an_arabic_label_and_a_field_on_one_side_only_is_null_on_the_other(): void
    {
        $this->logAt('2026-12-01 10:00:00', [
            'entity_type' => EntityType::Settings,
            'entity_id' => null,
            'event' => ActivityEvent::Updated,
            'before' => ['default_fee' => 150],
            'after' => ['default_fee' => 200, 'office_logo_path' => 'logo/a.png'],
        ]);

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/activity-logs')
            ->assertOk()
            ->assertJsonPath('data.0.changes', [
                ['field' => 'default_fee', 'label' => 'الأجرة الافتراضية', 'before' => 150, 'after' => 200],
                ['field' => 'office_logo_path', 'label' => 'شعار المكتب', 'before' => null, 'after' => 'logo/a.png'],
            ]);
    }

    #[Test]
    public function system_actions_have_no_user(): void
    {
        $this->logAt('2026-12-01 10:00:00', ['user_id' => null]);

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/activity-logs')
            ->assertOk()
            ->assertJsonPath('data.0.user', null);
    }

    #[Test]
    public function it_filters_by_order_number(): void
    {
        $this->logAt('2026-12-01 10:00:00', ['entity_type' => EntityType::Order, 'order_number' => 1042]);
        $this->logAt('2026-12-01 10:05:00', ['entity_type' => EntityType::Order, 'order_number' => 1043]);
        $this->logAt('2026-12-01 10:10:00', ['entity_type' => EntityType::Order, 'order_number' => 1042]);

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/activity-logs?order_number=1042')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.*.order_number', [1042, 1042]);
    }

    #[Test]
    public function it_filters_by_user(): void
    {
        $this->logAt('2026-12-01 10:00:00', ['user_id' => $this->staff->id]);
        $this->logAt('2026-12-01 10:05:00', ['user_id' => $this->admin->id]);

        $this->actingAsClerkUser($this->admin)
            ->getJson("/api/v1/activity-logs?user_id={$this->staff->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user.id', $this->staff->id);
    }

    #[Test]
    public function it_filters_by_work_days_that_start_at_six(): void
    {
        $this->logAt('2026-12-01 05:59:00', ['entity_id' => 1]); // still the work day of Nov 30
        $this->logAt('2026-12-01 06:00:00', ['entity_id' => 2]); // first minute of Dec 1
        $this->logAt('2026-12-02 05:59:00', ['entity_id' => 3]); // last minute of Dec 1
        $this->logAt('2026-12-02 06:00:00', ['entity_id' => 4]); // Dec 2

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/activity-logs?from=2026-12-01&to=2026-12-01')
            ->assertOk()
            ->assertJsonPath('data.*.entity_id', [3, 2]); // newest first

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/activity-logs?from=2026-12-01')
            ->assertJsonPath('data.*.entity_id', [4, 3, 2]);

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/activity-logs?to=2026-11-30')
            ->assertJsonPath('data.*.entity_id', [1]);
    }

    #[Test]
    public function it_filters_by_entity_type_and_event(): void
    {
        $this->logAt('2026-12-01 10:00:00', ['entity_type' => EntityType::User, 'event' => ActivityEvent::Deactivated]);
        $this->logAt('2026-12-01 10:05:00', ['entity_type' => EntityType::User, 'event' => ActivityEvent::Created]);
        $this->logAt('2026-12-01 10:10:00', ['entity_type' => EntityType::Settings, 'event' => ActivityEvent::Updated]);

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/activity-logs?entity_type=user&event=deactivated')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.event', 'deactivated');
    }

    #[Test]
    public function it_is_paginated_newest_first(): void
    {
        foreach (range(1, 5) as $i) {
            $this->logAt("2026-12-01 10:0{$i}:00", ['entity_id' => $i]);
        }

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/activity-logs?per_page=2&page=2')
            ->assertOk()
            ->assertJsonPath('data.*.entity_id', [3, 2])
            ->assertJsonPath('meta', ['current_page' => 2, 'per_page' => 2, 'total' => 5, 'last_page' => 3]);
    }

    #[Test]
    public function invalid_filters_are_refused_in_arabic(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/activity-logs?from=2026-12-05&to=2026-12-01&per_page=500&event=nope')
            ->assertUnprocessable()
            ->assertJsonPath('errors.to.0', 'تاريخ النهاية يجب أن يكون نفس تاريخ البداية أو بعده.')
            ->assertJsonPath('errors.per_page.0', 'يجب أن تكون قيمة عدد العناصر في الصفحة بين 1 و 100.')
            ->assertJsonPath('errors.event.0', 'قيمة الحدث المختارة غير صالحة.');
    }

    #[Test]
    public function staff_cannot_read_the_log(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/activity-logs')
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    }

    #[Test]
    public function the_log_cannot_be_changed_or_deleted_over_the_api(): void
    {
        $log = $this->logAt('2026-12-01 10:00:00');

        foreach (['postJson' => '/api/v1/activity-logs', 'putJson' => "/api/v1/activity-logs/{$log->id}", 'deleteJson' => "/api/v1/activity-logs/{$log->id}"] as $method => $uri) {
            $status = $this->actingAsClerkUser($this->admin)->{$method}($uri)->status();
            $this->assertContains($status, [404, 405], "{$method} {$uri}");
        }

        $this->assertSame(1, ActivityLog::query()->count());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function logAt(string $time, array $attributes = []): ActivityLog
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Damascus'));

        try {
            return ActivityLog::create($attributes + [
                'entity_type' => EntityType::User,
                'entity_id' => 1,
                'event' => ActivityEvent::Updated,
                'user_id' => $this->admin->id,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }
}
