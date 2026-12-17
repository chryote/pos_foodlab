<?php

use App\Http\Controllers\Staff\AuthController;
use Illuminate\Support\Facades\Route;

/**
 * `staff.home` (Inertia landing page) DIHAPUS (2026-09-23, migrasi SCM ke
 * Filament) — SEMUA role yang login lewat controller ini sekarang berujung
 * ke panel Filament (`/admin`, lihat `AuthController::redirectAfterLogin()`
 * dan `User::canAccessPanel()`), tidak ada lagi role yang mendarat di sini.
 * Route login/logout TETAP — ini front-door bersama semua role Filament
 * (admin_pusat/manajer_holding/owner/spv_produksi/spv_packing/
 * spv_pengiriman), bukan cuma milik Staff/Home yang sudah tidak ada.
 */
Route::prefix('staff')->name('staff.')->group(function () {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login/credential', [AuthController::class, 'verifyCredential'])->name('login.credential');
    Route::post('/login/user', [AuthController::class, 'pickStaff'])->name('login.user');
    Route::post('/login/back', [AuthController::class, 'backToSelect'])->name('login.back');
    Route::post('/login/reset', [AuthController::class, 'resetCredential'])->name('login.reset');
    Route::post('/login/face', [AuthController::class, 'verifyFace'])->name('login.face');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
});
