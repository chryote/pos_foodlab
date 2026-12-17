<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\AttendanceLog;
use App\Models\FaceEnrollment;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Pos\FaceRecognitionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;

class AuthController extends Controller
{
    use ResolvesCurrentOutlet;
    use \App\Http\Controllers\Concerns\ThrottlesLogins;

    protected const CHECKLIST_ITEMS = ['meja', 'tv', 'mesin', 'alat'];

    public function create(Request $request)
    {
        if (Auth::check()) {
            return redirect()->route('pos.home');
        }
        if ($request->session()->get('spv_session.active')) {
            return redirect()->route('pos.spv.dashboard');
        }

        $outlet = $this->currentOutlet();
        // Login terbuka masa review tanpa token: outlet belum diketahui (ditentukan dari username saat login).
        $unresolved = ! $request->attributes->get('device_outlet_id');
        $session = $request->session();

        $role = $session->get('pos_login.role');
        $kasirId = $session->get('pos_login.kasir_id');

        $step = match (true) {
            ! $session->has('pos_login.credential_verified_at') => 'credential',
            $role === 'kasir' && ! $kasirId => 'select',
            ! $session->has('pos_login.face_verified_at') => 'face',
            default => 'checklist',
        };

        return Inertia::render('Pos/Login', [
            'outlet' => $unresolved ? ['id' => null, 'name' => 'Aplikasi Kasir — outlet ditentukan dari username'] : ['id' => $outlet->id, 'name' => $outlet->name],
            'kasirs' => $unresolved ? [] : UserOutletRole::query()
                ->with('user')
                ->where('outlet_id', $outlet->id)
                ->where('role', 'kasir')
                ->where('is_active', true)
                ->whereHas('user', fn ($q) => $q->where('is_active', true))   // akun dinonaktifkan tidak muncul
                ->get()
                ->map(fn ($r) => ['id' => $r->user->id, 'name' => $r->user->name])
                ->values(),
            'step' => $step,
            'role' => $role,
            'selectedKasir' => $kasirId ? User::find($kasirId)?->only(['id', 'name']) : null,
            'spvName' => $role === 'spv' ? User::find($session->get('pos_login.spv_user_id'))?->name : null,
        ]);
    }

    public function pickKasir(Request $request)
    {
        if ($request->session()->get('pos_login.role') !== 'kasir') {
            abort(403);
        }

        $data = $request->validate([
            'kasir_id' => 'required|exists:users,id',
        ]);

        $outlet = $this->currentOutlet();
        $isKasirHere = UserOutletRole::where('user_id', $data['kasir_id'])
            ->where('outlet_id', $outlet->id)
            ->where('role', 'kasir')
            ->where('is_active', true)
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->exists();

        if (! $isKasirHere) {
            abort(403);
        }

        $request->session()->put('pos_login.kasir_id', $data['kasir_id']);

        // Akun uji (config review.face_bypass_usernames) melewati langkah wajah — tanpa log absensi.
        if (\App\Support\ReviewBypass::allows(User::find($data['kasir_id']))) {
            $request->session()->put('pos_login.face_verified_at', now()->toIso8601String());
        }

        return redirect()->route('pos.login');
    }

    /**
     * Dari step "face" balik ke "select" — ganti kasir yang dipilih, TANPA
     * perlu mengetik ulang kredensial harian outlet (itu berlaku untuk seluruh
     * outlet, bukan per-kasir, jadi tidak perlu diulang).
     */
    public function backToSelect(Request $request)
    {
        $request->session()->forget([
            'pos_login.kasir_id',
            'pos_login.face_verified_at',
        ]);

        return redirect()->route('pos.login');
    }

    /**
     * Reset total ke step "credential" paling awal — dipakai dari step
     * "select" (kalau ternyata bukan outlet/kredensial yang benar) atau dari
     * step "face" versi SPV (yang tidak punya step "select" untuk kembali).
     */
    public function restart(Request $request)
    {
        $request->session()->forget([
            'pos_login.role',
            'pos_login.kasir_id',
            'pos_login.spv_user_id',
            'pos_login.credential_verified_at',
            'pos_login.face_verified_at',
        ]);

        return redirect()->route('pos.login');
    }

