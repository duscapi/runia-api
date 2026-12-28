<?php

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json(['service' => 'Runia Control', 'version' => 'v1']));
Route::prefix('v1')->group(function (): void {
    Route::get('health', HealthController::class)->middleware('throttle:runia-health');
    require __DIR__.'/api/licensing.php';
    require __DIR__.'/api/app.php';
    require __DIR__.'/api/admin.php';
});
