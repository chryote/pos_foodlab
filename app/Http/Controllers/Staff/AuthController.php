<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Scm\Concerns\ResolvesCurrentCompanyDevice;
use App\Models\AttendanceLog;
use App\Models\FaceEnrollment;
use App\Models\User;
use App\Models\UserCompanyRole;
use App\Services\Pos\FaceRecognitionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;

/**
 * Login staf non-kasir (SPV Produksi/Packing/Pengiriman/dll — Fase 8 SCM).
 * Cuma 2 step (kredensial personal + wajah) — beda dari login kasir POS yang
 * 4 step (kredensial harian shared → pilih kasir → wajah → checklist):
 * kredensial di sini personal (identitas sudah pasti dari usernamenya sendiri,
 * sama seperti SPV Regional, jadi tidak perlu step "pilih nama"), dan tidak
 * ada checklist buka booth karena tidak relevan untuk fasilitas produksi/
 * packing/pengiriman.
 *
 * PENGECUALIAN role Filament — Admin Pusat/Manajer Holding/Owner (2026-09-22,
 * diperluas dari admin_pusat-saja ke 3 role sekaligus): step wajah di sini
 * SELALU tercatat sebagai absen (lihat verifyFace()) karena belum ada web app
 * absensi terpisah untuk staf non-kasir. Absensi tidak relevan untuk ketiga
 * role ini (bukan staf lapangan, akses lintas-PT tingkat Holding/Pusat, semua
 * berujung ke panel Filament yang sama — lihat redirectAfterLogin()) — jadi
 * ketiganya di-bypass langsung dari verifyCredential(), tidak lewat step
 * wajah sama sekali. Diperluas dari admin_pusat-saja karena Manajer
 * Holding/Owner sempat kepentok verifikasi wajah dengan wajah yang belum
 * pernah dienroll saat persiapan review klien — sama seperti admin_pusat,
 * keduanya tidak butuh absensi. SPV Produksi/Packing/Pengiriman TETAP 2 step
 * seperti biasa; kalau nanti web app absen terpisah sudah ada, pengecualian
 * ini bisa dicabut lagi.
 */
class AuthController extends Controller
{
    use ResolvesCurrentCompanyDevice;
    use \App\Http\Controllers\Concerns\ThrottlesLogins;

    public function create(Request $request)
    {
        if (Auth::check()) {
            return $this->redirectAfterLogin();
        }

        $company = $this->currentCompany($request);
        $session = $request->session();

        // Flag "sudah verifikasi kredensial, tinggal wajah" HARUS di-scope ke
        // company yang sama dengan saat kredensial itu diverifikasi (2026-09-23,
        // bug ditemukan setelah SPV Regional jadi role PERTAMA yang benar-benar
        // lewat 2-step ini — sebelumnya dorman karena semua role lain di-bypass,
        // jadi flag ini tidak pernah diisi sama sekali). Tanpa scoping ini,
        // browser yang baru saja mengisi kredensial SPV Regional (PT Penjualan)
        // lalu buka link login PT Produksi/Packing/Pengiriman di sesi yang sama
        // akan langsung disodori step "wajah" — padahal kredensial company BARU
        // itu belum pernah diverifikasi sama sekali.
        $verifiedForThisCompany = $company->id !== null
            && $session->get('staff_login.company_id') === $company->id
            && $session->has('staff_login.credential_verified_at');

        if (! $verifiedForThisCompany) {
            $session->forget(['staff_login.user_id', 'staff_login.credential_verified_at', 'staff_login.company_id']);
        }

        return Inertia::render('Staff/Login', [
            'company' => ['id' => $company->id, 'name' => $company->name],
            'step' => $verifiedForThisCompany ? 'face' : 'credential',
        ]);
    }

    /**
     * "Bukan Anda? Ganti akun": batalkan langkah wajah yang menggantung (kredensial sudah benar tetapi wajah belum
     * diverifikasi) supaya bisa masuk dengan akun lain. Tanpa ini, link login langsung menyodorkan kamera lagi.
     */
    public function resetCredential(Request $request)
    {
        $request->session()->forget(['staff_login.user_id', 'staff_login.credential_verified_at', 'staff_login.company_id']);

        return redirect()->route('staff.login');
    }

