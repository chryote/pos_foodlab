<?php

use App\Http\Controllers\Api\ErpSyncController;
use App\Http\Middleware\VerifyErpSyncSignature;
use Illuminate\Support\Facades\Route;

Route::prefix('erp-sync')->middleware(VerifyErpSyncSignature::class)->group(function () {
    Route::post('/master-data', [ErpSyncController::class, 'masterData'])->name('api.erp-sync.master-data');
    Route::post('/attendance', [ErpSyncController::class, 'attendance'])->name('api.erp-sync.attendance');
});