    /**
     * Kredensial dicek terhadap DUA kemungkinan role — SPV (akun personal)
     * dicek duluan karena identitasnya sudah pasti dari usernamenya sendiri;
     * kalau tidak cocok, baru dicek sebagai kredensial harian kasir (shared
     * satu outlet, makanya masih perlu step "select" sesudahnya untuk tahu
     * siapa spesifiknya yang login).
     */
    /**
     * Login terbuka masa review: outlet ditentukan dari username — kredensial harian kasir memuat nama outlet
     * (`kotabaru-1004`), akun SPV Regional dari outlet wilayahnya — lalu cookie token perangkat outlet itu dipasang.
     */
    protected function openLoginOutlet(Request $request, string $username): ?\App\Models\Outlet
    {
        if (! \App\Support\ReviewBypass::openLogin()) {
            return null;
        }

        $current = $request->attributes->get('device_outlet_id');
        $target = \App\Models\DailyCredential::where('valid_date', now()->toDateString())->where('username', $username)->value('outlet_id');

        if (! $target) {
            $spv = User::where('username', $username)->first();
            $ids = $spv ? UserOutletRole::where('user_id', $spv->id)->where('role', 'spv_regional')->where('is_active', true)->orderBy('outlet_id')->pluck('outlet_id') : collect();
            $target = $ids->contains($current) ? $current : $ids->first();
        }

        if (! $target || (int) $target === (int) $current) {
            return null;
        }

        $token = \App\Models\DeviceProvisioning::where('outlet_id', $target)->where('status', 'aktif')->value('device_token');

        if (! $token) {
            return null;
        }

        $request->attributes->set('device_outlet_id', $target);
        \Illuminate\Support\Facades\Cookie::queue(\Illuminate\Support\Facades\Cookie::make('device_token', $token, 60 * 24 * 365));

        return \App\Models\Outlet::find($target);
    }

    public function verifyCredential(Request $request)
    {
        $data = $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        // Kredensial harian kasir hanya 6 digit — paling rentan ditebak, wajib dibatasi.
        if ($locked = $this->lockedOut($request, 'pos')) {
            return $locked;
        }

        $outlet = $this->openLoginOutlet($request, $data['username']) ?? $this->currentOutlet();

        $spvUser = User::where('username', $data['username'])->first();
        $isSpvHere = $spvUser && $spvUser->is_active && UserOutletRole::where('user_id', $spvUser->id)
            ->where('outlet_id', $outlet->id)
            ->where('role', 'spv_regional')
            ->where('is_active', true)
            ->exists();

        if ($spvUser && $isSpvHere && Hash::check($data['password'], $spvUser->password)) {
            $this->loginSucceeded($request, 'pos');

            // Bypass SEMENTARA masa review klien (config('review.demo_face_bypass'),
            // WAJIB dicabut sebelum go-live) — akun demo SPV Regional di
            // halaman ringkasan ERP tidak punya wajah terdaftar, jadi step
            // wajah dilewati total (sama seperti bypass admin_pusat di
            // Staff\AuthController), bukan cuma dilonggarkan pencocokannya.
            // Kasir POS TIDAK ikut dibypass — itu memang mau didemokan
            // sungguhan ke klien lewat /pos/dev/enroll-face.
            if (\App\Support\ReviewBypass::allows($spvUser)) {   // hanya akun uji (tes.spv); spv1 tetap wajib wajah
                $request->session()->put('spv_session.user_id', $spvUser->id);
                $request->session()->put('spv_session.active', true);
                $request->session()->regenerate();

                return redirect()->route('pos.spv.dashboard');
            }

            $request->session()->put('pos_login.role', 'spv');
            $request->session()->put('pos_login.spv_user_id', $spvUser->id);
            $request->session()->put('pos_login.credential_verified_at', now()->toIso8601String());

            return redirect()->route('pos.login');
        }

        $credential = $outlet->dailyCredentials()
            ->where('valid_date', now()->toDateString())
            ->first();

        if (
            $credential
            && $credential->username === $data['username']
            && Hash::check($data['password'], $credential->password_hash)
        ) {
            $this->loginSucceeded($request, 'pos');
            $request->session()->put('pos_login.role', 'kasir');
            $request->session()->put('pos_login.credential_verified_at', now()->toIso8601String());

            return redirect()->route('pos.login');
        }

        $this->loginFailed($request, 'pos');

        return back()->withErrors([
            'password' => 'Username atau password salah, atau kredensial hari ini belum di-generate.',
        ]);
    }

