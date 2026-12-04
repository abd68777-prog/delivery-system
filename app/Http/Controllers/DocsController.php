<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The API documentation for the frontend team: docs/openapi.yaml, the
 * contract the tests check every response against, shown by Scalar at /docs
 * and served as is at /docs/openapi.yaml (to generate the frontend types).
 * Always the contract of the code that is running.
 *
 * The page is on the frontend's own domain, where the Clerk session cookie
 * can be read by scripts. So the Scalar script is pinned to one version and
 * checked by its hash (a changed file on the CDN is refused by the browser),
 * and the Content-Security-Policy lets the page talk to this server only.
 */
class DocsController extends Controller
{
    /** To update: change the version, then the hash of that exact file (docs/DEPLOY.md). */
    public const SCALAR_SCRIPT = 'https://cdn.jsdelivr.net/npm/@scalar/api-reference@1.87.0/dist/browser/standalone.js';

    public const SCALAR_INTEGRITY = 'sha384-+sgZYb2eSTs2GLw3iFI0qYbCoogQntMNTpDj7r+JdL53zyrzVGjlh2zhF9SPmc7M';

    public function show(): Response
    {
        $nonce = base64_encode(random_bytes(18));

        $policy = implode('; ', [
            "default-src 'self'",
            "script-src 'nonce-{$nonce}' https://cdn.jsdelivr.net",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "frame-ancestors 'none'",
            "base-uri 'none'",
            "form-action 'none'",
            "object-src 'none'",
        ]);

        return response()
            ->view('docs', [
                'nonce' => $nonce,
                'script' => self::SCALAR_SCRIPT,
                'integrity' => self::SCALAR_INTEGRITY,
            ])
            ->header('Content-Security-Policy', $policy)
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    public function contract(): BinaryFileResponse
    {
        return response()->file(base_path('docs/openapi.yaml'), [
            'Content-Type' => 'application/yaml; charset=utf-8',
            'Cache-Control' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
