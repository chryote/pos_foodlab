<?php

use App\Models\Outlet;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// STK — cek stok tiap outlet vs batas minimum, auto-buat draft PO. Interval
// 15 menit dipilih sebagai titik tengah: cukup responsif untuk operasional
// harian outlet, tidak terlalu sering untuk job yang cuma perlu polling
// berkala (bukan real-time) — lihat Keputusan_Arsitektur dokumen POS.
Schedule::command('stk:check-auto-order')->everyFifteenMinutes()->withoutOverlapping();

// POS — generate ulang kredensial harian outlet setiap tengah malam. Dulu
// murni manual (command dijalankan tangan, "stand-in untuk dashboard Pusat
// yang belum dibangun" — lihat komentar asli GenerateDailyCredential), tapi
// tidak perlu menunggu dashboard itu untuk diotomatisasi — dijadwalkan
// langsung di sini (audit pra-review klien, 2026-09-22). Kalau ada outlet
// baru selain outlet pilot (id=1), tambah baris Schedule::command terpisah
// per outlet — command ini cuma menerima 1 outlet per pemanggilan.
// (2026-10-02) Sekarang otomatis untuk SEMUA outlet aktif — sebelumnya hanya outlet
// id=1, sehingga outlet 2 dan 3 tidak pernah dirotasi. Jam mengikuti zona waktu
// aplikasi (WIB), bukan UTC.
Schedule::call(function () {
    Outlet::where('is_active', true)->pluck('id')->each(
        fn ($id) => Artisan::call('pos:generate-daily-credential', ['outlet' => $id])
    );
})->name('pos:generate-daily-credential-semua-outlet')->dailyAt('00:05')->withoutOverlapping();

// POS — tutup otomatis periode hujan yang lupa diakhiri kasir pada pukul 22:00 WIB.
Schedule::command('pos:close-rain-cutoff')->dailyAt('22:00')->withoutOverlapping();

// ERP — rekonsiliasi berkala master data Company, Outlet, dan Employee dari ERP.
Schedule::command(
    'erp:sync-master-data',
    config('erp_sync.deactivate_unlinked') ? ['--deactivate-unlinked' => true] : [],
)
    ->everyFifteenMinutes()
    ->when(fn (): bool => (bool) config('erp_sync.enabled') && filled(config('erp_sync.secret')))
    ->withoutOverlapping();

// ERP — kirim catatan absensi POS ke ERP untuk kalkulasi payroll pegawai outlet.
Schedule::command('erp:sync-attendance')
    ->everyFifteenMinutes()
    ->when(fn (): bool => (bool) config('erp_sync.enabled') && filled(config('erp_sync.secret')))
    ->withoutOverlapping();
