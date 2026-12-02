<?php

namespace Tests\Feature;

use App\Enums\ErrorCode;
use App\Exceptions\ApiException;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * The unified error shape: { message, code, errors?, context? } with Arabic messages.
 */
class ErrorResponseTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();

        Route::prefix('api/v1/_test')->middleware('api')->group(function () {
            Route::get('conflict', fn () => throw new ApiException(
                ErrorCode::CaptainLimitReached,
                context: ['captain_id' => 4, 'open_orders' => 2, 'max_open_orders' => 2],
            ));
            Route::get('conflict-with-placeholder', fn () => throw new ApiException(
                ErrorCode::PaymentExceedsBalance,
                context: ['balance' => 490],
                replace: ['balance' => 490],
            ));
            Route::get('crash', fn () => throw new RuntimeException('secret internal detail'));
        });
    }

    #[Test]
    public function validation_errors_are_422_with_code_and_field_errors(): void
    {
        $admin = User::factory()->admin()->linked()->create();

        $this->actingAsClerkUser($admin)
            ->postJson('/api/v1/users', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertExactJson([
                'message' => 'تحقق من الحقول المعلَّمة.',
                'code' => 'VALIDATION_FAILED',
                'errors' => [
                    'email' => ['يجب أن يكون البريد الإلكتروني بريداً إلكترونياً صحيحاً.'],
                    'role' => ['حقل الدور مطلوب.'],
                ],
            ]);
    }

    #[Test]
    public function forbidden_is_403_with_code(): void
    {
        $staff = User::factory()->linked()->create();

        $this->actingAsClerkUser($staff)
            ->getJson('/api/v1/users')
            ->assertStatus(403)
            ->assertExactJson(['message' => 'هذا الإجراء للمدير فقط.', 'code' => 'FORBIDDEN']);
    }

    #[Test]
    public function not_found_is_404_with_code_for_models_and_routes(): void
    {
        $admin = User::factory()->admin()->linked()->create();

        $this->actingAsClerkUser($admin)
            ->patchJson('/api/v1/users/999999', ['role' => 'staff'])
            ->assertStatus(404)
            ->assertExactJson(['message' => __('errors.NOT_FOUND'), 'code' => 'NOT_FOUND']);

        $this->getJson('/api/v1/no-such-endpoint')
            ->assertStatus(404)
            ->assertJsonPath('code', 'NOT_FOUND');
    }

    #[Test]
    public function business_rejections_are_409_with_code_message_and_context(): void
    {
        $this->getJson('/api/v1/_test/conflict')
            ->assertStatus(409)
            ->assertExactJson([
                'message' => 'الكابتن وصل للحد، اختر غيره.',
                'code' => 'CAPTAIN_LIMIT_REACHED',
                'context' => ['captain_id' => 4, 'open_orders' => 2, 'max_open_orders' => 2],
            ]);

        $this->getJson('/api/v1/_test/conflict-with-placeholder')
            ->assertStatus(409)
            ->assertJsonPath('message', 'المبلغ أكبر من الرصيد المتبقي (490 ل.س).')
            ->assertJsonPath('context.balance', 490);
    }

    #[Test]
    public function unauthenticated_is_401_with_code(): void
    {
        $this->getJson('/api/v1/me')
            ->assertStatus(401)
            ->assertExactJson(['message' => __('errors.UNAUTHENTICATED'), 'code' => 'UNAUTHENTICATED']);
    }

    #[Test]
    public function wrong_method_is_405_with_code(): void
    {
        $this->deleteJson('/api/v1/health')
            ->assertStatus(405)
            ->assertJsonPath('code', 'METHOD_NOT_ALLOWED');
    }

    #[Test]
    public function unexpected_errors_do_not_leak_details_in_production(): void
    {
        config(['app.debug' => false]);

        $this->getJson('/api/v1/_test/crash')
            ->assertStatus(500)
            ->assertExactJson(['message' => __('errors.SERVER_ERROR'), 'code' => 'SERVER_ERROR']);
    }
}
