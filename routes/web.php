<?php

use App\Http\Controllers\ErpOverviewController;
use App\Http\Controllers\PrivateFileController;
use Illuminate\Support\Facades\Route;

Route::get('/', [ErpOverviewController::class, 'landing'])->name('home');
Route::get('/preview', [ErpOverviewController::class, 'index'])->name('erp.overview');

// Foto/berkas disk privat lewat tautan bertanda tangan; sengaja BUKAN /storage/....jpg (lihat App\Support\PrivateFileUrl).
Route::get('/foto', PrivateFileController::class)->middleware('signed')->name('foto');

require __DIR__.'/pos.php';
require __DIR__.'/staff.php';