    /**
     * Login terbuka masa review: PT ditentukan dari peran aktif akun (bukan dari token di URL) dan cookie token PT itu
     * dipasang, sehingga langkah berikutnya (wajah, panel) berjalan seperti biasa. Hanya berpindah bila PT sekarang
     * belum diketahui atau akun ini tidak punya peran di sana.
     */
    protected function openLoginCompany(Request $request, ?User $user, \App\Models\Company $company): \App\Models\Company
    {
        if (! \App\Support\ReviewBypass::openLogin() || ! $user) {
            return $company;
        }

        $hasRoleHere = $company->id !== null && UserCompanyRole::where('user_id', $user->id)->where('company_id', $company->id)->where('is_active', true)->exists();

        if ($hasRoleHere) {
            return $company;
        }

        $companyId = UserCompanyRole::where('user_id', $user->id)->where('is_active', true)->orderBy('id')->value('company_id');
        $provisioning = $companyId ? \App\Models\DeviceProvisioning::where('company_id', $companyId)->where('status', 'aktif')->first() : null;

        if (! $provisioning) {
            return $company;
        }

        $request->attributes->set('companyDeviceProvisioning', $provisioning);
        \Illuminate\Support\Facades\Cookie::queue(\Illuminate\Support\Facades\Cookie::make('company_device_token', $provisioning->device_token, 60 * 24 * 365));

        return $provisioning->company;
    }

    public function verifyCredential(Request $request)
    {
        $data = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        if ($locked = $this->lockedOut($request, 'staff')) {
            return $locked;
        }

        $company = $this->currentCompany($request);
        $user = User::where('username', $data['username'])->first();
        $company = $this->openLoginCompany($request, $user, $company);

        $roleHere = $user ? UserCompanyRole::where('user_id', $user->id)
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->first() : null;

        // Akun yang dinonaktifkan Admin Pusat tidak bisa login (pesan sama dengan salah password
        // agar tidak membocorkan status akun).
        if (! $user || ! $user->is_active || ! $roleHere || ! Hash::check($data['password'], $user->password)) {
            \App\Services\ActivityLogger::log('auth.failed', 'Percobaan login gagal untuk username "'.($data['username'] ?? '').'"', null, ['company' => $company->name]);
            $this->loginFailed($request, 'staff');

            return back()->withErrors(['password' => 'Username atau password salah, atau tidak terdaftar di PT ini.']);
        }

        $this->loginSucceeded($request, 'staff');

        if (in_array($roleHere->role, ['admin_pusat', 'manajer_holding', 'owner'], true)) {
            Auth::login($user);
            $request->session()->regenerate();

            return $this->redirectAfterLogin();
        }

        // Bypass SEMENTARA masa review klien (config('review.demo_face_bypass'),
        // WAJIB dicabut sebelum go-live) — SPV Produksi/Packing/Pengiriman
        // normalnya tetap 2 step wajah asli seperti SPV lapangan lain, tapi
        // akun demo mereka di halaman ringkasan ERP tidak punya wajah
        // terdaftar. Beda dari pengecualian admin_pusat/manajer_holding/owner
        // di atas (itu permanen, bukan cuma untuk masa review).
        if (
            config('review.demo_face_bypass')
            && (in_array($roleHere->role, ['spv_produksi', 'spv_packing', 'spv_pengiriman'], true)
                || \App\Support\ReviewBypass::allows($user))
        ) {
            Auth::login($user);
            $request->session()->regenerate();

            return $this->redirectAfterLogin();
        }

        $request->session()->put('staff_login.user_id', $user->id);
        $request->session()->put('staff_login.company_id', $company->id);
        $request->session()->put('staff_login.credential_verified_at', now()->toIso8601String());

        return redirect()->route('staff.login');
    }

