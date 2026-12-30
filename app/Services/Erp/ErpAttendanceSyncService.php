<?php

namespace App\Services\Erp;

use App\Jobs\PushAttendanceToErpJob;
use App\Models\AttendanceLog;
use App\Models\Shift;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Mengirim dan menyediakan data absensi check-in / check-out outlet POS ke erp_foodlab
 * untuk kalkulasi payroll pegawai harian outlet.
 */
class ErpAttendanceSyncService
{
    public function isEnabled(): bool
    {
        return (bool) config('erp_sync.enabled')
            && filled(config('erp_sync.url'))
            && filled(config('erp_sync.secret'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function exportRange(string $startDate, string $endDate): array
    {
        $tz = (string) config('app.timezone', 'Asia/Jakarta');
        $start = Carbon::parse($startDate, $tz)->startOfDay();
        $end = Carbon::parse($endDate, $tz)->endOfDay();

        return AttendanceLog::query()
            ->with(['user.employee', 'outlet'])
            ->whereBetween('verified_at', [$start, $end])
            ->orderBy('id')
            ->get()
            ->map(fn (AttendanceLog $log): ?array => $this->serializeLog($log))
            ->filter()
            ->values()
            ->all();
    }

    public function queueLog(AttendanceLog $log): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $log->loadMissing(['user.employee', 'outlet']);
        $serialized = $this->serializeLog($log);

        if ($serialized === null) {
            return;
        }

        DB::afterCommit(static function () use ($serialized): void {
            PushAttendanceToErpJob::dispatch([$serialized]);
        });
    }

    public function queueShift(Shift $shift): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $logIds = $shift->staff()
            ->whereNotNull('attendance_log_id')
            ->pluck('attendance_log_id');

        $logs = AttendanceLog::query()
            ->with(['user.employee', 'outlet'])
            ->where(function ($q) use ($shift, $logIds): void {
                $q->where('shift_id', $shift->id);
                if ($logIds->isNotEmpty()) {
                    $q->orWhereIn('id', $logIds);
                }
            })
            ->get();

        $serialized = $logs
            ->map(fn (AttendanceLog $log): ?array => $this->serializeLog($log))
            ->filter()
            ->values()
            ->all();

        if ($serialized === []) {
            return;
        }

        DB::afterCommit(static function () use ($serialized): void {
            PushAttendanceToErpJob::dispatch($serialized);
        });
    }

    public function pushRange(string $startDate, string $endDate): int
    {
        $records = $this->exportRange($startDate, $endDate);

        if ($records === [] || ! $this->isEnabled()) {
            return 0;
        }

        $this->pushBatch($records);

        return count($records);
    }

    /**
     * @param  list<array<string, mixed>>  $attendances
     */
    public function pushBatch(array $attendances): void
    {
        if ($attendances === [] || ! $this->isEnabled()) {
            return;
        }

        $url = rtrim((string) config('erp_sync.url'), '/').'/api/v1/pos-sync/attendance';
        $secret = (string) config('erp_sync.secret');
        $body = json_encode(['attendances' => $attendances], JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        $response = Http::timeout((int) config('erp_sync.timeout', 10))
            ->withOptions(['verify' => (bool) config('erp_sync.verify_ssl', true)])
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'X-Pos-Sync-Timestamp' => $timestamp,
                'X-Pos-Sync-Signature' => $signature,
            ])
            ->withBody($body, 'application/json')
            ->post($url);

        if (! $response->successful()) {
            throw new RuntimeException(
                sprintf('ERP attendance sync failed (%d): %s', $response->status(), $response->body())
            );
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function serializeLog(AttendanceLog $log): ?array
    {
        $employee = $log->user?->employee;
        if (! $employee || ! $employee->erp_id || ! $log->verified_at) {
            return null;
        }

        $tz = (string) config('app.timezone', 'Asia/Jakarta');

        return [
            'pos_attendance_log_id' => (int) $log->id,
            'employee_erp_id' => (int) $employee->erp_id,
            'outlet_erp_id' => $log->outlet?->erp_id ? (int) $log->outlet->erp_id : null,
            'attendance_date' => $log->verified_at->copy()->timezone($tz)->toDateString(),
            'checked_in_at' => $log->verified_at->toIso8601String(),
            'checked_out_at' => $log->checked_out_at?->toIso8601String(),
            'verification_status' => (string) ($log->verification_status ?? 'menunggu'),
        ];
    }
}
