<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Enums\UserRole;
use App\Exceptions\ActivityLogIsAppendOnly;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class ActivityLoggerTest extends TestCase
{
    use RefreshDatabase;

    private ActivityLogger $logger;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logger = app(ActivityLogger::class);
        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin);
    }

    #[Test]
    public function it_logs_only_the_changed_fields_with_the_actor_and_server_time(): void
    {
        $this->travelTo('2026-12-02 14:30:00');
        $user = User::factory()->create(['name' => 'Old', 'role' => UserRole::Staff]);

        $log = DB::transaction(function () use ($user) {
            $user->update(['name' => 'New', 'role' => UserRole::Staff]);

            return $this->logger->logChanges($user);
        });

        $this->assertNotNull($log);
        $log->refresh();
        $this->assertSame(EntityType::User, $log->entity_type);
        $this->assertSame($user->id, $log->entity_id);
        $this->assertSame(ActivityEvent::Updated, $log->event);
        $this->assertSame(['name' => 'Old'], $log->before);
        $this->assertSame(['name' => 'New'], $log->after);
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertSame('2026-12-02 14:30:00', $log->created_at->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function nothing_is_logged_when_nothing_changed(): void
    {
        $user = User::factory()->create(['name' => 'Same']);

        $log = DB::transaction(function () use ($user) {
            $user->update(['name' => 'Same']);

            return $this->logger->logChanges($user);
        });

        $this->assertNull($log);
        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function it_logs_a_created_model_and_a_non_model_change(): void
    {
        DB::transaction(function () {
            $user = User::factory()->create(['email' => 'new@example.com']);
            $this->logger->logCreated($user);

            $this->logger->logFor(EntityType::Settings, null, ActivityEvent::Updated, ['default_fee' => 150], ['default_fee' => 200]);
        });

        $created = ActivityLog::query()->where('event', ActivityEvent::Created)->sole();
        $this->assertNull($created->before);
        $this->assertSame('new@example.com', $created->after['email'] ?? null);
        $this->assertArrayNotHasKey('updated_at', $created->after ?? []);

        $settings = ActivityLog::query()->where('entity_type', EntityType::Settings)->sole();
        $this->assertSame(['default_fee' => 200], $settings->after);
    }

    #[Test]
    public function the_log_is_written_in_the_same_transaction_as_the_change(): void
    {
        $user = User::factory()->create(['name' => 'Before']);

        try {
            DB::transaction(function () use ($user) {
                $user->update(['name' => 'After']);
                $this->logger->logChanges($user);

                throw new RuntimeException('the change fails after logging');
            });
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame('Before', $user->fresh()?->name);
        $this->assertSame(0, ActivityLog::query()->count(), 'A rolled back change must not leave a log entry');
    }

    #[Test]
    public function updating_or_deleting_a_log_entry_is_refused(): void
    {
        $log = DB::transaction(fn () => $this->logger->logFor(EntityType::User, 1, ActivityEvent::Activated));

        $attempts = [
            'model update' => fn () => $log->update(['event' => ActivityEvent::Deactivated]),
            'model save' => function () use ($log) {
                $log->event = ActivityEvent::Deactivated;
                $log->save();
            },
            'model delete' => fn () => $log->delete(),
            'bulk update' => fn () => ActivityLog::query()->update(['event' => 'deactivated']),
            'bulk delete' => fn () => ActivityLog::query()->where('id', $log->id)->delete(),
            'increment' => fn () => ActivityLog::query()->increment('entity_id'),
        ];

        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                $this->fail("{$name} should have been refused");
            } catch (ActivityLogIsAppendOnly) {
                // expected
            }
        }

        $this->assertSame(1, ActivityLog::query()->count());
        $this->assertSame('activated', DB::table('activity_logs')->value('event'));
    }

    #[Test]
    public function a_model_without_an_entity_type_cannot_be_logged(): void
    {
        $unmapped = new class extends Model {};

        $this->expectException(LogicException::class);

        DB::transaction(fn () => $this->logger->log($unmapped, ActivityEvent::Created));
    }

    #[Test]
    public function diff_keeps_only_the_changed_keys(): void
    {
        $this->assertSame(
            [['fee' => 150, 'notes' => 'a'], ['fee' => 200, 'notes' => null]],
            ActivityLogger::diff(['fee' => 150, 'body' => 'x', 'notes' => 'a'], ['fee' => 200, 'body' => 'x', 'notes' => null]),
        );
    }
}
