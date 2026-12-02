<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Models\ActivityLog;
use App\Services\ActivityLogger;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Without RefreshDatabase (which wraps every test in a transaction), to prove
 * the logger refuses to write outside one.
 */
class ActivityLoggerTransactionTest extends TestCase
{
    use DatabaseMigrations;

    #[Test]
    public function logging_outside_a_transaction_is_refused(): void
    {
        try {
            app(ActivityLogger::class)->logFor(EntityType::User, 1, ActivityEvent::Activated);
            $this->fail('Logging outside a transaction should have been refused');
        } catch (LogicException $e) {
            $this->assertStringContainsString('inside the database transaction', $e->getMessage());
        }

        $this->assertSame(0, ActivityLog::query()->count());
    }
}
