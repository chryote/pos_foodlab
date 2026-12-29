<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Concerns\ThrottlesLogins;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\DailyCredential;
use App\Models\Outlet;
use App\Models\PosChecklistItem;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\ActivityLogger;
use App\Services\DocumentService;
use App\Services\Pos\AttendanceService;
use App\Services\Pos\ShiftService;
use App\Services\Sdm\UserAdministrationService;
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

    public function create(Request $request, AttendanceService $attendance)
    {
        $session = $request->session();

        if (Auth::check() && ! $session->get('pos_login.pending_checklist')) {
            return redirect()->route('pos.home');
        }

        $outletId = $session->get('pos_outlet_id');
        $outlet = $outletId ? Outlet::find($outletId) : null;
        $unresolved = ! $outlet;

        $checkedInMap = $session->get('pos_login.checked_in_staff', []);

        $step = match (true) {
            $session->get('pos_login.pending_checklist') && Auth::check() => 'checklist',
            ! $session->has('pos_login.credential_verified_at') => 'credential',
            ! $session->has('pos_login.pin_verified_at') => 'pin',
            ! $session->has('pos_login.face_verified_at') => 'face',
            default => 'assign',
        };

        $staffList = $unresolved
            ? collect()
            : UserOutletRole::query()
                ->with('user')
                ->where('outlet_id', $outlet->id)
                ->whereIn('role', ['kasir', 'barista'])
                ->where('is_active', true)
                ->whereHas('user', fn ($q) => $q->where('is_active', true))
                ->orderByRaw("case when role = 'kasir' then 0 else 1 end")
                ->orderBy('user_id')
                ->get()
                ->unique('user_id')
                ->map(fn (UserOutletRole $r) => [
                    'id' => $r->user->id,
                    'name' => $r->user->name,
                    'outletRole' => $r->role,
                    'outletRoleLabel' => UserAdministrationService::OUTLET_ROLES[$r->role] ?? $r->role,
                    'shift' => $r->shift,
                    'shiftLabel' => $r->shift ? (UserAdministrationService::OUTLET_SHIFTS[$r->shift] ?? "Shift {$r->shift}") : null,
                    'checkedIn' => isset($checkedInMap[$r->user->id]),
                    'checkedInAt' => $checkedInMap[$r->user->id]['checked_in_at'] ?? null,
                    'canBypassFace' => ReviewBypass::allows($r->user),
                ])
                ->values();

        $checkedInStaff = $staffList
            ->filter(fn (array $s) => $s['checkedIn'])
            ->values();

        $resumeShiftId = $session->get('pos_resume_shift_id');
        $resumeShift = $step === 'assign' && $resumeShiftId && $outlet
            ? Shift::query()
                ->with('staff.attendanceLog')
                ->whereKey($resumeShiftId)
                ->where('outlet_id', $outlet->id)
                ->where('status', 'berjalan')
                ->first()
            : null;

        if ($step === 'assign' && $resumeShiftId && ! $resumeShift) {
            $session->forget('pos_resume_shift_id');
        }

        $resumeStaffRows = $resumeShift?->staff->keyBy('user_id') ?? collect();
        $resumeShiftStaff = $resumeShift
            ? $staffList->map(function (array $staff) use ($checkedInMap, $resumeStaffRows) {
                $row = $resumeStaffRows->get($staff['id']);
                $checkedOut = $row?->attendanceLog?->checked_out_at !== null;
                $checkedIn = isset($checkedInMap[$staff['id']]) && ! $checkedOut;

                return [
                    ...$staff,
                    'shiftRole' => $row?->role,
                    'checkedIn' => $checkedIn,
                    'checkedOut' => $checkedOut,
                    'canSelectKasir' => $checkedIn && ! $checkedOut,
                ];
            })->values()
            : collect();

        $kasirId = $resumeShift?->kasir_id
            ?? (Auth::check() ? Auth::id() : $session->get('pos_login.kasir_id'));
        $selectedKasir = $kasirId ? User::find($kasirId)?->only(['id', 'name']) : null;
        $baristas = $selectedKasir
            ? $checkedInStaff->filter(fn (array $s) => $s['id'] !== $selectedKasir['id'])->values()
            : collect();

        return Inertia::render('Pos/Login', [
            'outlet' => $unresolved
                ? ['id' => null, 'name' => 'Aplikasi Kasir — outlet ditentukan dari username']
                : ['id' => $outlet->id, 'name' => $outlet->name],
            'kasirs' => $staffList,
            'staff' => $staffList,
            'checkedInStaff' => $checkedInStaff,
            'resumeShiftStaff' => $resumeShiftStaff,
            'resumeShiftKasirId' => $resumeShift?->kasir_id,
            'step' => $step,
            'role' => $session->get('pos_login.role'),
            'selectedKasir' => $selectedKasir,
            'baristas' => $baristas,
            'checklistItems' => PosChecklistItem::activeItems()
                ->map(fn (PosChecklistItem $item) => [
                    'id' => $item->key,
                    'label' => $item->label,
                ])
                ->values(),
        ]);
    }

    public function verifyCredential(Request $request)
    {
        $data = $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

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
            $this->resetLoginProgress($session);
            $session->regenerate();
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
            $this->resetLoginProgress($session);
            $session->regenerate();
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
     * Step 2: Verifikasi PIN Outlet (diatur oleh Admin Pusat di Sistem > Outlet).
     */
    public function verifyPin(Request $request)
    {
        $session = $request->session();

        if (! $session->has('pos_login.credential_verified_at')) {
            abort(403);
        }

        $outlet = $this->currentOutlet();
        $throttleId = 'outlet-'.$outlet->id;

        if ($locked = $this->lockedOut($request, 'pos_pin', 'pin', $throttleId)) {
            return $locked;
        }

        $data = $request->validate([
            'pin' => ['required', 'string', 'digits:6'],
        ], [
            'pin.required' => 'PIN outlet wajib diisi.',
            'pin.digits' => 'PIN outlet harus terdiri dari 6 digit angka.',
        ]);

        if (blank($outlet->pin_hash)) {
            return back()->withErrors([
                'pin' => 'PIN outlet belum diatur. Hubungi Admin Pusat untuk mengatur PIN di menu Sistem > Outlet.',
            ]);
        }

        if (! $outlet->verifyOutletPin($data['pin'])) {
            $this->loginFailed($request, 'pos_pin', $throttleId, $outlet->name);

            ActivityLogger::log(
                'outlet.pin_failed',
                "Percobaan input PIN outlet salah di {$outlet->name}",
                $outlet,
                ['outlet_id' => $outlet->id],
            );

            return back()->withErrors(['pin' => 'PIN outlet salah.']);
        }

        $this->loginSucceeded($request, 'pos_pin', $throttleId);

        ActivityLogger::log(
            'outlet.pin_verified',
            "Verifikasi PIN outlet berhasil di {$outlet->name}",
            $outlet,
            ['outlet_id' => $outlet->id],
        );

        $session->put('pos_login.pin_verified_at', now()->toIso8601String());

        $resumeShiftId = $session->get('pos_resume_shift_id');
        $resumeShift = $resumeShiftId
            ? Shift::query()
                ->with('staff.attendanceLog')
                ->whereKey($resumeShiftId)
                ->where('outlet_id', $outlet->id)
                ->where('status', 'berjalan')
                ->first()
            : null;

        if ($resumeShiftId && ! $resumeShift) {
            $session->forget('pos_resume_shift_id');
        }

        if ($resumeShift) {
            $checkedInMap = $resumeShift->staff
                ->filter(fn ($row) => $row->attendanceLog?->checked_out_at === null)
                ->mapWithKeys(fn ($row) => [
                    $row->user_id => [
                        'attendance_log_id' => $row->attendance_log_id,
                        'checked_in_at' => $row->attendanceLog?->verified_at?->toIso8601String()
                            ?? $row->assigned_at?->toIso8601String()
                            ?? $resumeShift->opened_at?->toIso8601String(),
                    ],
                ])
                ->all();

            if ($checkedInMap === [] && $resumeShift->staff->isEmpty()) {
                $checkedInMap[$resumeShift->kasir_id] = [
                    'attendance_log_id' => null,
                    'checked_in_at' => $resumeShift->opened_at?->toIso8601String(),
                ];
            }

            if ($checkedInMap !== []) {
                $session->put('pos_login.checked_in_staff', $checkedInMap);
                $session->put('pos_login.face_verified_at', now()->toIso8601String());
            }
        }

        return redirect()->route('pos.login');
    }

    /**
     * Step 3: Absensi wajah (foto kamera) untuk setiap karyawan yang bertugas pada shift ini.
     */
    public function verifyFace(
        Request $request,
        DocumentService $documents,
        AttendanceService $attendance,
        ShiftService $shiftService,
    ) {
        $session = $request->session();

        if (! $session->has('pos_login.credential_verified_at') || ! $session->has('pos_login.pin_verified_at')) {
            abort(403);
        }

        $outlet = $this->currentOutlet();

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'photo' => ['nullable', 'image', 'max:5120'],
        ], [
            'user_id.required' => 'Pilih karyawan yang melakukan absensi.',
            'photo.image' => 'Foto absensi harus berupa gambar.',
        ]);

        $staff = $this->findActiveOutletStaff((int) $data['user_id'], $outlet);

        if (! $staff) {
            abort(403);
        }

        $canBypass = ReviewBypass::allows($staff);

        if (! $canBypass && ! $request->hasFile('photo')) {
            return back()->withErrors(['photo' => 'Foto absensi wajah wajib diambil terlebih dahulu.']);
        }

        $resumeShiftId = $session->get('pos_resume_shift_id');
        $resumeShift = $resumeShiftId
            ? Shift::query()
                ->whereKey($resumeShiftId)
                ->where('outlet_id', $outlet->id)
                ->where('status', 'berjalan')
                ->first()
            : null;

        if ($resumeShiftId && ! $resumeShift) {
            $session->forget('pos_resume_shift_id');
        }

        $checkedInMap = $session->get('pos_login.checked_in_staff', []);
        $logId = $checkedInMap[$staff->id]['attendance_log_id'] ?? null;
        $checkedInAt = $checkedInMap[$staff->id]['checked_in_at'] ?? now()->toIso8601String();
        $reusedExistingLog = false;

        if ($request->hasFile('photo')) {
            $log = $attendance->recordPhotoCheckIn($staff, $outlet, $request->file('photo'), $documents, $resumeShift);

            if (! $log) {
                $existingOpen = $attendance->openLog($staff, $outlet, $resumeShift);
                $activeShiftId = $existingOpen?->shift_id ?? $resumeShift?->id;
                $activeShift = $activeShiftId
                    ? Shift::query()
                        ->whereKey($activeShiftId)
                        ->where('outlet_id', $outlet->id)
                        ->where('status', 'berjalan')
                        ->first()
                    : null;

                if ($existingOpen && $activeShift) {
                    $resumeShiftId = $session->get('pos_resume_shift_id');
                    if ($resumeShiftId && (int) $resumeShiftId !== $activeShift->id) {
                        return back()->withErrors(['user_id' => "{$staff->name} sudah tercatat pada shift aktif lain."]);
                    }

                    $shiftService->attachStaffToShift($activeShift, $staff, $existingOpen, 'barista');
                    $session->put('pos_resume_shift_id', $activeShift->id);
                    $logId = $existingOpen->id;
                    $checkedInAt = $existingOpen->verified_at->toIso8601String();
                    $reusedExistingLog = true;
                } elseif ($existingOpen && $existingOpen->shift_id === null) {
                    $logId = $existingOpen->id;
                    $checkedInAt = $existingOpen->verified_at->toIso8601String();
                    $reusedExistingLog = true;
                } elseif (! isset($checkedInMap[$staff->id]) && $existingOpen) {
                    return back()->withErrors(['user_id' => "{$staff->name} masih memiliki absensi aktif yang belum check-out."]);
                } else {
                    $logId = $existingOpen?->id ?? $logId;
                    $checkedInAt = $existingOpen?->verified_at?->toIso8601String() ?? $checkedInAt;
                }
            } else {
                $logId = $log->id;
                $checkedInAt = $log->verified_at->toIso8601String();
            }
        }

        $checkedInMap[$staff->id] = [
            'attendance_log_id' => $logId,
            'checked_in_at' => $checkedInAt,
        ];
        $session->put('pos_login.checked_in_staff', $checkedInMap);

        $message = $reusedExistingLog
            ? "Presensi aktif {$staff->name} digunakan kembali."
            : "Absensi {$staff->name} berhasil dicatat.";

        return redirect()->route('pos.login')->with('success', $message);
    }

    /**
     * Lanjut dari step absensi wajah ke penentuan 1 Kasir (lainnya Barista).
     */
    public function finishAttendance(Request $request): RedirectResponse
    {
        $session = $request->session();

        if (! $session->has('pos_login.credential_verified_at') || ! $session->has('pos_login.pin_verified_at')) {
            abort(403);
        }

        $checkedInMap = $session->get('pos_login.checked_in_staff', []);

        if ($checkedInMap === []) {
            return back()->withErrors(['user_id' => 'Minimal 1 karyawan wajib melakukan absensi wajah terlebih dahulu.']);
        }

        $session->put('pos_login.face_verified_at', now()->toIso8601String());

        return redirect()->route('pos.login');
    }

    /**
     * Step 4 -> Step 5: Set 1 karyawan sebagai Kasir (lainnya Barista), lalu login berhasil.
     */
    public function pickKasir(Request $request)
    {
        $session = $request->session();

        if (! $session->has('pos_login.credential_verified_at') || ! $session->has('pos_login.pin_verified_at')) {
            abort(403);
        }

        $data = $request->validate([
            'kasir_id' => ['required', 'integer', 'exists:users,id'],
        ], [
            'kasir_id.required' => 'Pilih satu karyawan sebagai Kasir.',
        ]);

        $outlet = $this->currentOutlet();
        $kasir = $this->findActiveOutletStaff((int) $data['kasir_id'], $outlet);

        if (! $kasir) {
            abort(403);
        }

        $checkedInMap = $session->get('pos_login.checked_in_staff', []);

        if (! isset($checkedInMap[$kasir->id])) {
            return back()->withErrors(['kasir_id' => 'Karyawan yang dipilih sebagai Kasir harus sudah melakukan absensi wajah.']);
        }

        $session->put('pos_outlet_id', $outlet->id);
        $session->put('pos_login.kasir_id', $kasir->id);
        $session->put('pos_login.face_verified_at', $session->get('pos_login.face_verified_at', now()->toIso8601String()));
        $session->put('pos_login.pending_checklist', true);

        Auth::login($kasir);
        $session->regenerate();

        ActivityLogger::log(
            'pos.login',
            "Login POS berhasil: {$kasir->name} sebagai Kasir di {$outlet->name}",
            $kasir,
            ['outlet_id' => $outlet->id, 'crew_count' => count($checkedInMap)],
        );

        return redirect()->route('pos.login')->with('success', "Login berhasil sebagai Kasir ({$kasir->name}).");
    }

    /**
     * Kembali dari step penentuan kasir ke step absensi wajah untuk menambah/cek karyawan.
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
     * Reset total ke step "credential" paling awal.
     */
    public function restart(Request $request)
    {
        if (Auth::check()) {
            Auth::logout();
        }

        $request->session()->forget('pos_outlet_id');
        $request->session()->forget('pos_resume_shift_id');
        $this->resetLoginProgress($request->session());

        return redirect()->route('pos.login');
    }

    /**
     * Presensi tambahan saat shift sudah berjalan (otomatis masuk sebagai Barista).
     */
    public function checkInOtherKasir(
        Request $request,
        DocumentService $documents,
        AttendanceService $attendance,
        ShiftService $shiftService,
    ): RedirectResponse {
        if (! $request->user()) {
            abort(403);
        }

        $data = $request->validate([
            'kasir_id' => ['required', 'integer', 'exists:users,id'],
            'photo' => ['nullable', 'image', 'max:5120'],
        ], [
            'kasir_id.required' => 'Pilih karyawan yang akan dicatat presensinya.',
            'photo.image' => 'Foto absensi harus berupa gambar.',
        ]);

        $outlet = $this->currentOutlet();
        $staff = $this->findActiveOutletStaff((int) $data['kasir_id'], $outlet);

        if (! $staff) {
            return back()->withErrors(['kasir_id' => 'Karyawan tidak aktif atau bukan staf di outlet ini.']);
        }

        $shift = Shift::where('outlet_id', $outlet->id)
            ->where('kasir_id', $request->user()->id)
            ->where('status', 'berjalan')
            ->first();

        $log = $attendance->openLog($staff, $outlet, $shift);

        if (! $log) {
            if (! $request->hasFile('photo')) {
                return back()->withErrors(['photo' => 'Foto absensi wajib diambil untuk karyawan yang belum presensi.']);
            }

            $log = $attendance->recordPhotoCheckIn($staff, $outlet, $request->file('photo'), $documents, $shift);
        }

        if (! $log) {
            $log = $attendance->openLog($staff, $outlet, $shift);

            if (! $log) {
                return back()->withErrors(['kasir_id' => 'Karyawan ini sedang bertugas dan belum check-out.']);
            }
        }

        if ($shift) {
            $shiftService->attachStaffToShift($shift, $staff, $log, 'barista');
        } else {
            $pendingCrew = $request->session()->get('pos_pending_shift_crew', []);
            $pendingCrew[] = [
                'user_id' => $staff->id,
                'role' => 'barista',
                'attendance_log_id' => $log->id,
            ];
            $request->session()->put('pos_pending_shift_crew', $pendingCrew);
        }

        ActivityLogger::log(
            'attendance.checkin',
            "Menambahkan {$staff->name} sebagai Barista di {$outlet->name}",
            $log,
            ['outlet_id' => $outlet->id, 'shift_id' => $shift?->id],
        );

        return back()->with('success', "{$staff->name} berhasil ditambahkan sebagai Barista.");
    }

    /**
     * Catat absen pulang (check-out) karyawan bertugas dari POS hanya dengan foto kamera.
     */
    public function checkOutKasir(
        Request $request,
        DocumentService $documents,
        AttendanceService $attendance,
    ): RedirectResponse {
        if (! $request->user()) {
            abort(403);
        }

        $data = $request->validate([
            'kasir_id' => ['required', 'integer', 'exists:users,id'],
            'shift_id' => ['nullable', 'integer', 'exists:shifts,id'],
            'photo' => ['required', 'image', 'max:5120'],
        ], [
            'kasir_id.required' => 'Pilih karyawan yang akan check-out.',
            'photo.required' => 'Foto check-out wajib diambil terlebih dahulu.',
            'photo.image' => 'Foto check-out harus berupa gambar.',
        ]);

        $outlet = $this->currentOutlet();
        $staff = $this->findActiveOutletStaff((int) $data['kasir_id'], $outlet);

        if (! $staff) {
            return back()->withErrors(['kasir_id' => 'Karyawan tidak aktif atau bukan staf di outlet ini.']);
        }

        $shift = ! empty($data['shift_id'])
            ? Shift::where('outlet_id', $outlet->id)->whereKey((int) $data['shift_id'])->first()
            : Shift::where('outlet_id', $outlet->id)->latest('id')->first();

        if (! $shift) {
            return back()->withErrors(['kasir_id' => 'Shift tidak ditemukan untuk absen pulang.']);
        }

        if ($shift->status !== 'ditutup') {
            return back()->withErrors(['kasir_id' => 'Tutup shift terlebih dahulu sebelum melakukan absen pulang.']);
        }

        try {
            $log = $attendance->recordPhotoCheckOut($staff, $outlet, $request->file('photo'), $documents, $shift);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['kasir_id' => $exception->getMessage()]);
        }

        ActivityLogger::log(
            'attendance.checkout',
            "Mencatat check-out {$staff->name} di {$outlet->name}",
            $log,
            ['outlet_id' => $outlet->id, 'shift_id' => $shift?->id],
        );

        return back()->with('success', "Check-out {$staff->name} berhasil dicatat.");
    }

    /**
     * Ganti kasir aktif dalam shift berjalan dari menu Presensi POS (yang lain tetap Barista).
     */
    public function switchActiveKasir(Request $request, ShiftService $shiftService): RedirectResponse
    {
        $data = $request->validate([
            'kasir_id' => ['required', 'integer', 'exists:users,id'],
        ], [
            'kasir_id.required' => 'Pilih karyawan yang akan menjadi Kasir.',
        ]);

        $outlet = $this->currentOutlet();
        $newKasir = $this->findActiveOutletStaff((int) $data['kasir_id'], $outlet);

        if (! $newKasir) {
            return back()->withErrors(['kasir_id' => 'Karyawan tidak aktif atau bukan staf di outlet ini.']);
        }

        if ($newKasir->id === $request->user()->id) {
            return back()->withErrors(['kasir_id' => 'Karyawan ini sudah bertugas sebagai Kasir aktif.']);
        }

        $shift = Shift::where('outlet_id', $outlet->id)
            ->where('kasir_id', $request->user()->id)
            ->where('status', 'berjalan')
            ->first();

        if (! $shift) {
            return back()->withErrors(['kasir_id' => 'Belum ada shift aktif untuk mengganti kasir.']);
        }

        try {
            $shiftService->switchKasir($shift, $newKasir, $request->user());
        } catch (RuntimeException $exception) {
            return back()->withErrors(['kasir_id' => $exception->getMessage()]);
        }

        Auth::login($newKasir);
        $request->session()->regenerate();
        $request->session()->put('pos_outlet_id', $outlet->id);

        return back()->with('success', "Kasir aktif diganti ke {$newKasir->name}.");
    }

    /**
     * Step 6 & 7: Selesaikan checklist setelah login berhasil, lalu buka shift / masuk ke Transaksi.
     */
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

        $session = $request->session();

        if (Auth::check() && $session->get('pos_login.pending_checklist')) {
            $kasirId = (int) Auth::id();
        } elseif (
            ! Auth::check()
            && $session->get('pos_login.role') === 'kasir'
            && $session->get('pos_login.kasir_id')
            && $session->has('pos_login.pin_verified_at')
            && $session->has('pos_login.face_verified_at')
        ) {
            $kasirId = (int) $session->get('pos_login.kasir_id');
            Auth::login(User::findOrFail($kasirId));
            $session->regenerate();
        } else {
            abort(403);
        }

        $resumeShiftId = $session->get('pos_resume_shift_id');
        if ($resumeShiftId) {
            $outlet = $this->currentOutlet();
            $shift = Shift::query()
                ->whereKey($resumeShiftId)
                ->where('outlet_id', $outlet->id)
                ->where('status', 'berjalan')
                ->first();

            if (! $shift) {
                $session->forget('pos_resume_shift_id');

                return back()->withErrors(['items' => 'Shift sebelumnya sudah tidak berjalan. Silakan mulai login baru.']);
            }

            if ($shift->kasir_id !== $kasirId) {
                try {
                    $shiftService->switchKasir(
                        $shift,
                        User::findOrFail($kasirId),
                        User::findOrFail($shift->kasir_id),
                    );
                } catch (RuntimeException $exception) {
                    return back()->withErrors(['items' => $exception->getMessage()]);
                }
            }

            $this->resetLoginProgress($session);
            $session->forget('pos_resume_shift_id');

            return redirect()->route('pos.home')->with(
                'success',
                "Login kembali berhasil sebagai Kasir ({$request->user()->name}). Shift tetap berjalan."
            );
        }

        $checkedInMap = $session->get('pos_login.checked_in_staff', []);
        $crew = [];

        foreach ($checkedInMap as $uid => $info) {
            $uid = (int) $uid;
            $crew[] = [
                'user_id' => $uid,
                'role' => $uid === $kasirId ? 'kasir' : 'barista',
                'attendance_log_id' => $info['attendance_log_id'] ?? null,
            ];
        }

        if ($crew === []) {
            $crew[] = [
                'user_id' => $kasirId,
                'role' => 'kasir',
                'attendance_log_id' => null,
            ];
        }

        $this->resetLoginProgress($session);

        $outlet = $this->currentOutlet();

        if ($outlet->modal_awal !== null) {
            $shift = $shiftService->open($outlet, $kasirId, null, $crew);

            return redirect()->route('pos.home')->with(
                'success',
                'Shift dibuka, modal awal Rp'.number_format($shift->modal_awal, 0, ',', '.').' otomatis digunakan.'
            );
        }

        $session->put('pos_pending_shift_crew', $crew);

        return redirect()->route('pos.home');
    }

    public function logout(Request $request)
    {
        $runningShift = Shift::query()
            ->where('outlet_id', $request->session()->get('pos_outlet_id'))
            ->where('kasir_id', Auth::id())
            ->where('status', 'berjalan')
            ->first();

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($runningShift) {
            $request->session()->put('pos_outlet_id', $runningShift->outlet_id);
            $request->session()->put('pos_resume_shift_id', $runningShift->id);
        }

        return redirect()->route('pos.login');
    }

    /**
     * Mulai Shift Baru setelah tutup shift: keluarkan kasir aktif namun pertahankan
     * verifikasi kredensial outlet sehingga shift baru langsung diminta PIN Outlet + presensi.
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

    private function findActiveOutletStaff(int $userId, Outlet $outlet): ?User
    {
        return UserOutletRole::query()
            ->with('user')
            ->where('user_id', $userId)
            ->where('outlet_id', $outlet->id)
            ->whereIn('role', ['kasir', 'barista'])
            ->where('is_active', true)
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->first()
            ?->user;
    }

    private function resetLoginProgress($session): void
    {
        $session->forget([
            'pos_login.role',
            'pos_login.kasir_id',
            'pos_login.spv_user_id',
            'pos_login.credential_verified_at',
            'pos_login.pin_verified_at',
            'pos_login.face_verified_at',
            'pos_login.checked_in_staff',
            'pos_login.pending_checklist',
            'pos_pending_shift_crew',
        ]);
    }
}
