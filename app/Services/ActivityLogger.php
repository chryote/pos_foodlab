<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Pencatat log aktivitas. Dipanggil dari Service bisnis SETELAH aksi berhasil.
 *
 * Pelaku = $actor, atau pengguna yang sedang login; kosong (null) untuk proses
 * sistem seperti seeder/cron. Kegagalan mencatat log TIDAK boleh menggagalkan
 * aksi bisnisnya — error ditelan dan dilaporkan ke log aplikasi.
 */
class ActivityLogger
{
    /** Label kelompok untuk filter & tampilan. */
    public const GROUPS = [
        'po' => 'Order Bahan',
        'production' => 'Produksi',
        'packing' => 'Packing & QC',
        'shipment' => 'Pengiriman',
        'invoice' => 'Invoice Pengiriman',
        'return' => 'Retur',
        'cash' => 'Setoran Kas',
        'stock' => 'Stok Gudang',
        'outlet' => 'Stok Outlet',
        'payroll' => 'Penggajian',
        'settings' => 'Pengaturan',
        'export' => 'Ekspor & Cetak',
        'user' => 'Akun Pengguna',
        'attendance' => 'Absensi & PIN',
        'feedback' => 'Masukan',
        'pos' => 'Aplikasi Kasir',
        'auth' => 'Login',
        'profile' => 'Profil & Password',
    ];

    public static function log(string $action, string $description, ?Model $subject = null, array $properties = [], ?User $actor = null): void
    {
        try {
            $actor ??= Auth::user();

            ActivityLog::create([
                'user_id' => $actor?->getKey(),
                'action' => $action,
                'description' => $description,
                'subject_type' => $subject ? $subject::class : null,
                'subject_id' => $subject?->getKey(),
                'properties' => $properties ?: null,
                'ip_address' => app()->runningInConsole() ? null : request()->ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
