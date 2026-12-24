<?php

namespace App\Services\Pos;

use App\Models\AttendanceLog;
use App\Models\Outlet;
use App\Models\PosChecklistItem;
use App\Models\Shift;
use App\Models\ShiftChecklist;
use App\Models\ShiftStaff;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ShiftService
{
    /** @var list<string> */
    public const CHECKLIST_ITEMS = ['meja', 'tv', 'mesin', 'alat'];

    /**
     * Buka shift untuk kasir (dan kru barista bila ada) di outlet tertentu;
     * memakai modal outlet yang sudah tercatat, atau menyimpan modal awal pertama kali jika belum ada.
     *
     * @param  list<array{user_id:int,role?:string,attendance_log_id?:?int}>  $crew
     */
    public function open(Outlet $outlet, User|int $kasir, ?float $initialModal = null, array $crew = []): Shift
    {
        $kasirId = $kasir instanceof User ? $kasir->id : $kasir;

        return DB::transaction(function () use ($outlet, $kasirId, $initialModal, $crew): Shift {
            $lockedOutlet = Outlet::whereKey($outlet->id)->lockForUpdate()->firstOrFail();

            $existing = Shift::where('outlet_id', $lockedOutlet->id)
                ->where('kasir_id', $kasirId)
                ->where('status', 'berjalan')
                ->first();

            if ($existing) {
                $this->reconcileExistingCrew($existing, $kasirId, $crew);

                return $existing;
            }

            if ($lockedOutlet->modal_awal !== null) {
                $modalAwal = (float) $lockedOutlet->modal_awal;
            } else {
                if ($initialModal === null || $initialModal < 1) {
                    throw new RuntimeException('Modal awal outlet belum dicatat.');
                }

                $modalAwal = $initialModal;
                $lockedOutlet->update(['modal_awal' => $modalAwal]);
            }

            $shift = Shift::create([
                'outlet_id' => $lockedOutlet->id,
                'kasir_id' => $kasirId,
                'modal_awal' => $modalAwal,
                'opened_at' => now(),
                'status' => 'berjalan',
            ]);

            foreach (PosChecklistItem::activeKeys() as $item) {
                ShiftChecklist::create([
                    'shift_id' => $shift->id,
                    'item_key' => $item,
                    'checked_at' => $shift->opened_at,
                ]);
            }

            $normalizedCrew = collect($crew)
                ->filter(fn (array $row) => isset($row['user_id']))
                ->unique('user_id')
                ->values();

            if ($normalizedCrew->isEmpty() || ! $normalizedCrew->contains(fn (array $row) => (int) $row['user_id'] === $kasirId)) {
                $normalizedCrew->prepend([
                    'user_id' => $kasirId,
                    'role' => 'kasir',
                    'attendance_log_id' => null,
                ]);
            }

            foreach ($normalizedCrew as $member) {
                $memberId = (int) $member['user_id'];
                $role = $memberId === $kasirId ? 'kasir' : 'barista';
                $logId = $member['attendance_log_id'] ?? null;

                ShiftStaff::create([
                    'shift_id' => $shift->id,
                    'user_id' => $memberId,
                    'role' => $role,
                    'attendance_log_id' => $logId,
                    'assigned_at' => $shift->opened_at,
                ]);

                if ($logId) {
                    AttendanceLog::whereKey($logId)
                        ->whereNull('shift_id')
                        ->update(['shift_id' => $shift->id]);
                }
            }

            return $shift;
        });
    }

    /**
     * Add the submitted crew to a reused shift and keep its active cashier role in sync.
     *
     * @param  list<array{user_id:int,role?:string,attendance_log_id?:?int}>  $crew
     */
    private function reconcileExistingCrew(Shift $shift, int $kasirId, array $crew): void
    {
        $normalizedCrew = collect($crew)
            ->filter(fn (array $row) => isset($row['user_id']))
            ->unique('user_id')
            ->values();

        if ($normalizedCrew->isEmpty() || ! $normalizedCrew->contains(fn (array $row) => (int) $row['user_id'] === $kasirId)) {
            $normalizedCrew->prepend([
                'user_id' => $kasirId,
                'role' => 'kasir',
                'attendance_log_id' => null,
            ]);
        }

        foreach ($normalizedCrew as $member) {
            $userId = (int) $member['user_id'];
            $logId = $member['attendance_log_id'] ?? null;

            $this->attachStaffToShift(
                $shift,
                User::findOrFail($userId),
                $logId ? AttendanceLog::findOrFail($logId) : null,
                $userId === $kasirId ? 'kasir' : 'barista',
            );
        }

        ShiftStaff::where('shift_id', $shift->id)
            ->where('user_id', '!=', $kasirId)
            ->update(['role' => 'barista']);

        ShiftStaff::where('shift_id', $shift->id)
            ->where('user_id', $kasirId)
            ->update(['role' => 'kasir']);
    }

    public function attachStaffToShift(Shift $shift, User $user, ?AttendanceLog $log = null, string $role = 'barista'): ShiftStaff
    {
        return DB::transaction(function () use ($shift, $user, $log, $role): ShiftStaff {
            $existing = ShiftStaff::where('shift_id', $shift->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if ($log && ! $existing->attendance_log_id) {
                    $existing->update(['attendance_log_id' => $log->id]);
                }

                if ($log && $log->shift_id === null) {
                    $log->update(['shift_id' => $shift->id]);
                }

                return $existing;
            }

            $staff = ShiftStaff::create([
                'shift_id' => $shift->id,
                'user_id' => $user->id,
                'role' => $role,
                'attendance_log_id' => $log?->id,
                'assigned_at' => now(),
            ]);

            if ($log && $log->shift_id === null) {
                $log->update(['shift_id' => $shift->id]);
            }

            return $staff;
        });
    }

    public function switchKasir(Shift $shift, User $newKasir, User $actor): Shift
    {
        return DB::transaction(function () use ($shift, $newKasir, $actor): Shift {
            $lockedShift = Shift::whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if ($lockedShift->status !== 'berjalan') {
                throw new RuntimeException('Shift sudah ditutup.');
            }

            $targetStaff = ShiftStaff::where('shift_id', $lockedShift->id)
                ->where('user_id', $newKasir->id)
                ->with('attendanceLog')
                ->lockForUpdate()
                ->first();

            if (! $targetStaff) {
                throw new RuntimeException('Karyawan belum melakukan presensi pada shift ini.');
            }

            if ($targetStaff->attendanceLog?->checked_out_at !== null) {
                throw new RuntimeException('Karyawan ini sudah melakukan check-out.');
            }

            ShiftStaff::where('shift_id', $lockedShift->id)->update(['role' => 'barista']);

            $targetStaff->update([
                'role' => 'kasir',
                'assigned_at' => now(),
            ]);

            $previousKasirId = $lockedShift->kasir_id;
            $lockedShift->update(['kasir_id' => $newKasir->id]);

            ActivityLogger::log(
                'pos.kasir_switched',
                "Mengganti kasir aktif shift #{$lockedShift->id} dari {$actor->name} ke {$newKasir->name}",
                $lockedShift,
                [
                    'outlet_id' => $lockedShift->outlet_id,
                    'previous_kasir_id' => $previousKasirId,
                    'new_kasir_id' => $newKasir->id,
                ],
                $actor,
            );

            return $lockedShift->fresh();
        });
    }
}
