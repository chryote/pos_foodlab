<?php

namespace App\Services\Pos;

use App\Models\AttendanceLog;
use App\Models\Outlet;
use App\Models\User;
use App\Services\DocumentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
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
            ->pluck('user_id')
            ->all();
    }

    /**
     * Catatan absensi hari ini per pegawai di outlet (diindeks berdasarkan user_id).
     *
     * @return Collection<int, AttendanceLog>
     */
    public function todayLogsByUser(Outlet $outlet): Collection
    {
        return AttendanceLog::query()
            ->where('outlet_id', $outlet->id)
            ->whereBetween('verified_at', [now()->startOfDay(), now()->endOfDay()])
            ->orderByDesc('id')
            ->get()
            ->unique('user_id')
            ->keyBy('user_id');
    }

    public function todayLog(User $user, Outlet $outlet): ?AttendanceLog
    {
        return AttendanceLog::query()
            ->where('user_id', $user->id)
            ->where('outlet_id', $outlet->id)
            ->whereBetween('verified_at', [now()->startOfDay(), now()->endOfDay()])
            ->latest('id')
            ->first();
    }

    public function hasCheckedInToday(User $user, Outlet $outlet): bool
    {
        return $this->todayLog($user, $outlet) !== null;
    }

    /**
     * @return array{id:int,name:string,checkedIn:bool,checkedOut:bool,checkedInAt:?string,checkedOutAt:?string}
     */
    public function formatAttendanceStatus(User $user, ?AttendanceLog $log): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'checkedIn' => $log !== null,
            'checkedOut' => $log?->checked_out_at !== null,
            'checkedInAt' => $log?->verified_at?->toIso8601String(),
            'checkedOutAt' => $log?->checked_out_at?->toIso8601String(),
        ];
    }

    public function recordPhotoCheckIn(
        User $user,
        Outlet $outlet,
        UploadedFile $photo,
        DocumentService $documents,
    ): bool {
        if ($this->hasCheckedInToday($user, $outlet)) {
            return false;
        }

        $document = $documents->upload(
            file: $photo,
            directory: 'attendance',
            uploadedBy: $user,
            collection: 'attendance',
            compressImage: true,
        );

        try {
            $recorded = DB::transaction(function () use ($user, $outlet, $document, $documents): bool {
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                if ($this->hasCheckedInToday($user, $outlet)) {
                    return false;
                }

                $log = AttendanceLog::create([
                    'user_id' => $user->id,
                    'outlet_id' => $outlet->id,
                    'verified_at' => now(),
                    'method' => 'photo',
                    'photo_path' => $document->path,
                    'verification_status' => 'menunggu',
                ]);
                $documents->attachTo([$document], $log);

                return true;
            });
        } catch (Throwable $exception) {
            $documents->delete($document);

            throw $exception;
        }

        if (! $recorded) {
            $documents->delete($document);
        }

        return $recorded;
    }

    /**
     * Catat waktu dan foto check-out (pulang) untuk pegawai outlet pada hari ini.
     */
    public function recordPhotoCheckOut(
        User $user,
        Outlet $outlet,
        UploadedFile $photo,
        DocumentService $documents,
    ): AttendanceLog {
        $existing = $this->todayLog($user, $outlet);

        if (! $existing) {
            throw new RuntimeException('Kasir belum melakukan check-in hari ini.');
        }

        if ($existing->checked_out_at !== null) {
            throw new RuntimeException('Kasir sudah melakukan check-out hari ini.');
        }

        $document = $documents->upload(
            file: $photo,
            directory: 'attendance',
            uploadedBy: $user,
            collection: 'attendance',
            compressImage: true,
        );

        try {
            return DB::transaction(function () use ($user, $outlet, $document, $documents): AttendanceLog {
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                $log = AttendanceLog::query()
                    ->where('user_id', $user->id)
                    ->where('outlet_id', $outlet->id)
                    ->whereBetween('verified_at', [now()->startOfDay(), now()->endOfDay()])
                    ->lockForUpdate()
                    ->latest('id')
                    ->first();

                if (! $log) {
                    throw new RuntimeException('Kasir belum melakukan check-in hari ini.');
                }

                if ($log->checked_out_at !== null) {
                    throw new RuntimeException('Kasir sudah melakukan check-out hari ini.');
                }

                $log->update([
                    'checked_out_at' => now(),
                    'checkout_photo_path' => $document->path,
                ]);
                $documents->attachTo([$document], $log);

                return $log->fresh();
            });
        } catch (Throwable $exception) {
            $documents->delete($document);

            throw $exception;
        }
    }
}
