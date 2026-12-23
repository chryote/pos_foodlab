<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Concerns\ThrottlesLogins;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\DailyCredential;
use App\Models\Outlet;
use App\Models\PosChecklistItem;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\ActivityLogger;
use App\Services\DocumentService;
use App\Services\Pos\AttendanceService;
use App\Services\Pos\ShiftService;
use App\Services\Sdm\EmployeePinService;
use App\Support\ReviewBypass;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use RuntimeException;

class AuthController extends Controller
{
    use ResolvesCurrentOutlet;
    use ThrottlesLogins;

    public function create(Request $request)
    {
        if (Auth::check()) {
            return redirect()->route('pos.home');
        }

        $session = $request->session();
        $outletId = $session->get('pos_outlet_id');
        $outlet = $outletId ? Outlet::find($outletId) : null;
        $unresolved = ! $outlet;

        $role = $session->get('pos_login.role');
        $kasirId = $session->get('pos_login.kasir_id');
        $checkedInUserIds = $outlet ? app(AttendanceService::class)->checkedInUserIds($outlet) : [];

        $step = match (true) {
            ! $session->has('pos_login.credential_verified_at') => 'credential',
            $role === 'kasir' && ! $kasirId => 'select',
            ! $session->has('pos_login.pin_verified_at') => 'pin',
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
                ->orderBy('user_id')
                ->get()
                ->map(fn ($r) => [
                    'id' => $r->user->id,
                    'name' => $r->user->name,
                    'checkedIn' => in_array($r->user->id, $checkedInUserIds),
                ])
                ->values(),
            'step' => $step,
            'role' => $role,
            'selectedKasir' => $kasirId ? User::find($kasirId)?->only(['id', 'name']) : null,
            'spvName' => $role === 'spv' ? User::find($session->get('pos_login.spv_user_id'))?->name : null,
            'checklistItems' => PosChecklistItem::activeItems()
                ->map(fn (PosChecklistItem $item) => [
                    'id' => $item->key,
                    'label' => $item->label,
                ])
                ->values(),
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

        $request->session()->forget([
            'pos_login.pin_verified_at',
            'pos_login.face_verified_at',
        ]);
        $request->session()->put('pos_outlet_id', $outlet->id);
        $request->session()->put('pos_login.kasir_id', $data['kasir_id']);

        // Akun uji (config review.face_bypass_usernames) melewati langkah PIN & wajah — tanpa log absensi.
        if (ReviewBypass::allows(User::find($data['kasir_id']))) {
            $now = now()->toIso8601String();
            $request->session()->put('pos_login.pin_verified_at', $now);
            $request->session()->put('pos_login.face_verified_at', $now);
        }

        return redirect()->route('pos.login');
    }

    /**
     * Dari step "pin" atau "face" balik ke "select" — ganti kasir yang dipilih, TANPA
     * perlu mengetik ulang kredensial harian outlet (itu berlaku untuk seluruh
     * outlet, bukan per-kasir, jadi tidak perlu diulang).
     */
    public function backToSelect(Request $request)
    {
        $request->session()->forget([
            'pos_login.kasir_id',
            'pos_login.pin_verified_at',
            'pos_login.face_verified_at',
        ]);

        return redirect()->route('pos.login');
    }

    /**
     * Reset total ke step "credential" paling awal — dipakai dari step
     * "select" (kalau ternyata bukan outlet/kredensial yang benar) atau dari
     * step "pin"/"face" versi SPV (yang tidak punya step "select" untuk kembali).
     */
    public function restart(Request $request)
    {
        $request->session()->forget([
            'pos_outlet_id',
            'pos_login.role',
            'pos_login.kasir_id',
            'pos_login.spv_user_id',
            'pos_login.credential_verified_at',
            'pos_login.pin_verified_at',
            'pos_login.face_verified_at',
        ]);

        return redirect()->route('pos.login');
    }

    /**
     * Kredensial dicek terhadap DUA kemungkinan role — SPV (akun personal,
     * username atau email) dicek duluan karena identitasnya sudah pasti;
     * kalau tidak cocok, baru dicek sebagai kredensial harian kasir (shared
     * satu outlet, makanya masih perlu step "select" sesudahnya untuk tahu
     * siapa spesifiknya yang login).
     */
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

        $login = trim($data['username']);
        $session = $request->session();

        $sharedOutlet = Outlet::where('is_active', true)
            ->where('shared_username', $login)
            ->whereNotNull('shared_password')
            ->first();

        if ($sharedOutlet && Hash::check($data['password'], $sharedOutlet->shared_password)) {
            $this->loginSucceeded($request, 'pos');
            $session->forget([
                'pos_login.kasir_id',
                'pos_login.spv_user_id',
                'pos_login.pin_verified_at',
                'pos_login.face_verified_at',
            ]);
            $session->put('pos_outlet_id', $sharedOutlet->id);
            $session->put('pos_login.role', 'kasir');
            $session->put('pos_login.credential_verified_at', now()->toIso8601String());

            return redirect()->route('pos.login');
        }

        $credential = DailyCredential::where('valid_date', now()->toDateString())
            ->where('username', $login)
            ->with('outlet')
            ->get()
            ->first(fn (DailyCredential $c) => $c->outlet?->is_active && Hash::check($data['password'], $c->password_hash));

        if ($credential) {
            $this->loginSucceeded($request, 'pos');
            $session->forget([
                'pos_login.kasir_id',
                'pos_login.spv_user_id',
                'pos_login.pin_verified_at',
                'pos_login.face_verified_at',
            ]);
            $session->put('pos_outlet_id', $credential->outlet_id);
            $session->put('pos_login.role', 'kasir');
            $session->put('pos_login.credential_verified_at', now()->toIso8601String());

            return redirect()->route('pos.login');
        }

        $this->loginFailed($request, 'pos');

        return back()->withErrors([
            'password' => 'Username/email atau password salah, atau kredensial hari ini belum di-generate.',
        ]);
    }

