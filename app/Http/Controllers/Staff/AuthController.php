<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Concerns\ThrottlesLogins;
use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
use App\Models\Company;
use App\Models\User;
use App\Models\UserCompanyRole;
use App\Services\ActivityLogger;
use App\Services\DocumentService;
use App\Services\Sdm\UserAdministrationService;
use App\Support\ReviewBypass;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;

/**
 * Login staf non-kasir (SPV Produksi/Packing/Pengiriman/dll — Fase 8 SCM).
 * Mendukung akun pribadi (kredensial personal + wajah) maupun kredensial bersama
 * perusahaan (kredensial perusahaan → pilih akun staf → wajah bila diperlukan).
 */
class AuthController extends Controller
{
    use ThrottlesLogins;

    public function create(Request $request)
    {
        if (Auth::check()) {
            return $this->redirectAfterLogin();
        }

        $session = $request->session();
        $companyId = $session->get('staff_login.company_id');
        $company = ($companyId && $session->has('staff_login.credential_verified_at'))
            ? Company::find($companyId)
            : null;

        if (! $company) {
            $this->clearStaffLoginSession($request);
            $company = new Company(['name' => 'CBMS']);
            $step = 'credential';
            $staffUsers = [];
            $selectedStaff = null;
        } elseif (! $session->get('staff_login.user_id')) {
            $step = 'select';
            $staffUsers = UserCompanyRole::query()
                ->with('user')
                ->where('company_id', $company->id)
                ->where('role', '!=', 'spv_regional')
                ->where('is_active', true)
                ->whereHas('user', fn ($q) => $q->where('is_active', true))
                ->get()
                ->unique('user_id')
                ->map(fn ($r) => [
                    'id' => $r->user->id,
                    'name' => $r->user->name,
                    'role' => UserAdministrationService::COMPANY_ROLES[$r->role] ?? $r->role,
                ])
                ->values();
            $selectedStaff = null;
        } else {
            $step = 'face';
            $staffUsers = [];
            $selectedStaff = User::find($session->get('staff_login.user_id'))?->only(['id', 'name']);
        }

        return Inertia::render('Staff/Login', [
            'company' => ['id' => $company->id, 'name' => $company->name],
            'step' => $step,
            'staffUsers' => $staffUsers,
            'selectedStaff' => $selectedStaff,
            'canBackToSelect' => $session->get('staff_login.mode') === 'shared',
        ]);
    }