    /**
     * Verifikasi wajah nyata (Fase 4, add-on) — deskriptor 128-dimensi dihitung
     * di browser (face-api.js), dicocokkan di sini terhadap embedding tersimpan
     * milik kasir yang sedang login (bukan dibandingkan client-side, supaya
     * tidak bisa dipalsukan dari sisi klien).
     */
    public function verifyFace(Request $request, FaceRecognitionService $faceRecognition)
    {
        $data = $request->validate([
            'descriptor' => ['required', 'array', 'size:128'],
            'descriptor.*' => ['numeric'],
        ]);

        $session = $request->session();
        $role = $session->get('pos_login.role');

        if (! $role || ! $session->has('pos_login.credential_verified_at')) {
            abort(403);
        }

        if ($role === 'spv') {
            $spvUserId = $session->get('pos_login.spv_user_id');
            $enrollment = FaceEnrollment::where('user_id', $spvUserId)->latest('enrolled_at')->first();

            if (! $enrollment) {
                return back()->withErrors([
                    'descriptor' => 'Wajah belum terdaftar untuk SPV ini. Lakukan enrollment terlebih dahulu.',
                ]);
            }

            $stored = json_decode($enrollment->embedding_data, true);

            if (! $faceRecognition->matches($data['descriptor'], $stored)) {
                return back()->withErrors(['descriptor' => 'Wajah tidak cocok, silakan coba lagi.']);
            }

            // SPV tidak lewat Auth::login() — sesi SPV memang sengaja terpisah
            // dari sesi kasir (lihat SpvController), supaya konsisten dengan
            // login SPV lewat overlay saat kasir sedang aktif.
            $session->put('spv_session.user_id', $spvUserId);
            $session->put('spv_session.active', true);
            $session->forget(['pos_login.role', 'pos_login.spv_user_id', 'pos_login.credential_verified_at']);
            $session->regenerate();

            return redirect()->route('pos.spv.dashboard');
        }

        $kasirId = $session->get('pos_login.kasir_id');

        if (! $kasirId) {
            abort(403);
        }

        $enrollment = FaceEnrollment::where('user_id', $kasirId)->latest('enrolled_at')->first();

        if (! $enrollment) {
            return back()->withErrors([
                'descriptor' => 'Wajah belum terdaftar untuk kasir ini. Lakukan enrollment terlebih dahulu.',
            ]);
        }

        $stored = json_decode($enrollment->embedding_data, true);

        if (! $faceRecognition->matches($data['descriptor'], $stored)) {
            return back()->withErrors(['descriptor' => 'Wajah tidak cocok, silakan coba lagi.']);
        }

        AttendanceLog::create([
            'user_id' => $kasirId,
            'outlet_id' => $this->currentOutlet()->id,
            'verified_at' => now(),
            'method' => 'face_recognition',
        ]);

        $session->put('pos_login.face_verified_at', now()->toIso8601String());

        return redirect()->route('pos.login');
    }

    public function completeChecklist(Request $request)
    {
        $data = $request->validate([
            'items' => ['required', 'array'],
            'items.*' => ['string', 'in:'.implode(',', self::CHECKLIST_ITEMS)],
        ]);

        if (count(array_unique($data['items'])) !== count(self::CHECKLIST_ITEMS)) {
            return back()->withErrors(['items' => 'Semua checklist harus diselesaikan.']);
        }

        $kasirId = $request->session()->get('pos_login.kasir_id');

        if (
            $request->session()->get('pos_login.role') !== 'kasir'
            || ! $kasirId
            || ! $request->session()->has('pos_login.face_verified_at')
        ) {
            abort(403);
        }

        Auth::login(User::findOrFail($kasirId));
        $request->session()->forget([
            'pos_login.role',
            'pos_login.kasir_id',
            'pos_login.credential_verified_at',
            'pos_login.face_verified_at',
        ]);
        $request->session()->regenerate();

        return redirect()->route('pos.home');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('pos.login');
    }
}
