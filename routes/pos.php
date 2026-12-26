<?php

use App\Http\Controllers\Pos\AuthController;
use App\Http\Controllers\Pos\ClosingStockController;
use App\Http\Controllers\Pos\DashboardController;
use App\Http\Controllers\Pos\DeliveryInvoiceController;
use App\Http\Controllers\Pos\ExpenseController;
use App\Http\Controllers\Pos\FaceEnrollmentController;
use App\Http\Controllers\Pos\IncomingStockController;
use App\Http\Controllers\Pos\OrderController;
use App\Http\Controllers\Pos\OutletLotController;
use App\Http\Controllers\Pos\PrinterLogController;
use App\Http\Controllers\Pos\PurchaseOrderController;
use App\Http\Controllers\Pos\QueueController;
use App\Http\Controllers\Pos\ReturnRequestController;
use App\Http\Controllers\Pos\ShiftController;
use App\Http\Controllers\Pos\SpvController;
use App\Http\Controllers\Pos\TutupShiftController;
use App\Http\Controllers\Pos\WeatherController;
use Illuminate\Support\Facades\Route;

Route::prefix('pos')->name('pos.')->group(function () {
    // Sengaja di luar gate device.provisioned (bukan alur POS outlet) —
    // otorisasi admin_pusat dicek sendiri di dalam controller (2026-09-23,
    // lihat FaceEnrollmentController), dijangkau lewat row action "Daftar
    // Wajah" di Filament EmployeesTable, bukan link publik lagi.
    Route::get('/dev/enroll-face', [FaceEnrollmentController::class, 'index'])->name('dev.enroll-face');
    Route::post('/dev/enroll-face', [FaceEnrollmentController::class, 'store'])->name('dev.enroll-face.store');

    // Layar TV — publik, ditampilkan di TV outlet, tanpa perlu login kasir.
    Route::get('/tv-board', [QueueController::class, 'tvBoard'])->name('tv-board');

    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login/credential', [AuthController::class, 'verifyCredential'])->name('login.credential');
    Route::post('/login/pin', [AuthController::class, 'verifyPin'])->name('login.pin');
    Route::post('/login/face', [AuthController::class, 'verifyFace'])->name('login.face');
    Route::post('/login/attendance-done', [AuthController::class, 'finishAttendance'])->name('login.attendance-done');
    Route::post('/login/kasir', [AuthController::class, 'pickKasir'])->name('login.kasir');
    Route::post('/login/back', [AuthController::class, 'backToSelect'])->name('login.back');
    Route::post('/login/restart', [AuthController::class, 'restart'])->name('login.restart');
    Route::post('/login/checklist', [AuthController::class, 'completeChecklist'])->name('login.checklist');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // SPV — sengaja DI LUAR grup pos.auth (tidak butuh kasir login duluan).
    // Bisa diakses dari 2 pintu: front-door (kredensial di layar login
    // langsung terdeteksi sebagai SPV, lihat AuthController::verifyCredential)
    // ATAU overlay dari dalam Transaksi lewat SpvOverlay.jsx saat kasir
    // sedang aktif — dua-duanya berujung ke session key spv_session.* yang
    // sama, jadi endpoint di bawah ini tidak perlu tahu/peduli lewat pintu mana.
    Route::get('/spv', [SpvController::class, 'dashboard'])->name('spv.dashboard');
    Route::post('/spv/credential', [SpvController::class, 'verifyCredential'])->name('spv.credential');
    Route::post('/spv/face', [SpvController::class, 'verifyFace'])->name('spv.face');
    Route::post('/spv/logout', [SpvController::class, 'logout'])->name('spv.logout');
    Route::middleware('spv.active')->group(function () {
        // SCM Fase 2 — approval PO hasil auto-order (Fase 1 STK) oleh SPV Regional.
        Route::post('/purchase-orders/{purchaseOrder}/approve', [PurchaseOrderController::class, 'approve'])->name('purchase-orders.approve');
        Route::post('/purchase-orders/{purchaseOrder}/reject', [PurchaseOrderController::class, 'reject'])->name('purchase-orders.reject');

        // SCM Fase 6 — approval retur outlet oleh SPV Regional.
        Route::post('/return-requests/{returnRequest}/approve', [ReturnRequestController::class, 'approve'])->name('return-requests.approve');
        Route::post('/return-requests/{returnRequest}/reject', [ReturnRequestController::class, 'reject'])->name('return-requests.reject');

        // KAS Fase 10 — pengambilan & setoran kas dari shift yang sudah ditutup.
        Route::post('/spv/handovers', [SpvController::class, 'takeHandover'])->name('spv.handovers.take');
        Route::post('/spv/handovers/{cashHandover}/deposit', [SpvController::class, 'markHandoverDeposited'])->name('spv.handovers.deposit');
    });

    Route::middleware('pos.auth')->group(function () {
        Route::get('/', [OrderController::class, 'index'])->name('home');
        Route::post('/switch-kasir', [AuthController::class, 'switchKasir'])->name('switch-kasir');
        Route::post('/presensi/switch-kasir', [AuthController::class, 'switchActiveKasir'])->name('presensi.switch-kasir');
        Route::post('/attendance', [AuthController::class, 'checkInOtherKasir'])->name('attendance.store');
        Route::post('/attendance/checkout', [AuthController::class, 'checkOutKasir'])->name('attendance.checkout');
        Route::post('/shift', [ShiftController::class, 'store'])->name('shift.store');
        Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
        Route::post('/orders/sync', [OrderController::class, 'sync'])->name('orders.sync');
        Route::post('/connectivity', [OrderController::class, 'connectivity'])->name('connectivity.store');
        Route::post('/orders/print-skip', [OrderController::class, 'printSkipped'])->name('print-skip');
        Route::post('/printer-logs', [PrinterLogController::class, 'store'])->name('printer-logs.store');

        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::post('/dashboard/expenses', [ExpenseController::class, 'store'])->name('dashboard.expenses.store');
        Route::post('/dashboard/purchases', [ExpenseController::class, 'storePurchase'])->name('dashboard.purchases.store');
        Route::post('/dashboard/delivery-invoices', [DeliveryInvoiceController::class, 'store'])->name('dashboard.delivery-invoices.store');
        Route::post('/dashboard/delivery-invoices/{invoice}/correct', [DeliveryInvoiceController::class, 'correct'])->name('dashboard.delivery-invoices.correct');
        Route::post('/dashboard/return-requests', [ReturnRequestController::class, 'store'])->name('dashboard.return-requests.store');
        Route::post('/dashboard/outlet-lots/{outletStockLot}/discard', [OutletLotController::class, 'discard'])->name('dashboard.outlet-lots.discard');

        Route::get('/antrian', [QueueController::class, 'index'])->name('antrian');
        Route::post('/antrian/{order}/siap', [QueueController::class, 'markSiap'])->name('antrian.siap');
        Route::post('/antrian/{order}/diambil', [QueueController::class, 'markDiambil'])->name('antrian.diambil');
        Route::post('/antrian/{order}/cancel', [QueueController::class, 'requestCancellation'])->name('antrian.cancel');
        Route::post('/antrian/decisions/ack', [QueueController::class, 'acknowledgeDecisions'])->name('antrian.decisions.ack');

        Route::get('/cuaca', [WeatherController::class, 'index'])->name('cuaca');
        Route::post('/cuaca/toggle', [WeatherController::class, 'toggle'])->name('cuaca.toggle');

        Route::get('/closing-stock', [ClosingStockController::class, 'index'])->name('closing-stock');
        Route::post('/closing-stock', [ClosingStockController::class, 'store'])->name('closing-stock.store');

        Route::get('/stok-masuk', [IncomingStockController::class, 'index'])->name('stok-masuk');
        Route::post('/stok-masuk', [IncomingStockController::class, 'store'])->name('stok-masuk.store');

        Route::get('/tutup-shift', [TutupShiftController::class, 'index'])->name('tutup-shift');
        Route::post('/tutup-shift', [TutupShiftController::class, 'store'])->name('tutup-shift.store');
    });
});
