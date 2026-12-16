<?php

namespace Tests\Feature\Auth;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RateLimitTest extends TestCase
{
    #[Test]
    public function too_many_requests_get_429_with_an_arabic_message(): void
    {
        config(['app.api_rate_limit' => 3]);

        foreach (range(1, 3) as $_) {
            $this->getJson('/api/v1/me')->assertUnauthorized();
        }

        $this->getJson('/api/v1/me')
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertJsonPath('message', __('errors.TOO_MANY_REQUESTS'))
            ->assertHeader('Retry-After');
    }

    #[Test]
    public function requests_with_a_bad_token_are_counted_too(): void
    {
        config(['app.api_rate_limit' => 2]);

        $this->withToken('bad')->getJson('/api/v1/me')->assertUnauthorized();
        $this->withToken('bad')->getJson('/api/v1/me')->assertUnauthorized();
        $this->withToken('bad')->getJson('/api/v1/me')->assertStatus(429);
    }

    #[Test]
    public function the_limit_is_per_ip(): void
    {
        config(['app.api_rate_limit' => 1]);

        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->getJson('/api/v1/me')->assertUnauthorized();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->getJson('/api/v1/me')->assertStatus(429);
    }

    #[Test]
    public function the_health_check_is_not_limited(): void
    {
        config(['app.api_rate_limit' => 1]);

        foreach (range(1, 3) as $_) {
            $this->assertNotSame(429, $this->getJson('/api/v1/health')->status());
        }
    }
}