    public function pickStaff(Request $request)
    {
        $session = $request->session();
        $companyId = $session->get('staff_login.company_id');

        if (! $companyId || ! $session->has('staff_login.credential_verified_at') || $session->get('staff_login.mode') !== 'shared') {
            abort(403);
        }

        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
        ]);

        $roleHere = UserCompanyRole::with('user')
            ->where('user_id', $data['user_id'])
            ->where('company_id', $companyId)
            ->where('role', '!=', 'spv_regional')
            ->where('is_active', true)
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->first();

        if (! $roleHere) {
            abort(403);
        }

        return $this->completeStaffLoginOrPromptFace($request, $roleHere->user, $roleHere);
    }

    /**
     * Kembali dari step "face" ke "select" saat login memakai kredensial bersama perusahaan.
     */
    public function backToSelect(Request $request)
    {
        if ($request->session()->get('staff_login.mode') !== 'shared') {
            return $this->resetCredential($request);
        }

        $request->session()->forget('staff_login.user_id');

        return redirect()->route('staff.login');
    }

    /**
     * "Bukan Anda? Ganti akun": batalkan langkah wajah / pilih staf yang menggantung
     * supaya bisa masuk dengan kredensial lain.
     */
    public function resetCredential(Request $request)
    {
        $this->clearStaffLoginSession($request);

        return redirect()->route('staff.login');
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

        $login = trim($data['username']);
        $user = User::findByLogin($login);

        $roleHere = ($user && $user->is_active)
            ? UserCompanyRole::where('user_id', $user->id)
                ->where('role', '!=', 'spv_regional')
                ->where('is_active', true)
                ->orderBy('id')
                ->first()
            : null;

        if ($user && $user->is_active && $roleHere && Hash::check($data['password'], $user->password)) {
            $this->loginSucceeded($request, 'staff');

            return $this->completeStaffLoginOrPromptFace($request, $user, $roleHere);
        }

        $sharedCompany = Company::where('is_active', true)
            ->where('shared_username', $login)
            ->whereNotNull('shared_password')
            ->first();

        if ($sharedCompany && Hash::check($data['password'], $sharedCompany->shared_password)) {
            $this->loginSucceeded($request, 'staff');
            $this->clearStaffLoginSession($request);
            $request->session()->regenerate();
            $request->session()->put('staff_login.mode', 'shared');
            $request->session()->put('staff_login.company_id', $sharedCompany->id);
            $request->session()->put('staff_login.credential_verified_at', now()->toIso8601String());

            return redirect()->route('staff.login');
        }

        ActivityLogger::log('auth.failed', 'Percobaan login gagal untuk username "'.($data['username'] ?? '').'"');
        $this->loginFailed($request, 'staff');

        return back()->withErrors(['password' => 'Username/email atau password salah, atau akun tidak memiliki peran aktif.']);
    }

    public function verifyFace(Request $request, DocumentService $documents)
    {
        $request->validate([
            'photo' => ['required', 'image', 'max:5120'],
        ], [
            'photo.required' => 'Foto check-in wajib diambil.',
            'photo.image' => 'Foto check-in harus berupa gambar.',
        ]);

        $session = $request->session();
        $userId = $session->get('staff_login.user_id');
        $companyId = $session->get('staff_login.company_id');

        if (! $userId || ! $companyId || ! $session->has('staff_login.credential_verified_at')) {
            abort(403);
        }

        $loggedInUser = User::findOrFail($userId);
        $doc = $documents->upload(
            file: $request->file('photo'),
            directory: 'attendance',
            uploadedBy: $loggedInUser,
            collection: 'attendance',
            compressImage: true,
        );

        try {
            $log = AttendanceLog::create([
                'user_id' => $userId,
                'company_id' => $companyId,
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

        Auth::login($loggedInUser);
        $this->clearStaffLoginSession($request);
        $session->regenerate();

        return $this->redirectAfterLogin();
    }

    protected function completeStaffLoginOrPromptFace(Request $request, User $user, UserCompanyRole $roleHere)
    {
        if (in_array($roleHere->role, ['admin_pusat', 'manajer_holding', 'owner'], true)) {
            Auth::login($user);
            $this->clearStaffLoginSession($request);
            $request->session()->regenerate();

            return $this->redirectAfterLogin();
        }

        if (
            config('review.demo_face_bypass')
            && ! app()->isProduction()
            && (in_array($roleHere->role, ['spv_produksi', 'spv_packing', 'spv_pengiriman'], true)
                || ReviewBypass::allows($user))
        ) {
            Auth::login($user);
            $this->clearStaffLoginSession($request);
            $request->session()->regenerate();

            return $this->redirectAfterLogin();
        }

        $request->session()->put('staff_login.user_id', $user->id);
        $request->session()->put('staff_login.company_id', $roleHere->company_id);
        $request->session()->put('staff_login.credential_verified_at', now()->toIso8601String());

        return redirect()->route('staff.login');
    }

    protected function clearStaffLoginSession(Request $request): void
    {
        $request->session()->forget([
            'staff_login.user_id',
            'staff_login.credential_verified_at',
            'staff_login.company_id',
            'staff_login.mode',
        ]);
    }

    public function logout(Request $request)
    {
        ActivityLogger::log('auth.logout', 'Logout');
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
        ActivityLogger::log('auth.login', 'Login ke panel');

        return Inertia::location(route('filament.admin.pages.dashboard'));
    }
}
