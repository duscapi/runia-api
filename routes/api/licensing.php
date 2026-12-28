<?php

use App\Http\Controllers\DeviceAccessController;
use App\Http\Controllers\DistributionController;
use App\Http\Controllers\LicensingController;
use Illuminate\Support\Facades\Route;

    Route::post('distribution/download',[DistributionController::class,'download'])->middleware('throttle:runia-download');
    Route::post('licensing/activate',[LicensingController::class,'activate'])->middleware('throttle:runia-activate');
    Route::post('licensing/{group}/{operation}',[DeviceAccessController::class,'handle'])->where('group','devices|sessions')->where('operation','register|open|heartbeat|close')->middleware('throttle:runia-device');
    Route::post('licensing/validate',[LicensingController::class,'validateLease'])->middleware('throttle:runia-validate');
