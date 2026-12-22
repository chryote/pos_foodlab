<?php

namespace App\Services\Pos;

use App\Models\AttendanceLog;
use App\Models\Outlet;
use App\Models\User;
use App\Services\DocumentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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

    public function hasCheckedInToday(User $user, Outlet $outlet): bool
    {
        return AttendanceLog::query()
            ->where('user_id', $user->id)
            ->where('outlet_id', $outlet->id)
            ->whereBetween('verified_at', [now()->startOfDay(), now()->endOfDay()])
            ->exists();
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
}
