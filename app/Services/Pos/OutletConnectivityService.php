<?php

namespace App\Services\Pos;

use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletOfflineIncident;
use App\Models\OutletPosStatus;
use App\Models\Shift;
use App\Models\User;
use App\Services\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Detektor konektivitas & sinkronisasi offline POS per outlet.
 * Menyediakan data terstruktur untuk widget dasbor /admin, endpoint JSON,
 * resource riwayat insiden, dan perintah CLI `pos:offline-status`.
 */
class OutletConnectivityService
{
    public function staleThresholdSeconds(): int
    {
        return max(15, (int) config('pos.offline_heartbeat_stale_seconds', 45));
    }

    /**
     * @param  array<string, mixed>|null  $clientInfo
     */
    public function recordHeartbeat(
        Outlet $outlet,
        ?User $kasir = null,
        ?int $pendingCount = null,
        ?string $ip = null,
        ?array $clientInfo = null,
    ): OutletPosStatus {
        $now = now();
        $status = OutletPosStatus::firstOrNew(['outlet_id' => $outlet->id]);

        $status->kasir_id = $kasir?->id ?? $status->kasir_id;
        $status->last_seen_at = $now;
        $status->last_online_at = $now;

        if ($pendingCount !== null) {
            $status->pending_offline_count = max(0, $pendingCount);
        }

        if ($ip !== null && $ip !== '') {
            $status->last_ip = mb_substr($ip, 0, 45);
        }

        if ($clientInfo !== null && $clientInfo !== []) {
            $status->client_info = $clientInfo;
        }

        $status->save();

        return $status;
    }

    /**
     * @param  array<string, mixed>|null  $clientInfo
     */
    public function recordBackOnline(
        Outlet $outlet,
        ?User $kasir = null,
        ?string $startedAtRaw = null,
        int $pendingCount = 0,
        ?array $clientInfo = null,
        ?string $ip = null,
    ): OutletOfflineIncident {
        $resolvedAt = now();
        $startedAt = $this->parseClientTimestamp($startedAtRaw) ?? $resolvedAt;
        $durationSeconds = max(0, (int) $startedAt->diffInSeconds($resolvedAt));

        $status = OutletPosStatus::firstOrNew(['outlet_id' => $outlet->id]);
        $status->kasir_id = $kasir?->id ?? $status->kasir_id;
        $status->last_seen_at = $resolvedAt;
        $status->last_online_at = $resolvedAt;
        $status->last_offline_started_at = $startedAt;
        $status->pending_offline_count = max(0, $pendingCount);
        if ($ip !== null && $ip !== '') {
            $status->last_ip = mb_substr($ip, 0, 45);
        }
        if ($clientInfo !== null && $clientInfo !== []) {
            $status->client_info = $clientInfo;
        }
        $status->save();

        $incident = OutletOfflineIncident::create([
            'outlet_id' => $outlet->id,
            'user_id' => $kasir?->id,
            'event_type' => 'back_online',
            'started_at' => $startedAt,
            'resolved_at' => $resolvedAt,
            'duration_seconds' => $durationSeconds,
            'offline_orders_count' => $pendingCount,
            'synced_orders_count' => 0,
            'failed_orders_count' => 0,
            'warnings_count' => 0,
            'client_info' => $clientInfo ?: null,
            'details' => [
                'ip' => $ip,
                'pending_at_reconnect' => $pendingCount,
            ],
            'created_at' => $resolvedAt,
        ]);

        ActivityLogger::log(
            'pos.outlet_back_online',
            "POS {$outlet->name} kembali online setelah offline {$this->formatDuration($durationSeconds)}",
            $incident,
            [
                'outlet_id' => $outlet->id,
                'duration_seconds' => $durationSeconds,
                'pending_count' => $pendingCount,
            ],
            $kasir,
        );

        return $incident;
    }

