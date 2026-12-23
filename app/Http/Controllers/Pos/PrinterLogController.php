<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesCurrentOutlet;
use App\Models\Outlet;
use App\Models\PrinterConnectionLog;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PrinterLogController extends Controller
{
    use ResolvesCurrentOutlet;

    /**
     * Simpan log kegagalan koneksi/cetak printer thermal (beserta trace handshake, info perangkat, dan metrik) ke DB dan file log server.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'string', 'in:bluetooth,usb,browser'],
            'operation' => ['required', 'string', 'in:pair,test_print,print,open_drawer'],
            'printer_name' => ['nullable', 'string', 'max:120'],
            'error_name' => ['nullable', 'string', 'max:80'],
            'error_message' => ['required', 'string', 'max:500'],
            'duration_ms' => ['nullable', 'integer', 'min:0', 'max:3600000'],
            'bytes_total' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'bytes_sent' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'device_info' => ['nullable', 'array'],
            'handshake' => ['nullable', 'array', 'max:120'],
            'metrics' => ['nullable', 'array'],
        ]);

        $outlet = $this->resolveOutletSafely();
        $deviceInfo = $data['device_info'] ?? [];
        $userAgent = $this->resolveUserAgent($deviceInfo, $request->userAgent());
        $deviceLabel = $this->resolveDeviceLabel($deviceInfo, $userAgent);

        $log = PrinterConnectionLog::create([
            'outlet_id' => $outlet?->id,
            'user_id' => Auth::id(),
            'mode' => $data['mode'],
            'operation' => $data['operation'],
            'printer_name' => $data['printer_name'] ?? null,
            'device_label' => $deviceLabel,
            'error_name' => $data['error_name'] ?? null,
            'error_message' => $data['error_message'],
            'duration_ms' => $data['duration_ms'] ?? null,
            'bytes_total' => $data['bytes_total'] ?? null,
            'bytes_sent' => $data['bytes_sent'] ?? null,
            'device_info' => $deviceInfo ?: null,
            'handshake' => $data['handshake'] ?? null,
            'metrics' => $data['metrics'] ?? null,
            'user_agent' => $userAgent ? Str::limit($userAgent, 500, '') : null,
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);

        Log::channel('printer')->warning('Printer connection/print failed', [
            'log_id' => $log->id,
            'outlet_id' => $outlet?->id,
            'outlet_name' => $outlet?->name,
            'user_id' => Auth::id(),
            'user_name' => Auth::user()?->name,
            'mode' => $log->mode,
            'operation' => $log->operation,
            'printer_name' => $log->printer_name,
            'device_label' => $log->device_label,
            'error_name' => $log->error_name,
            'error_message' => $log->error_message,
            'duration_ms' => $log->duration_ms,
            'bytes_sent' => $log->bytes_sent,
            'bytes_total' => $log->bytes_total,
            'device_info' => $log->device_info,
            'metrics' => $log->metrics,
            'handshake' => $log->handshake,
            'ip_address' => $log->ip_address,
        ]);

        $printerLabel = $log->printer_name ?: strtoupper($log->mode);
        $opLabel = PrinterConnectionLog::OPERATION_LABELS[$log->operation] ?? $log->operation;

        ActivityLogger::log(
            'pos.printer_failed',
            "Gagal {$opLabel} pada {$printerLabel} ({$deviceLabel}): {$log->error_message}",
            $log,
            [
                'printer_log_id' => $log->id,
                'outlet' => $outlet?->name,
                'mode' => $log->mode,
                'operation' => $log->operation,
                'printer' => $log->printer_name,
                'device' => $deviceLabel,
                'error_name' => $log->error_name,
                'duration_ms' => $log->duration_ms,
                'bytes_sent' => $log->bytes_sent,
                'bytes_total' => $log->bytes_total,
            ]
        );

        return response()->json(['ok' => true, 'id' => $log->id], 201);
    }

    private function resolveOutletSafely(): ?Outlet
    {
        try {
            return $this->currentOutlet();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $deviceInfo
     */
    private function resolveUserAgent(array $deviceInfo, ?string $headerUserAgent): ?string
    {
        $clientUa = $deviceInfo['userAgent'] ?? null;
        if (is_string($clientUa) && $clientUa !== '') {
            return $clientUa;
        }

        return $headerUserAgent;
    }

    /**
     * @param  array<string, mixed>  $deviceInfo
     */
    private function resolveDeviceLabel(array $deviceInfo, ?string $userAgent): string
    {
        $parts = [];
        $ua = (string) ($userAgent ?? '');

        if (preg_match('/Android\s+([0-9.]+)(?:;\s*([^;)]+))?/i', $ua, $match)) {
            $os = 'Android '.$match[1];
            $model = trim($match[2] ?? '');
            if ($model !== '' && $model !== 'K') {
                $os .= " ({$model})";
            }
            $parts[] = $os;
        } elseif (preg_match('/Windows NT ([0-9.]+)/i', $ua)) {
            $parts[] = 'Windows';
        } elseif (preg_match('/(iPad|iPhone).*OS ([0-9_]+)/i', $ua, $match)) {
            $parts[] = $match[1].' '.str_replace('_', '.', $match[2]);
        } elseif (is_string($deviceInfo['platform'] ?? null) && $deviceInfo['platform'] !== '') {
            $parts[] = $deviceInfo['platform'];
        }

        if (preg_match('/SamsungBrowser\/([0-9.]+)/i', $ua, $match)) {
            $parts[] = 'Samsung Internet '.$match[1];
        } elseif (preg_match('/EdgA?\/([0-9.]+)/i', $ua, $match)) {
            $parts[] = 'Edge '.$match[1];
        } elseif (preg_match('/Chrome\/([0-9.]+)/i', $ua, $match)) {
            $parts[] = 'Chrome '.$match[1];
        }

        if ($parts === []) {
            return $ua !== '' ? Str::limit($ua, 160, '') : 'Perangkat tidak dikenal';
        }

        return Str::limit(implode(' · ', $parts), 160, '');
    }
}
