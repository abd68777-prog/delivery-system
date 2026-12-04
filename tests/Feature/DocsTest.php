<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The API documentation for the frontend team, without signing in.
 */
class DocsTest extends TestCase
{
    #[Test]
    public function the_docs_page_shows_the_contract(): void
    {
        $this->get('/docs')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=utf-8')
            ->assertSee(route('docs.contract'), false)
            ->assertSee('@scalar/api-reference', false);
    }

    #[Test]
    public function the_contract_is_served_as_it_is_in_the_repository(): void
    {
        $response = $this->get('/docs/openapi.yaml')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/yaml; charset=utf-8')
            ->assertHeader('X-Server-Time');

        $this->assertSame(file_get_contents(base_path('docs/openapi.yaml')), $response->streamedContent());
    }
}