    /**
     * @param  list<array<string, mixed>>  $results
     * @param  array<string, mixed>|null  $clientInfo
     */
    public function recordSyncOutcome(
        Outlet $outlet,
        ?User $kasir,
        array $results,
        ?string $startedAtRaw = null,
        ?int $remainingPendingCount = null,
        ?array $clientInfo = null,
        ?string $ip = null,
    ): OutletOfflineIncident {
        $now = now();
        $syncedCount = 0;
        $duplicateCount = 0;
        $failedCount = 0;
        $warnings = [];
        $failedErrors = [];
        $invoiceNos = [];

        foreach ($results as $res) {
            $status = $res['status'] ?? 'failed';
            if ($status === 'synced') {
                $syncedCount++;
            } elseif ($status === 'duplicate') {
                $duplicateCount++;
            } else {
                $failedCount++;
                if (! empty($res['error'])) {
                    $failedErrors[] = [
                        'idempotency_key' => $res['idempotency_key'] ?? null,
                        'error' => $res['error'],
                    ];
                }
            }

            if (! empty($res['receipt']['invoiceNo'])) {
                $invoiceNos[] = $res['receipt']['invoiceNo'];
            }

            foreach ($res['warnings'] ?? [] as $warning) {
                if (is_string($warning) && $warning !== '') {
                    $warnings[] = $warning;
                }
            }
        }

        $warnings = array_values(array_unique($warnings));
        $startedAt = $this->parseClientTimestamp($startedAtRaw);
        $durationSeconds = $startedAt ? max(0, (int) $startedAt->diffInSeconds($now)) : null;

        $eventType = match (true) {
            $failedCount > 0 => 'sync_failed',
            $warnings !== [] => 'sync_warning',
            default => 'sync_completed',
        };

        $effectivePending = $remainingPendingCount !== null
            ? max(0, $remainingPendingCount)
            : $failedCount;

        $statusModel = OutletPosStatus::firstOrNew(['outlet_id' => $outlet->id]);
        $statusModel->kasir_id = $kasir?->id ?? $statusModel->kasir_id;
        $statusModel->last_seen_at = $now;
        $statusModel->last_online_at = $now;
        $statusModel->last_synced_at = $now;
        if ($startedAt) {
            $statusModel->last_offline_started_at = $startedAt;
        }
        $statusModel->pending_offline_count = $effectivePending;
        $statusModel->failed_offline_count = $failedCount;
        $statusModel->last_error = $failedErrors[0]['error'] ?? ($warnings[0] ?? null);
        if ($statusModel->last_error !== null) {
            $statusModel->last_error = mb_substr($statusModel->last_error, 0, 500);
        }
        if ($ip !== null && $ip !== '') {
            $statusModel->last_ip = mb_substr($ip, 0, 45);
        }
        if ($clientInfo !== null && $clientInfo !== []) {
            $statusModel->client_info = $clientInfo;
        }
        $statusModel->last_sync_summary = [
            'at' => $now->toIso8601String(),
            'event_type' => $eventType,
            'batch_size' => count($results),
            'synced_count' => $syncedCount,
            'duplicate_count' => $duplicateCount,
            'failed_count' => $failedCount,
            'warnings_count' => count($warnings),
            'warnings' => $warnings,
            'failed_errors' => $failedErrors,
            'invoice_nos' => $invoiceNos,
            'duration_seconds' => $durationSeconds,
        ];
        $statusModel->save();

        return OutletOfflineIncident::create([
            'outlet_id' => $outlet->id,
            'user_id' => $kasir?->id,
            'event_type' => $eventType,
            'started_at' => $startedAt,
            'resolved_at' => $failedCount === 0 ? $now : null,
            'duration_seconds' => $durationSeconds,
            'offline_orders_count' => count($results),
            'synced_orders_count' => $syncedCount + $duplicateCount,
            'failed_orders_count' => $failedCount,
            'warnings_count' => count($warnings),
            'client_info' => $clientInfo ?: null,
            'details' => [
                'synced_count' => $syncedCount,
                'duplicate_count' => $duplicateCount,
                'failed_count' => $failedCount,
                'warnings' => $warnings,
                'failed_errors' => $failedErrors,
                'invoice_nos' => $invoiceNos,
                'ip' => $ip,
            ],
            'created_at' => $now,
        ]);
    }

