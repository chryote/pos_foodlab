<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Concerns\ThrottlesLogins;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\AttendanceLog;
use App\Models\CashHandover;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\DocumentService;
use App\Services\Kas\CashHandoverService;
use App\Support\ReviewBypass;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use RuntimeException;

class SpvController extends Controller
{
    use ResolvesCurrentOutlet;
    use ThrottlesLogins;

    /**
     * Halaman SPV berdiri sendiri — dipakai kalau SPV login lewat pintu depan
     * (tanpa kasir aktif sama sekali). Data panelnya sendiri sudah di-share
     * global lewat HandleInertiaRequests (props `spv.panel`), jadi di sini
     * cuma perlu render halamannya + pastikan sesi SPV memang aktif.
     */
    public function dashboard(Request $request)
    {
        if (! $request->session()->get('spv_session.active')) {
            return redirect()->route('pos.login');
        }

        $outlet = $this->currentOutlet();

        return Inertia::render('Pos/SpvDashboard', [
            'outlet' => ['id' => $outlet->id, 'name' => $outlet->name],
        ]);
    }

    public function verifyCredential(Request $request)
    {
        $data = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        if ($locked = $this->lockedOut($request, 'spv')) {
            return $locked;
        }

        $outlet = $this->currentOutlet();

        $user = User::findByLogin($data['username']);

        $isSpvHere = $user && $user->is_active && UserOutletRole::where('user_id', $user->id)
            ->where('outlet_id', $outlet->id)
            ->where('role', 'spv_regional')
            ->where('is_active', true)
            ->exists();

        if (! $user || ! $isSpvHere || ! Hash::check($data['password'], $user->password)) {
            $this->loginFailed($request, 'spv');

            return back()->withErrors(['password' => 'Username atau password SPV salah.']);
        }

        $this->loginSucceeded($request, 'spv');
        $request->session()->put('spv_session.user_id', $user->id);

        // Akun uji (config review.face_bypass_usernames, hanya non-produksi) melewati langkah wajah — sama seperti kasir uji.
        if (ReviewBypass::allows($user)) {
            $request->session()->put('spv_session.active', true);
        }

        return back();
    }

    public function verifyFace(Request $request, DocumentService $documents)
    {
        $request->validate([
            'photo' => ['required', 'image', 'max:5120'],
        ], [
            'photo.required' => 'Foto check-in wajib diambil.',
            'photo.image' => 'Foto check-in harus berupa gambar.',
        ]);

        $userId = $request->session()->get('spv_session.user_id');

        if (! $userId) {
            abort(403);
        }

        $spvUser = User::findOrFail($userId);
        $doc = $documents->upload(
            file: $request->file('photo'),
            directory: 'attendance',
            uploadedBy: $spvUser,
            collection: 'attendance',
            compressImage: true,
        );

        try {
            $log = AttendanceLog::create([
                'user_id' => $userId,
                'outlet_id' => $this->currentOutlet()->id,
                'verified_at' => now(),
                'method' => 'photo',
                'photo_path' => $doc->path,
                'verification_status' => 'menunggu',
            ]);
            $documents->attachTo([$doc], $log);
        } catch (\Throwable $e) {
            $documents->delete($doc);

            throw $e;
        }

        $request->session()->put('spv_session.active', true);

        return back();
    }

    /**
     * SCM/KAS Fase 10 — pengambilan kas fisik dari shift-shift yang SUDAH
     * ditutup. 1 handover bisa mencakup beberapa shift sekaligus.
     *
     * (2026-09-22, audit pra-klien kategori D: method takeSetoran() yang dulu
     * ada di sini dihapus — cuma flash message tanpa efek DB apa pun untuk
     * shift yang MASIH berjalan, sisa mockup sebelum modul KAS ini dibangun,
     * dan membingungkan berdampingan dengan flow handover asli di bawah.)
     */
    public function takeHandover(Request $request, CashHandoverService $service)
    {
        $data = $request->validate([
            'shift_ids' => ['required', 'array', 'min:1'],
            'shift_ids.*' => ['integer'],
            'total_kas_fisik' => ['required', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $outlet = $this->currentOutlet();
        $spvId = $request->session()->get('spv_session.user_id');

        try {
            $service->take($outlet, User::findOrFail($spvId), $data['shift_ids'], $data['total_kas_fisik'], $data['note'] ?? null);
        } catch (RuntimeException $e) {
            return back()->withErrors(['handover' => $e->getMessage()]);
        }

        return back()->with('success', 'Kas berhasil diambil dari shift terpilih.');
    }

    public function markHandoverDeposited(Request $request, CashHandover $cashHandover, CashHandoverService $service)
    {
        try {
            $service->markDeposited($cashHandover);
        } catch (RuntimeException $e) {
            return back()->withErrors(['handover' => $e->getMessage()]);
        }

        return back()->with('success', 'Handover ditandai sudah disetor ke bank.');
    }

    public function logout(Request $request)
    {
        $request->session()->forget(['spv_session.user_id', 'spv_session.active']);

        return back();
    }
}
