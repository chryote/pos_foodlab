<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Services\Pos\OutletConnectivityService;
use Illuminate\Console\Command;

/**
 * Laporan status konektivitas & sinkronisasi offline POS per outlet (tabel atau JSON)
 * untuk diagnosa cepat oleh tim teknis maupun agentic coder.
 */
class PosOfflineStatus extends Command
{
    protected $signature = 'pos:offline-status
        {--outlet= : Filter berdasarkan ID atau potongan nama outlet}
        {--stale= : Override batas detik tanpa heartbeat sebelum ditandai offline}
        {--json : Keluarkan snapshot diagnostik dalam format JSON}';

    protected $description = 'Tampilkan status konektivitas offline POS per outlet dan insiden sinkronisasi terbaru';

    public function handle(OutletConnectivityService $connectivity): int
    {
        $outletOption = $this->option('outlet');
        $outletId = null;

        if (is_string($outletOption) && trim($outletOption) !== '') {
            $trimmed = trim($outletOption);
            $outlet = is_numeric($trimmed)
                ? Outlet::find((int) $trimmed)
                : Outlet::where('name', 'like', "%{$trimmed}%")->orderBy('id')->first();

            if (! $outlet) {
                $this->error("Outlet tidak ditemukan: {$trimmed}");

                return self::FAILURE;
            }

            $outletId = $outlet->id;
        }

        $staleOption = $this->option('stale');
        $staleSeconds = is_numeric($staleOption) ? (int) $staleOption : null;
        $snapshot = $connectivity->snapshot($outletId, $staleSeconds);

        if ($this->option('json')) {
            $this->line((string) json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $summary = $snapshot['summary'];
        $this->info(sprintf(
            'POS Offline Detector (%s) — Online: %d | Offline: %d | Antrian/Gagal Sync: %d | Order OFF-* hari ini: %d',
            $snapshot['generated_at'],
            $summary['online_count'],
            $summary['offline_count'],
            $summary['pending_sync_count'],
            $summary['offline_orders_today'],
        ));

        $this->table(
            ['ID', 'Outlet', 'Status', 'Kasir', 'Heartbeat', 'Pending', 'Gagal', 'OFF Hari Ini', 'Diagnostik'],
            array_map(fn (array $row): array => [
                $row['outlet_id'],
                $row['outlet_name'],
                $row['state_label'],
                $row['active_kasir_name'] ?? '—',
                $row['last_seen_label'],
                $row['pending_offline_count'],
                $row['failed_offline_count'],
                $row['offline_orders_today'],
                $row['diagnostics'] !== [] ? implode(' | ', $row['diagnostics']) : 'Normal',
            ], $snapshot['outlets']),
        );

        if ($snapshot['recent_incidents'] !== []) {
            $this->newLine();
            $this->info('Insiden Offline / Sync Terbaru:');
            $this->table(
                ['Waktu', 'Outlet', 'Kejadian', 'Durasi', 'Sinkron/Total', 'Gagal', 'Warning'],
                array_map(fn (array $inc): array => [
                    $inc['created_at'] ?? '—',
                    $inc['outlet_name'] ?? '—',
                    $inc['event_label'],
                    $inc['duration_label'] ?? '—',
                    $inc['offline_orders_count'] > 0 ? "{$inc['synced_orders_count']}/{$inc['offline_orders_count']}" : '—',
                    $inc['failed_orders_count'],
                    $inc['warnings_count'],
                ], array_slice($snapshot['recent_incidents'], 0, 10)),
            );
        }

        return self::SUCCESS;
    }
}
