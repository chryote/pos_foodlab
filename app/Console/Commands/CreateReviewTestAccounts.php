<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use App\Support\DemoOutlets;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('review:test-accounts {--deactivate : Nonaktifkan kedua akun uji (akun tidak dihapus)}')]
#[Description('Buat/perbarui akun UJI tanpa verifikasi wajah (tes.spv dan kasir w2.*) untuk outlet Wilayah 2 — hanya untuk masa review.')]
class CreateReviewTestAccounts extends Command
{
    public const PASSWORD = 'Demo@2026';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Ditolak: tidak boleh dijalankan di production.');

            return self::FAILURE;
        }

        $active = ! $this->option('deactivate');
        $penjualan = Company::firstForOperationalRole('penjualan') ?? throw new \RuntimeException('PT Utama/Penjualan belum terdaftar.');

        DB::transaction(function () use ($active, $penjualan) {
            $spv = $this->account('tes.spv', 'Tes SPV Regional (bypass wajah)', $active);
            DB::table('user_company_roles')->updateOrInsert(
                ['user_id' => $spv->id, 'company_id' => $penjualan->id, 'role' => 'spv_regional'],
                ['is_active' => $active, 'created_at' => now(), 'updated_at' => now()]
            );
            // Kasir demo Wilayah 2 (w2.*) ikut dinonaktifkan/diaktifkan bersama akun uji.
            User::where('username', 'like', 'w2.%')->update(['is_active' => $active]);
        });

        // Penempatan per wilayah (Wilayah 2 saja untuk tes.spv dan kasir w2.*) — lihat App\Support\DemoOutlets.
        // Saat dinonaktifkan jangan dijalankan: ensure() mengaktifkan lagi kasir demo w2.*.
        if ($active) {
            DemoOutlets::ensure();
        }

        DemoOutlets::retireTesKasir();   // akun lama sebelum ada kasir w2.*; tidak dipakai lagi

        $this->info($active ? 'Akun uji siap (password: '.self::PASSWORD.'):' : 'Akun uji dinonaktifkan:');
        $this->line('  kasir w2.* — kasir di outlet Wilayah 2 (login POS lewat kredensial harian outlet, lalu pilih nama kasir)');
        $this->line('  tes.spv   — SPV Regional Wilayah 2 (POS dan panel)');
        $this->warn('Bypass wajah hanya aktif bila REVIEW_DEMO_FACE_BYPASS=true. Nonaktifkan/hapus sebelum go-live.');

        return self::SUCCESS;
    }

    private function account(string $username, string $name, bool $active): User
    {
        $user = User::firstOrNew(['username' => $username]);
        $user->fill(['name' => $name, 'password' => self::PASSWORD, 'is_active' => $active])->save();
        $user->forceFill(['must_change_password' => false])->save();

        return $user;
    }
}
