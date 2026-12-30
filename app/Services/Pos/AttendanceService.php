<?php

namespace App\Services\Pos;

use App\Models\AttendanceLog;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\ShiftStaff;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\DocumentService;
use App\Services\Erp\ErpAttendanceSyncService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class AttendanceService
{
    /**
     * @return list<int>
     */
    public function checkedInUserIds(Outlet $outlet): array
    {
        return AttendanceLog::query()
            ->where('outlet_id', $outlet->id)
            ->whereBetween('verified_at', [now()->startOfDay(), now()->endOfDay()])
            ->whereNull('checked_out_at')
            ->pluck('user_id')
            ->all();
    }

    /**
     * Catatan absensi terbaru hari ini per pegawai di outlet (diindeks berdasarkan user_id).
     *
     * @return Collection<int, AttendanceLog>
     */
    public function todayLogsByUser(Outlet $outlet, ?Shift $shift = null): Collection
    {
        $hasShiftCrew = $shift?->staff()->exists() ?? false;

        return AttendanceLog::query()
            ->where('outlet_id', $outlet->id)
            ->whereBetween('verified_at', [now()->startOfDay(), now()->endOfDay()])
            ->when($shift, function ($q) use ($shift, $hasShiftCrew) {
                $q->where(function ($sub) use ($shift, $hasShiftCrew) {
                    $sub->where('shift_id', $shift->id);
                    if (! $hasShiftCrew) {
                        $sub->orWhereNull('shift_id');
                    }
                });
            })
            ->orderByDesc('id')
            ->get()
            ->unique('user_id')
            ->keyBy('user_id');
    }

    public function todayLog(User $user, Outlet $outlet, ?Shift $shift = null): ?AttendanceLog
    {
        if ($shift) {
            $crewRow = ShiftStaff::where('shift_id', $shift->id)
                ->where('user_id', $user->id)
                ->with('attendanceLog')
                ->first();

            if ($crewRow) {
                if ($crewRow->attendanceLog) {
                    return $crewRow->attendanceLog;
                }

                return AttendanceLog::query()
                    ->where('user_id', $user->id)
                    ->where('outlet_id', $outlet->id)
                    ->where('shift_id', $shift->id)
                    ->latest('id')
                    ->first();
            }

            if ($shift->staff()->exists()) {
                return AttendanceLog::query()
                    ->where('user_id', $user->id)
                    ->where('outlet_id', $outlet->id)
                    ->where('shift_id', $shift->id)
                    ->latest('id')
                    ->first();
            }
        }

        return AttendanceLog::query()
            ->where('user_id', $user->id)
            ->where('outlet_id', $outlet->id)
            ->whereBetween('verified_at', [now()->startOfDay(), now()->endOfDay()])
            ->when($shift, fn ($q) => $q->where(fn ($sub) => $sub->where('shift_id', $shift->id)->orWhereNull('shift_id')))
            ->latest('id')
            ->first();
    }

    public function openLog(User $user, Outlet $outlet, ?Shift $shift = null): ?AttendanceLog
    {
        return AttendanceLog::query()
            ->where('user_id', $user->id)
            ->where('outlet_id', $outlet->id)
            ->whereBetween('verified_at', [now()->startOfDay(), now()->endOfDay()])
            ->whereNull('checked_out_at')
            ->when(
                $shift,
                fn ($q) => $q->where(fn ($sub) => $sub->where('shift_id', $shift->id)->orWhereNull('shift_id')),
                fn ($q) => $q->where(fn ($sub) => $sub
                    ->whereNull('shift_id')
                    ->orWhereHas('shift', fn ($sq) => $sq->where('status', 'berjalan')))
            )
            ->latest('id')
            ->first();
    }

    public function hasOpenCheckIn(User $user, Outlet $outlet, ?Shift $shift = null): bool
    {
        return $this->openLog($user, $outlet, $shift) !== null;
    }

    public function hasCheckedInToday(User $user, Outlet $outlet): bool
    {
        return $this->hasOpenCheckIn($user, $outlet);
    }

    /**
     * @return array{id:int,name:string,shiftRole?:string,shift?:?int,shiftLabel?:?string,checkedIn:bool,checkedOut:bool,hasCheckoutPhoto?:bool,checkedInAt:?string,checkedOutAt:?string,isSelf?:bool}
     */
    public function formatAttendanceStatus(User $user, ?AttendanceLog $log, ?string $shiftRole = null, ?int $shiftNumber = null): array
    {
        $payload = [
            'id' => $user->id,
            'name' => $user->name,
            'shift' => $shiftNumber,
            'shiftLabel' => $shiftNumber ? "Shift {$shiftNumber}" : null,
            'checkedIn' => $log !== null,
            'checkedOut' => $log?->checked_out_at !== null,
            'hasCheckoutPhoto' => filled($log?->checkout_photo_path),
            'checkedInAt' => $log?->verified_at?->toIso8601String(),
            'checkedOutAt' => $log?->checked_out_at?->toIso8601String(),
        ];

        if ($shiftRole !== null) {
            $payload['shiftRole'] = $shiftRole;
            $payload['isSelf'] = $user->id === Auth::id();
        }

        return $payload;
    }

    /**
     * Daftar karyawan yang sedang bertugas pada shift (Kasir & Barista) beserta status presensinya.
     *
     * @param  list<array{user_id:int,role:string,attendance_log_id:?int}>  $pendingCrew
     * @return list<array<string, mixed>>
     */
    public function formatShiftCrew(Outlet $outlet, ?Shift $shift, array $pendingCrew = []): array
    {
        if ($shift) {
            $staffRows = $shift->staff()
                ->with(['user', 'attendanceLog'])
                ->orderByRaw("case when role = 'kasir' then 0 else 1 end")
                ->orderBy('assigned_at')
                ->orderBy('id')
                ->get();

            if ($staffRows->isNotEmpty()) {
                $shiftMap = UserOutletRole::shiftMapForOutlet(
                    $outlet->id,
                    $staffRows->pluck('user_id')->map(fn ($id): int => (int) $id)->all(),
                );

                return $staffRows
                    ->filter(fn (ShiftStaff $row) => $row->user !== null)
                    ->map(function (ShiftStaff $row) use ($outlet, $shift, $shiftMap) {
                        $log = $row->attendanceLog ?? AttendanceLog::query()
                            ->where('user_id', $row->user_id)
                            ->where('outlet_id', $outlet->id)
                            ->where('shift_id', $shift->id)
                            ->latest('id')
                            ->first();

                        return $this->formatAttendanceStatus($row->user, $log, $row->role, $shiftMap[(int) $row->user_id] ?? null);
                    })
                    ->values()
                    ->all();
            }

            $kasir = $shift->kasir ?? Auth::user();

            return $kasir
                ? [$this->formatAttendanceStatus($kasir, $this->todayLog($kasir, $outlet, $shift), 'kasir', UserOutletRole::shiftForOutletUser($kasir->id, $outlet->id))]
                : [];
        }

        if ($pendingCrew !== []) {
            $userIds = collect($pendingCrew)->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
            $users = User::whereIn('id', $userIds)->get()->keyBy('id');
            $logs = AttendanceLog::whereIn('id', collect($pendingCrew)->pluck('attendance_log_id')->filter()->all())->get()->keyBy('id');
            $shiftMap = UserOutletRole::shiftMapForOutlet($outlet->id, $userIds);

            return collect($pendingCrew)
                ->sortBy(fn (array $item) => $item['role'] === 'kasir' ? 0 : 1)
                ->map(function (array $item) use ($users, $logs, $outlet, $shiftMap) {
                    $user = $users->get($item['user_id']);
                    if (! $user) {
                        return null;
                    }
                    $log = $item['attendance_log_id'] ? $logs->get($item['attendance_log_id']) : $this->openLog($user, $outlet);

                    return $this->formatAttendanceStatus($user, $log, $item['role'], $shiftMap[$user->id] ?? null);
                })
                ->filter()
                ->values()
                ->all();
        }

        $self = Auth::user();

        return $self
            ? [$this->formatAttendanceStatus($self, $this->todayLog($self, $outlet), 'kasir', UserOutletRole::shiftForOutletUser($self->id, $outlet->id))]
            : [];
    }

    /**
     * Tutup otomatis absensi yang masih terbuka pada shift yang baru ditutup
     * agar tidak tertinggal "Belum check-out" di dasbor Admin.
     */
    public function closeOpenLogsForShift(Shift $shift): int
    {
        $logIds = $shift->staff()
            ->whereNotNull('attendance_log_id')
            ->pluck('attendance_log_id');

        $closedAt = $shift->closed_at ?? now();

        $updatedCount = AttendanceLog::query()
            ->whereNull('checked_out_at')
            ->where(function ($q) use ($shift, $logIds) {
                $q->where('shift_id', $shift->id);
                if ($logIds->isNotEmpty()) {
                    $q->orWhereIn('id', $logIds);
                }
            })
            ->update(['checked_out_at' => $closedAt]);

        if ($updatedCount > 0) {
            app(ErpAttendanceSyncService::class)->queueShift($shift);
        }

        return $updatedCount;
    }

    public function recordPhotoCheckIn(
        User $user,
        Outlet $outlet,
        UploadedFile $photo,
        DocumentService $documents,
        ?Shift $shift = null,
    ): ?AttendanceLog {
        if ($this->openLog($user, $outlet, $shift) !== null) {
            return null;
        }

        $document = $documents->upload(
            file: $photo,
            directory: 'attendance',
            uploadedBy: $user,
            collection: 'attendance',
            compressImage: true,
        );

        try {
            $log = DB::transaction(function () use ($user, $outlet, $shift, $document, $documents): ?AttendanceLog {
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                if ($this->openLog($user, $outlet, $shift) !== null) {
                    return null;
                }

                $created = AttendanceLog::create([
                    'user_id' => $user->id,
                    'outlet_id' => $outlet->id,
                    'shift_id' => $shift?->id,
                    'verified_at' => now(),
                    'method' => 'photo',
                    'photo_path' => $document->path,
                    'verification_status' => 'menunggu',
                ]);
                $documents->attachTo([$document], $created);

                return $created;
            });
        } catch (Throwable $exception) {
            $documents->delete($document);

            throw $exception;
        }

        if (! $log) {
            $documents->delete($document);
        } else {
            app(ErpAttendanceSyncService::class)->queueLog($log);
        }

        return $log;
    }

    /**
     * Catat waktu dan foto check-out (pulang) untuk pegawai outlet pada shift/hari ini.
     */
    public function recordPhotoCheckOut(
        User $user,
        Outlet $outlet,
        UploadedFile $photo,
        DocumentService $documents,
        ?Shift $shift = null,
    ): AttendanceLog {
        $existing = $this->findLatestCheckOutCandidate($user, $outlet, $shift);

        if (! $existing) {
            throw new RuntimeException('Karyawan belum melakukan check-in hari ini.');
        }

        $canAttachClosedShiftPhoto = $shift
            && $shift->status === 'ditutup'
            && $existing->shift_id === $shift->id
            && blank($existing->checkout_photo_path);

        if ($existing->checked_out_at !== null && ! $canAttachClosedShiftPhoto) {
            throw new RuntimeException('Karyawan sudah melakukan check-out hari ini.');
        }

        $document = $documents->upload(
            file: $photo,
            directory: 'attendance',
            uploadedBy: $user,
            collection: 'attendance',
            compressImage: true,
        );

        try {
            $updatedLog = DB::transaction(function () use ($user, $outlet, $shift, $document, $documents): AttendanceLog {
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                $log = $this->findLatestCheckOutCandidate($user, $outlet, $shift, lock: true);

                if (! $log) {
                    throw new RuntimeException('Karyawan belum melakukan check-in hari ini.');
                }

                $canAttachClosedShiftPhoto = $shift
                    && $shift->status === 'ditutup'
                    && $log->shift_id === $shift->id
                    && blank($log->checkout_photo_path);

                if ($log->checked_out_at !== null && ! $canAttachClosedShiftPhoto) {
                    throw new RuntimeException('Karyawan sudah melakukan check-out hari ini.');
                }

                $log->update([
                    'checked_out_at' => $log->checked_out_at ?? now(),
                    'checkout_photo_path' => $document->path,
                ]);
                $documents->attachTo([$document], $log);

                return $log->fresh();
            });

            app(ErpAttendanceSyncService::class)->queueLog($updatedLog);

            return $updatedLog;
        } catch (Throwable $exception) {
            $documents->delete($document);

            throw $exception;
        }
    }

    private function findLatestCheckOutCandidate(User $user, Outlet $outlet, ?Shift $shift = null, bool $lock = false): ?AttendanceLog
    {
        $userInShiftCrew = $shift
            ? ShiftStaff::where('shift_id', $shift->id)->where('user_id', $user->id)->exists()
            : false;

        $query = AttendanceLog::query()
            ->where('user_id', $user->id)
            ->where('outlet_id', $outlet->id)
            ->when($shift, function ($q) use ($shift, $userInShiftCrew) {
                $q->where(function ($sub) use ($shift, $userInShiftCrew) {
                    $sub->where('shift_id', $shift->id);
                    if (! $userInShiftCrew) {
                        $sub->orWhereNull('shift_id');
                    }
                });
            }, fn ($q) => $q->whereBetween('verified_at', [now()->startOfDay(), now()->endOfDay()]))
            ->orderByRaw('case when checked_out_at is null then 0 else 1 end')
            ->latest('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }
}