    public function verifyFace(Request $request, FaceRecognitionService $faceRecognition)
    {
        $data = $request->validate([
            'descriptor' => ['required', 'array', 'size:128'],
            'descriptor.*' => ['numeric'],
        ]);

        $session = $request->session();
        $userId = $session->get('staff_login.user_id');
        $company = $this->currentCompany($request);

        // Guard company_id juga (2026-09-23, sama root cause dengan fix di
        // create()) — tanpa ini, kalau langkah wajah tetap ke-trigger untuk
        // company yang SALAH (mis. link/tab lama), yang ter-Auth::login() &
        // ter-attendance-log adalah user dari verifikasi kredensial company
        // LAIN, bukan identitas yang sungguhan dimaksud untuk company ini.
        if (! $userId || ! $session->has('staff_login.credential_verified_at') || $session->get('staff_login.company_id') !== $company->id) {
            abort(403);
        }

        $enrollment = FaceEnrollment::where('user_id', $userId)->latest('enrolled_at')->first();

        if (! $enrollment) {
            return back()->withErrors(['descriptor' => 'Wajah belum terdaftar. Lakukan enrollment terlebih dahulu.']);
        }

        $stored = json_decode($enrollment->embedding_data, true);

        if (! $faceRecognition->matches($data['descriptor'], $stored)) {
            return back()->withErrors(['descriptor' => 'Wajah tidak cocok, silakan coba lagi.']);
        }

        AttendanceLog::create([
            'user_id' => $userId,
            'company_id' => $company->id,
            'verified_at' => now(),
            'method' => 'face_recognition',
        ]);

        $loggedInUser = User::findOrFail($userId);
        Auth::login($loggedInUser);
        $session->forget(['staff_login.user_id', 'staff_login.credential_verified_at', 'staff_login.company_id']);
        $session->regenerate();

        return $this->redirectAfterLogin();
    }

    public function logout(Request $request)
    {
        \App\Services\ActivityLogger::log('auth.logout', 'Logout');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('staff.login');
    }

    /**
     * Tujuan setelah login lewat controller ini — SELALU ke panel Filament
     * `/admin` sejak migrasi SCM (2026-09-23) melengkapi migrasi Fase 7
     * (2026-09-22): keenam role yang login lewat controller ini (admin_pusat/
     * manajer_holding/owner/spv_produksi/spv_packing/spv_pengiriman — lihat
     * enum kolom `user_company_roles.role`) sekarang semuanya berujung ke
     * Filament, TIDAK ADA LAGI role yang mendarat di `staff.home` (halaman
     * itu sendiri sudah dihapus bersama seluruh shell Inertia-nya —
     * `Staff/Home.jsx`, `Sidebar.jsx`, `BackOfficeShell.jsx`, `staffNav.js`).
     * SPV Regional & Kasir POS TIDAK lewat controller ini sama sekali —
     * mereka login lewat `Pos\AuthController` (device outlet, bukan
     * company), tetap 100% Inertia seperti semula.
     *
     * Pakai `Inertia::location()`, BUKAN `redirect()->route()` biasa —
     * login form ini di-submit lewat Inertia (XHR ber-header X-Inertia), dan
     * redirect 302 biasa yang berakhir di respons non-Inertia (HTML
     * Filament, tanpa header X-Inertia) membuat Inertia client menganggapnya
     * respons "tak terduga" lalu me-render-nya di dalam iframe sandbox debug
     * bawaan Inertia (bukan navigasi halaman sungguhan) — dikonfirmasi
     * langsung dari source `@inertiajs/core`
     * (`handleNonInertiaResponse()` jatuh ke `dialog_default.show()` kalau
     * status bukan 409+x-inertia-location). `Inertia::location()` mengirim
     * 409 + header `X-Inertia-Location` yang justru dikenali Inertia sebagai
     * sinyal resmi "lakukan window.location penuh ke sini".
     */
    protected function redirectAfterLogin()
    {
        \App\Services\ActivityLogger::log('auth.login', 'Login ke panel');

        return Inertia::location(route('filament.admin.pages.dashboard'));
    }
}