    /**
     * Verifikasi PIN harian pegawai sebelum mengambil foto check-in absensi.
     */
    public function verifyPin(Request $request, EmployeePinService $pinService)
    {
        $session = $request->session();
        $role = $session->get('pos_login.role');

        if ($role !== 'kasir' || ! $session->has('pos_login.credential_verified_at')) {
            abort(403);
        }

        $userId = $session->get('pos_login.kasir_id');

        if (! $userId) {
            abort(403);
        }

        $user = User::findOrFail($userId);
        $throttleId = 'user-'.$user->id;

        if ($locked = $this->lockedOut($request, 'pos_pin', 'pin', $throttleId)) {
            return $locked;
        }

        $data = $request->validate([
            'pin' => ['required', 'string', 'digits:6'],
        ], [
            'pin.required' => 'PIN absensi wajib diisi.',
            'pin.digits' => 'PIN absensi harus terdiri dari 6 digit angka.',
        ]);

        $outlet = $this->currentOutlet();

        try {
            $pinService->verifyForUser($user, $data['pin'], $outlet, $role);
        } catch (RuntimeException $e) {
            $this->loginFailed($request, 'pos_pin', $throttleId, $user->username);

            return back()->withErrors(['pin' => $e->getMessage()]);
        }

        $this->loginSucceeded($request, 'pos_pin', $throttleId);
        $session->put('pos_login.pin_verified_at', now()->toIso8601String());

        return redirect()->route('pos.login');
    }

    /**
     * Foto check-in outlet — kasir atau SPV mengambil foto kamera saat masuk
     * untuk dicatat di log absensi dan diperiksa manual oleh admin di menu Absensi.
     */
    public function verifyFace(Request $request, DocumentService $documents, AttendanceService $attendance)
    {
        $session = $request->session();
        $role = $session->get('pos_login.role');

        if ($role !== 'kasir' || ! $session->has('pos_login.credential_verified_at') || ! $session->has('pos_login.pin_verified_at')) {
            abort(403);
        }

        $request->validate([
            'photo' => ['required', 'image', 'max:5120'],
        ], [
            'photo.required' => 'Foto check-in wajib diambil terlebih dahulu.',
            'photo.image' => 'Foto check-in harus berupa gambar.',
        ]);

        $kasirId = $session->get('pos_login.kasir_id');

        if (! $kasirId) {
            abort(403);
        }

        $kasir = User::findOrFail($kasirId);
        $attendance->recordPhotoCheckIn($kasir, $this->currentOutlet(), $request->file('photo'), $documents);

        $session->put('pos_login.face_verified_at', now()->toIso8601String());

        return redirect()->route('pos.login');
    }

    public function checkInOtherKasir(
        Request $request,
        EmployeePinService $pinService,
        DocumentService $documents,
        AttendanceService $attendance,
    ): RedirectResponse {
        $data = $request->validate([
            'kasir_id' => ['required', 'integer', 'exists:users,id'],
            'pin' => ['required', 'string', 'digits:6'],
            'photo' => ['required', 'image', 'max:5120'],
        ], [
            'kasir_id.required' => 'Pilih kasir yang akan dicatat absensinya.',
            'pin.required' => 'PIN absensi wajib diisi.',
            'pin.digits' => 'PIN absensi harus terdiri dari 6 digit angka.',
            'photo.required' => 'Foto check-in wajib diambil terlebih dahulu.',
            'photo.image' => 'Foto check-in harus berupa gambar.',
        ]);

        $outlet = $this->currentOutlet();
        $kasir = UserOutletRole::query()
            ->with('user')
            ->where('user_id', $data['kasir_id'])
            ->where('outlet_id', $outlet->id)
            ->where('role', 'kasir')
            ->where('is_active', true)
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->first()
            ?->user;

        if (! $kasir || $kasir->id === $request->user()->id) {
            return back()->withErrors(['kasir_id' => 'Kasir tidak aktif atau bukan karyawan lain di outlet ini.']);
        }

        if ($attendance->hasCheckedInToday($kasir, $outlet)) {
            return back()->withErrors(['kasir_id' => 'Kasir ini sudah melakukan absensi di outlet hari ini.']);
        }

        $throttleId = 'user-'.$kasir->id;

        if ($locked = $this->lockedOut($request, 'pos_pin', 'pin', $throttleId)) {
            return $locked;
        }

        try {
            $pinService->verifyForUser($kasir, $data['pin'], $outlet, 'kasir');
        } catch (RuntimeException $exception) {
            $this->loginFailed($request, 'pos_pin', $throttleId, $kasir->username);

            return back()->withErrors(['pin' => $exception->getMessage()]);
        }

        if (! $attendance->recordPhotoCheckIn($kasir, $outlet, $request->file('photo'), $documents)) {
            return back()->withErrors(['kasir_id' => 'Kasir ini sudah melakukan absensi di outlet hari ini.']);
        }

        $this->loginSucceeded($request, 'pos_pin', $throttleId);

        return back()->with('success', "Absensi {$kasir->name} berhasil dicatat.");
    }

