<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The API documentation for the frontend team: docs/openapi.yaml, the
 * contract the tests check every response against, shown by Scalar at /docs
 * and served as is at /docs/openapi.yaml (to generate the frontend types).
 * Always the contract of the code that is running.
 */
class DocsController extends Controller
{
    public function show(): View
    {
        return view('docs');
    }

    public function contract(): BinaryFileResponse
    {
        return response()->file(base_path('docs/openapi.yaml'), [
            'Content-Type' => 'application/yaml; charset=utf-8',
            'Cache-Control' => 'no-cache',
        ]);
    }
}
