<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HealthTest extends TestCase
{
    #[Test]
    public function health_is_public_and_reports_damascus_server_time(): void
    {
        $this->travelTo('2026-12-02 09:00:00');

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'status' => 'ok',
                    'server_time' => '2026-12-02T09:00:00+03:00',
                ],
            ]);
    }
}
