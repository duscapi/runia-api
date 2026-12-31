<?php

use App\Http\Controllers\{AppLicensingController,AppReleaseController};
use Illuminate\Support\Facades\Route;

    // Phone apps (docs/INTEGRACION-APPS.md). The server protocol in licensing.php does not change.
    Route::get('app/plans',[AppLicensingController::class,'plans'])->middleware('throttle:runia-app-check');
    Route::get('app/releases',[AppReleaseController::class,'index'])->middleware('throttle:runia-app-check');
    Route::get('app/download',[AppReleaseController::class,'download'])->middleware('throttle:runia-download');
    Route::post('app/trial',[AppLicensingController::class,'trial'])->middleware('throttle:runia-app-start');
    Route::post('app/activate',[AppLicensingController::class,'activate'])->middleware('throttle:runia-app-start');
    Route::post('app/account',[AppLicensingController::class,'account'])->middleware('throttle:runia-app-account');
    Route::post('app/check',[AppLicensingController::class,'check'])->middleware('throttle:runia-app-check');
