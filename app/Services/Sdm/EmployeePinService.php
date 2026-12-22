<?php

namespace App\Services\Sdm;

use App\Models\Employee;
use App\Models\EmployeeDailyPin;
use App\Models\Outlet;
use App\Models\User;
use App\Services\ActivityLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Pengelola PIN harian pegawai/akun untuk check-in absensi outlet (/pos/login).
 * PIN digenerate otomatis tiap hari oleh scheduler maupun on-demand oleh Admin Pusat
 * di menu Pegawai atau Akun Pengguna, dan seluruh pembuatan serta penginputan PIN
 * dicatat ke ActivityLogger.
 */
class EmployeePinService
{
    /**
     * @return array{record: EmployeeDailyPin, pin: string}
     */
    public function generateFor(Employee $employee, ?User $actor = null, string $source = 'manual', ?CarbonInterface $date = null): array
    {
        $employee->loadMissing('user');

        if ($employee->status !== 'aktif' || ! $employee->user || ! $employee->user->is_active) {
            throw new RuntimeException('Hanya pegawai aktif dengan akun aktif yang dapat dibuatkan PIN.');
        }

        return $this->generateForUser($employee->user, $actor, $source, $date);
    }

    /**
     * @return array{record: EmployeeDailyPin, pin: string}
     */
    public function generateForUser(User $user, ?User $actor = null, string $source = 'manual', ?CarbonInterface $date = null): array
    {
        $user->loadMissing('employee');

        if (! $user->is_active || ($user->employee && $user->employee->status !== 'aktif')) {
            throw new RuntimeException('Hanya akun/pegawai aktif yang dapat dibuatkan PIN.');
        }

        $date ??= now();
        $validDate = $date->toDateString();
        $pin = (string) random_int(100000, 999999);

        $existing = EmployeeDailyPin::where('user_id', $user->id)
            ->where('valid_date', $validDate)
            ->exists();

        $record = EmployeeDailyPin::updateOrCreate(
            ['user_id' => $user->id, 'valid_date' => $validDate],
            [
                'employee_id' => $user->employee?->id,
                'pin_hash' => Hash::make($pin),
                'pin_encrypted' => $pin,
                'generated_by' => $actor?->getKey(),
                'generated_at' => now(),
                'last_used_at' => null,
            ]
        );

        $verb = match (true) {
            $source === 'scheduler' => $existing ? 'Memutar PIN absensi harian otomatis' : 'Membuat PIN absensi harian otomatis',
            $existing => 'Memutar PIN absensi harian',
            default => 'Membuat PIN absensi harian',
        };

        ActivityLogger::log(
            'attendance.pin_generated',
            "{$verb} untuk {$user->name} ({$validDate})",
            $record,
            [
                'employee_id' => $user->employee?->id,
                'target_user_id' => $user->id,
                'target_name' => $user->name,
                'valid_date' => $validDate,
                'source' => $source,
                'rotated' => $existing,
            ],
            $actor
        );

        return ['record' => $record, 'pin' => $pin];
    }

    /**
     * @return array{generated: int, skipped: int}
     */
    public function generateDailyForAllActive(?User $actor = null, bool $overwriteExisting = false, string $source = 'scheduler', ?CarbonInterface $date = null): array
    {
        $date ??= now();
        $validDate = $date->toDateString();

        $users = User::query()
            ->with('employee')
            ->where('is_active', true)
            ->whereDoesntHave('employee', fn ($q) => $q->where('status', '!=', 'aktif'))
            ->where(function ($q): void {
                $q->whereHas('employee', fn ($eq) => $eq->where('status', 'aktif'))
                    ->orWhereHas('outletRoles', fn ($oq) => $oq->where('is_active', true));
            })
            ->orderBy('id')
            ->get();

        $existingUserIds = $overwriteExisting
            ? collect()
            : EmployeeDailyPin::where('valid_date', $validDate)->pluck('user_id')->flip();

        $generated = 0;
        $skipped = 0;

        foreach ($users as $user) {
            if (! $overwriteExisting && $existingUserIds->has($user->id)) {
                $skipped++;

                continue;
            }

            $this->generateForUser($user, $actor, $source, $date);
            $generated++;
        }

        return ['generated' => $generated, 'skipped' => $skipped];
    }

    public function verifyForUser(User $user, string $pin, ?Outlet $outlet = null, ?string $role = null, ?CarbonInterface $date = null): EmployeeDailyPin
    {
        $date ??= now();
        $validDate = $date->toDateString();
        $normalizedPin = trim($pin);
        $outletSuffix = $outlet ? " di outlet {$outlet->name}" : '';

        $user->loadMissing('employee');

        if (! $user->is_active || ($user->employee && $user->employee->status !== 'aktif')) {
            ActivityLogger::log(
                'attendance.pin_failed',
                "Percobaan input PIN absensi ditolak: status pegawai {$user->name} tidak aktif{$outletSuffix}",
                $user,
                [
                    'outlet_id' => $outlet?->id,
                    'valid_date' => $validDate,
                    'role' => $role,
                    'reason' => 'inactive_employee',
                ],
                $user
            );

            throw new RuntimeException('Akun atau status pegawai tidak aktif.');
        }

        $record = EmployeeDailyPin::where('user_id', $user->id)
            ->where('valid_date', $validDate)
            ->first();

        if (! $record) {
            ActivityLogger::log(
                'attendance.pin_failed',
                "Percobaan input PIN absensi gagal: PIN hari ini belum dibuat untuk {$user->name}{$outletSuffix}",
                $user,
                [
                    'outlet_id' => $outlet?->id,
                    'valid_date' => $validDate,
                    'role' => $role,
                    'reason' => 'pin_not_generated',
                ],
                $user
            );

            throw new RuntimeException('PIN absensi hari ini belum dibuat. Hubungi Admin Pusat untuk generate PIN di menu Pegawai atau Akun Pengguna.');
        }

        if (! Hash::check($normalizedPin, $record->pin_hash)) {
            ActivityLogger::log(
                'attendance.pin_failed',
                "Percobaan input PIN absensi salah oleh {$user->name}{$outletSuffix}",
                $record,
                [
                    'employee_id' => $record->employee_id,
                    'outlet_id' => $outlet?->id,
                    'valid_date' => $validDate,
                    'role' => $role,
                    'reason' => 'invalid_pin',
                ],
                $user
            );

            throw new RuntimeException('PIN absensi salah.');
        }

        $record->update(['last_used_at' => now()]);

        ActivityLogger::log(
            'attendance.pin_submitted',
            "Input PIN absensi berhasil oleh {$user->name}{$outletSuffix}",
            $record,
            [
                'employee_id' => $record->employee_id,
                'outlet_id' => $outlet?->id,
                'valid_date' => $validDate,
                'role' => $role,
            ],
            $user
        );

        return $record;
    }
}
