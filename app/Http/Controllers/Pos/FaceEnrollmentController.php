<?php

namespace App\Http\Controllers\Pos;

use App\Filament\Support\AdminPusatAccess;
use App\Http\Controllers\Controller;
use App\Models\FaceEnrollment;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Alat mendaftarkan wajah kasir/SPV secara manual — awalnya dev tool
 * sementara TANPA gate sama sekali (siapa saja bisa daftarkan wajah untuk
 * akun manapun lewat URL langsung), sesuai catatan asli di Keputusan
 * Arsitektur Dokumen 2 Bagian 3.3 yang memang menjanjikan "akan digantikan
 * alur enrollment resmi di dashboard Pusat/Admin begitu dashboard itu ada."
 *
 * Digembok ke admin_pusat (2026-09-23) — dashboard Pusat itu sekarang sudah
 * ada (Filament), dipicu diskusi user bahwa daftar wajah itu memang aksi
 * administratif terkait pegawai, wajar hidup di bawah Admin Pusat, bukan
 * link publik lagi. UI capture (webcam+face-api.js) TIDAK ditulis ulang ke
 * Livewire — tetap reuse halaman Inertia/React yang sudah teruji, cuma
 * AKSES-nya yang dipindah: sekarang dijangkau lewat row action "Daftar
 * Wajah" di `EmployeesTable` (Filament), bukan link bebas di halaman
 * ringkasan ERP lagi (lihat `ErpOverviewController`).
 */
class FaceEnrollmentController extends Controller
{
    /**
     * 2026-09-22: diperluas mencakup user dengan company role (SPV Produksi/
     * Packing/Pengiriman/Admin Pusat, Fase 8) — sebelumnya cuma
     * whereHas('outletRoles'), jadi 3 role company-scoped itu tidak pernah
     * muncul di daftar sama sekali (bug ditemukan saat audit menyeluruh).
     */
    public function index(Request $request)
    {
        abort_unless(AdminPusatAccess::check(), 403);

        $users = User::where(fn ($q) => $q->whereHas('outletRoles')->orWhereHas('companyRoles'))
            ->with(['outletRoles', 'companyRoles.company'])
            ->get()
            ->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'roleLabel' => collect([
                    ...$u->outletRoles->pluck('role'),
                    ...$u->companyRoles->map(fn ($r) => "{$r->role} ({$r->company->name})"),
                ])->implode(', '),
            ]);

        return Inertia::render('Pos/EnrollFace', [
            'users' => $users,
            'preselectUserId' => $request->integer('user_id') ?: null,
            'returnUrl' => $this->safeReturnUrl($request->query('return')),
        ]);
    }

    /**
     * Tujuan kembali setelah daftar wajah berhasil. Hanya path internal panel
     * (`/admin...`) yang diterima — selain itu (URL luar, `//host`, skema,
     * backslash) jatuh ke default Akun Pengguna, supaya tidak jadi open redirect.
     */
    private function safeReturnUrl(mixed $return): string
    {
        $default = '/admin/akun-pengguna';

        if (! is_string($return) || ! preg_match('#^/admin(/[A-Za-z0-9._~\-/]*)?(\?[A-Za-z0-9._~\-=&%]*)?$#', $return)) {
            return $default;
        }

        return $return;
    }

    public function store(Request $request)
    {
        abort_unless(AdminPusatAccess::check(), 403);

        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'descriptor' => ['required', 'array', 'size:128'],
            'descriptor.*' => ['numeric'],
        ]);

        FaceEnrollment::create([
            'user_id' => $data['user_id'],
            'embedding_data' => json_encode($data['descriptor']),
            'enrolled_at' => now(),
        ]);

        return back()->with('success', 'Wajah berhasil didaftarkan.');
    }
}
