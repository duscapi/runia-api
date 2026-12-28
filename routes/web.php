<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Documentation is exclusively for local development, never production.
$allowDocs = static function (Request $request): void {
    abort_unless(app()->environment('local') && config('runia.docs_enabled')
        && in_array($request->ip(), ['127.0.0.1', '::1'], true), 404);
};
Route::get('/', static fn () => response()->json(['service'=>'Runia Control','api'=>'/api','health'=>'/up']));
Route::get('/docs', static function (Request $request) use ($allowDocs) {
    $allowDocs($request);
    return response()->file(resource_path('swagger/index.html'), [
        'Content-Type' => 'text/html; charset=UTF-8',
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'no-referrer',
        'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
    ]);
});
Route::get('/docs/openapi.json', static function (Request $request) use ($allowDocs) {
    $allowDocs($request);
    return response()->file(base_path('docs/openapi.json'), [
        'Content-Type' => 'application/json', 'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
    ]);
});
