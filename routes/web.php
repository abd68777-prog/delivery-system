<?php

use App\Http\Controllers\DocsController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// The API documentation for the frontend team (docs/openapi.yaml).
Route::get('docs', [DocsController::class, 'show'])->name('docs');
Route::get('docs/openapi.yaml', [DocsController::class, 'contract'])->name('docs.contract');