    /**
     * Snapshot konektivitas seluruh outlet (atau 1 outlet) dalam format konsisten untuk UI & JSON.
     *
     * @return array{
     *     generated_at: string,
     *     stale_threshold_seconds: int,
     *     summary: array<string, int>,
     *     outlets: list<array<string, mixed>>,
     *     recent_incidents: list<array<string, mixed>>
     * }
     */
    public function snapshot(?int $outletId = null, ?int $staleSeconds = null): array
    {
        $now = now();
        $staleThreshold = $staleSeconds !== null ? max(10, $staleSeconds) : $this->staleThresholdSeconds();

        $outlets = Outlet::query()
            ->when($outletId !== null, fn ($q) => $q->whereKey($outletId))
            ->where('is_active', true)
            ->with(['posStatus.kasir'])
            ->orderBy('name')
            ->get();

        $openShifts = Shift::query()
            ->where('status', 'berjalan')
            ->when($outletId !== null, fn ($q) => $q->where('outlet_id', $outletId))
            ->with('kasir:id,name')
            ->latest('id')
            ->get()
            ->unique('outlet_id')
            ->keyBy('outlet_id');

        $offlineOrdersTodayByOutlet = Order::query()
            ->when($outletId !== null, fn ($q) => $q->where('outlet_id', $outletId))
            ->whereDate('created_at', today())
            ->where('invoice_no', 'like', 'OFF-%')
            ->selectRaw('outlet_id, COUNT(*) as cnt')
            ->groupBy('outlet_id')
            ->pluck('cnt', 'outlet_id');

        $incidentsToday = OutletOfflineIncident::query()
            ->when($outletId !== null, fn ($q) => $q->where('outlet_id', $outletId))
            ->whereDate('created_at', today())
            ->get()
            ->groupBy('outlet_id');

        $warningsTodayByOutlet = ActivityLog::query()
            ->where('action', 'pos.offline_sync_warning')
            ->whereDate('created_at', today())
            ->get()
            ->groupBy(fn (ActivityLog $log): int => (int) ($log->properties['outlet_id'] ?? 0));

        $rows = [];
        $summary = [
            'total_outlets' => $outlets->count(),
            'online_count' => 0,
            'offline_count' => 0,
            'pending_sync_count' => 0,
            'idle_count' => 0,
            'total_pending_orders' => 0,
            'total_failed_orders' => 0,
            'offline_orders_today' => (int) $offlineOrdersTodayByOutlet->sum(),
            'incidents_today' => (int) $incidentsToday->flatten()->count(),
        ];

        foreach ($outlets as $outlet) {
            /** @var OutletPosStatus|null $status */
            $status = $outlet->posStatus;
            /** @var Shift|null $shift */
            $shift = $openShifts->get($outlet->id);

            $lastSeenAt = $status?->last_seen_at;
            $lastSeenAgo = $lastSeenAt ? max(0, (int) $lastSeenAt->diffInSeconds($now)) : null;
            $hasOpenShift = $shift !== null;
            $pendingCount = (int) ($status?->pending_offline_count ?? 0);
            $failedCount = (int) ($status?->failed_offline_count ?? 0);
            $offlineToday = (int) ($offlineOrdersTodayByOutlet[$outlet->id] ?? 0);
            $warningLogsToday = $warningsTodayByOutlet->get($outlet->id, collect());
            $outletIncidentsToday = $incidentsToday->get($outlet->id, collect());

            $isHeartbeatFresh = $lastSeenAgo !== null && $lastSeenAgo <= $staleThreshold;
            $wasSeenToday = $lastSeenAt !== null && $lastSeenAt->isToday();

            [$state, $stateLabel, $severity] = $this->resolveState(
                $hasOpenShift,
                $wasSeenToday,
                $isHeartbeatFresh,
                $lastSeenAgo,
                $pendingCount,
                $failedCount,
            );

            match ($state) {
                'online' => $summary['online_count']++,
                'offline' => $summary['offline_count']++,
                'pending_sync' => $summary['pending_sync_count']++,
                default => $summary['idle_count']++,
            };

            $summary['total_pending_orders'] += $pendingCount;
            $summary['total_failed_orders'] += $failedCount;

            $diagnostics = $this->buildDiagnostics(
                $state,
                $hasOpenShift,
                $lastSeenAgo,
                $staleThreshold,
                $pendingCount,
                $failedCount,
                $status?->last_error,
                $warningLogsToday,
            );

            $rows[] = [
                'outlet_id' => $outlet->id,
                'outlet_name' => $outlet->name,
                'state' => $state,
                'state_label' => $stateLabel,
                'severity' => $severity,
                'has_open_shift' => $hasOpenShift,
                'shift' => $shift ? [
                    'id' => $shift->id,
                    'kasir_id' => $shift->kasir_id,
                    'kasir_name' => $shift->kasir?->name,
                    'opened_at' => $shift->opened_at?->toIso8601String(),
                ] : null,
                'active_kasir_name' => $shift?->kasir?->name ?? $status?->kasir?->name,
                'last_seen_at' => $lastSeenAt?->toIso8601String(),
                'last_seen_ago_seconds' => $lastSeenAgo,
                'last_seen_label' => $lastSeenAgo !== null ? $this->formatDuration($lastSeenAgo).' lalu' : 'Belum terdeteksi',
                'last_synced_at' => $status?->last_synced_at?->toIso8601String(),
                'pending_offline_count' => $pendingCount,
                'failed_offline_count' => $failedCount,
                'offline_orders_today' => $offlineToday,
                'incidents_today_count' => $outletIncidentsToday->count(),
                'warnings_today_count' => $warningLogsToday->count(),
                'last_error' => $status?->last_error,
                'last_ip' => $status?->last_ip,
                'client_info' => $status?->client_info,
                'last_sync_summary' => $status?->last_sync_summary,
                'diagnostics' => $diagnostics,
            ];
        }

        // Urutkan: offline & bermasalah paling atas agar langsung terlihat oleh admin dan parser.
        $severityRank = ['critical' => 0, 'warning' => 1, 'ok' => 2, 'muted' => 3];
        usort($rows, fn (array $a, array $b): int => [$severityRank[$a['severity']] ?? 9, $a['outlet_name']] <=> [$severityRank[$b['severity']] ?? 9, $b['outlet_name']]);

        $recentIncidents = OutletOfflineIncident::query()
            ->when($outletId !== null, fn ($q) => $q->where('outlet_id', $outletId))
            ->with(['outlet:id,name', 'user:id,name'])
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (OutletOfflineIncident $incident): array => [
                'id' => $incident->id,
                'outlet_id' => $incident->outlet_id,
                'outlet_name' => $incident->outlet?->name,
                'user_name' => $incident->user?->name,
                'event_type' => $incident->event_type,
                'event_label' => OutletOfflineIncident::EVENT_LABELS[$incident->event_type] ?? $incident->event_type,
                'started_at' => $incident->started_at?->toIso8601String(),
                'resolved_at' => $incident->resolved_at?->toIso8601String(),
                'duration_seconds' => $incident->duration_seconds,
                'duration_label' => $incident->duration_seconds !== null ? $this->formatDuration($incident->duration_seconds) : null,
                'offline_orders_count' => $incident->offline_orders_count,
                'synced_orders_count' => $incident->synced_orders_count,
                'failed_orders_count' => $incident->failed_orders_count,
                'warnings_count' => $incident->warnings_count,
                'client_info' => $incident->client_info,
                'details' => $incident->details,
                'created_at' => $incident->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'generated_at' => $now->toIso8601String(),
            'stale_threshold_seconds' => $staleThreshold,
            'summary' => $summary,
            'outlets' => $rows,
            'recent_incidents' => $recentIncidents,
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function resolveState(
        bool $hasOpenShift,
        bool $wasSeenToday,
        bool $isHeartbeatFresh,
        ?int $lastSeenAgo,
        int $pendingCount,
        int $failedCount,
    ): array {
        if ($failedCount > 0 || ($pendingCount > 0 && $isHeartbeatFresh)) {
            $label = $failedCount > 0
                ? "Gagal Sync ({$failedCount})"
                : "Antrian Offline ({$pendingCount})";

            return ['pending_sync', $label, 'warning'];
        }

        if (($hasOpenShift || $wasSeenToday) && ! $isHeartbeatFresh) {
            if ($lastSeenAgo === null) {
                return ['offline', 'Offline (Belum Terdeteksi)', 'critical'];
            }

            // Jika tidak ada shift terbuka dan sudah lama sekali tidak aktif (> 15 menit), anggap tutup/idle.
            if (! $hasOpenShift && $lastSeenAgo > 900) {
                return ['idle', 'Shift Tutup', 'muted'];
            }

            return ['offline', 'Terdeteksi Offline ('.$this->formatDuration($lastSeenAgo).')', 'critical'];
        }

        if ($isHeartbeatFresh) {
            return ['online', 'Online', 'ok'];
        }

        return ['idle', 'Shift Tutup', 'muted'];
    }

    /**
     * @param  Collection<int, ActivityLog>  $warningLogsToday
     * @return list<string>
     */
    private function buildDiagnostics(
        string $state,
        bool $hasOpenShift,
        ?int $lastSeenAgo,
        int $staleThreshold,
        int $pendingCount,
        int $failedCount,
        ?string $lastError,
        Collection $warningLogsToday,
    ): array {
        $notes = [];

        if ($state === 'offline') {
            $notes[] = $lastSeenAgo !== null
                ? "Heartbeat terhenti {$this->formatDuration($lastSeenAgo)} (batas deteksi {$staleThreshold} dtk)"
                : ($hasOpenShift ? 'Shift berjalan tetapi perangkat kasir belum mengirim heartbeat.' : 'Perangkat kasir terputus.');
        }

        if ($pendingCount > 0) {
            $notes[] = "{$pendingCount} transaksi offline menunggu sinkronisasi di perangkat kasir.";
        }

        if ($failedCount > 0) {
            $notes[] = "{$failedCount} transaksi gagal disinkronkan dan perlu pemeriksaan.";
        }

        if ($warningLogsToday->isNotEmpty()) {
            $notes[] = "{$warningLogsToday->count()} peringatan sinkronisasi hari ini (stok minus / kupon / jadwal).";
        }

        if ($lastError !== null && $lastError !== '') {
            $notes[] = "Catatan terakhir: {$lastError}";
        }

        return $notes;
    }

    private function parseClientTimestamp(?string $raw): ?Carbon
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            $parsed = Carbon::parse($raw);
            if ($parsed->greaterThan(now()->addMinutes(5))) {
                return now();
            }

            return $parsed;
        } catch (Throwable) {
            return null;
        }
    }

    public function formatDuration(int $seconds): string
    {
        $seconds = max(0, $seconds);

        if ($seconds < 60) {
            return "{$seconds} dtk";
        }

        $minutes = intdiv($seconds, 60);
        if ($minutes < 60) {
            $remSec = $seconds % 60;

            return $remSec > 0 ? "{$minutes} mnt {$remSec} dtk" : "{$minutes} mnt";
        }

        $hours = intdiv($minutes, 60);
        $remMin = $minutes % 60;

        return $remMin > 0 ? "{$hours} jam {$remMin} mnt" : "{$hours} jam";
    }
}
