<?php

namespace Tests\Feature;

use App\Http\Controllers\DocsController;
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
    public function the_script_is_pinned_and_the_page_talks_to_this_server_only(): void
    {
        $response = $this->get('/docs')->assertOk();

        // One exact version, refused by the browser if the CDN file changes.
        $this->assertMatchesRegularExpression('#@scalar/api-reference@\d+\.\d+\.\d+/#', DocsController::SCALAR_SCRIPT);
        $response->assertSee('src="'.DocsController::SCALAR_SCRIPT.'" integrity="'.DocsController::SCALAR_INTEGRITY.'" crossorigin="anonymous"', false);

        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("connect-src 'self'", $policy);
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);

        // The inline script runs by its nonce only, a new one on every page.
        $this->assertSame(1, preg_match("/'nonce-([^']+)'/", $policy, $nonce));
        $this->assertSame(2, substr_count((string) $response->getContent(), 'nonce="'.$nonce[1].'"'));
        $this->assertStringNotContainsString($nonce[1], (string) $this->get('/docs')->headers->get('Content-Security-Policy'));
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
