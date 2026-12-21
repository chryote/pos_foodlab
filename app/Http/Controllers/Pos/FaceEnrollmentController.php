<?php

namespace App\Http\Controllers\Pos;

use App\Filament\Support\AdminPusatAccess;
use App\Http\Controllers\Controller;
use App\Models\FaceEnrollment;
use App\Models\User;
use App\Services\DocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Alat mendaftarkan foto referensi wajah kasir/SPV/staf oleh Admin Pusat
 * (dijangkau lewat row action "Daftar Wajah" di Akun Pengguna / Manajemen Pegawai).
 * Foto ini dipakai admin untuk pemeriksaan manual terhadap foto check-in harian di menu Absensi.
 */
class FaceEnrollmentController extends Controller
{
    public function index(Request $request, DocumentService $documents)
    {
        abort_unless(AdminPusatAccess::check(), 403);

        $users = User::where(fn ($q) => $q->whereHas('outletRoles')->orWhereHas('companyRoles'))
            ->with(['outletRoles', 'companyRoles.company', 'latestFaceEnrollment'])
            ->get()
            ->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'roleLabel' => collect([
                    ...$u->outletRoles->pluck('role'),
                    ...$u->companyRoles->map(fn ($r) => "{$r->role} ({$r->company->name})"),
                ])->implode(', '),
                'photoUrl' => $u->latestFaceEnrollment?->photo_path
                    ? $documents->url($u->latestFaceEnrollment->photo_path)
                    : null,
                'enrolledAt' => $u->latestFaceEnrollment?->enrolled_at?->format('d M Y H:i'),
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

    public function store(Request $request, DocumentService $documents)
    {
        abort_unless(AdminPusatAccess::check(), 403);

        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'photo' => ['required', 'image', 'max:5120'],
        ], [
            'photo.required' => 'Foto wajah wajib diambil atau diunggah.',
            'photo.image' => 'Berkas harus berupa gambar.',
        ]);

        $document = $documents->upload(
            file: $request->file('photo'),
            directory: 'face-enrollments',
            uploadedBy: Auth::user(),
            collection: 'face_enrollments',
            compressImage: true,
        );

        try {
            $enrollment = FaceEnrollment::create([
                'user_id' => $data['user_id'],
                'photo_path' => $document->path,
                'enrolled_at' => now(),
            ]);
            $documents->attachTo([$document], $enrollment);
        } catch (\Throwable $e) {
            $documents->delete($document);

            throw $e;
        }

        return back()->with('success', 'Foto wajah berhasil didaftarkan.');
    }
}
