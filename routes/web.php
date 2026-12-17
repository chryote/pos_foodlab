<?php

use App\Http\Controllers\ErpOverviewController;
use Illuminate\Support\Facades\Route;

Route::get('/', [ErpOverviewController::class, 'index'])->name('erp.overview');

// Foto/berkas disk privat lewat tautan bertanda tangan; sengaja BUKAN /storage/....jpg (lihat App\Support\PrivateFileUrl).
Route::get('/foto', \App\Http\Controllers\PrivateFileController::class)->middleware('signed')->name('foto');

require __DIR__.'/pos.php';
require __DIR__.'/staff.php';