    /**
     * Catat absen pulang (check-out) kasir outlet dari POS hanya dengan foto kamera.
     */
    public function checkOutKasir(
        Request $request,
        DocumentService $documents,
        AttendanceService $attendance,
    ): RedirectResponse {
        $data = $request->validate([
            'kasir_id' => ['required', 'integer', 'exists:users,id'],
            'photo' => ['required', 'image', 'max:5120'],
        ], [
            'kasir_id.required' => 'Pilih kasir yang akan check-out.',
            'photo.required' => 'Foto check-out wajib diambil terlebih dahulu.',
            'photo.image' => 'Foto check-out harus berupa gambar.',
        ]);

        $outlet = $this->currentOutlet();
        $kasir = UserOutletRole::query()
            ->with('user')
            ->where('user_id', $data['kasir_id'])
            ->where('outlet_id', $outlet->id)
            ->where('role', 'kasir')
            ->where('is_active', true)
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->first()
            ?->user;

        if (! $kasir) {
            return back()->withErrors(['kasir_id' => 'Kasir tidak aktif atau bukan karyawan di outlet ini.']);
        }

        try {
            $log = $attendance->recordPhotoCheckOut($kasir, $outlet, $request->file('photo'), $documents);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['kasir_id' => $exception->getMessage()]);
        }

        ActivityLogger::log(
            'attendance.checkout',
            "Mencatat check-out {$kasir->name} di {$outlet->name}",
            $log,
            ['outlet_id' => $outlet->id],
        );

        return back()->with('success', "Check-out {$kasir->name} berhasil dicatat.");
    }

    public function completeChecklist(Request $request, ShiftService $shiftService)
    {
        $activeKeys = PosChecklistItem::activeKeys();

        $data = $request->validate([
            'items' => $activeKeys === [] ? ['present', 'array'] : ['required', 'array'],
            'items.*' => $activeKeys === [] ? ['string'] : ['string', Rule::in($activeKeys)],
        ]);

        $submitted = array_unique($data['items'] ?? []);

        if (count(array_intersect($activeKeys, $submitted)) !== count($activeKeys)) {
            return back()->withErrors(['items' => 'Semua checklist harus diselesaikan.']);
        }

        $kasirId = $request->session()->get('pos_login.kasir_id');

        if (
            $request->session()->get('pos_login.role') !== 'kasir'
            || ! $kasirId
            || ! $request->session()->has('pos_login.pin_verified_at')
            || ! $request->session()->has('pos_login.face_verified_at')
        ) {
            abort(403);
        }

        Auth::login(User::findOrFail($kasirId));
        $request->session()->forget([
            'pos_login.role',
            'pos_login.kasir_id',
            'pos_login.credential_verified_at',
            'pos_login.pin_verified_at',
            'pos_login.face_verified_at',
        ]);
        $request->session()->regenerate();

        $outlet = $this->currentOutlet();

        if ($outlet->modal_awal !== null) {
            $shift = $shiftService->open($outlet, (int) $kasirId);

            return redirect()->route('pos.home')->with(
                'success',
                'Shift dibuka, modal awal Rp'.number_format($shift->modal_awal, 0, ',', '.').' otomatis digunakan.'
            );
        }

        return redirect()->route('pos.home');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('pos.login');
    }

    /**
     * Ganti kasir pada hari yang sama setelah tutup shift: keluarkan kasir aktif
     * namun pertahankan verifikasi outlet agar langsung kembali ke layar "Pilih Kasir".
     */
    public function switchKasir(Request $request): RedirectResponse
    {
        $outlet = $this->currentOutlet();

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $request->session()->put('pos_outlet_id', $outlet->id);
        $request->session()->put('pos_login.role', 'kasir');
        $request->session()->put('pos_login.credential_verified_at', now()->toIso8601String());

        return redirect()->route('pos.login');
    }
}
