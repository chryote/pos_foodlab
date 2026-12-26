<?php

namespace App\Filament\Resources\OutletOfflineIncidents\Schemas;

use App\Models\OutletOfflineIncident;
use App\Services\Pos\OutletConnectivityService;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class OutletOfflineIncidentInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('created_at')->label('Waktu Tercatat')->dateTime('d M Y H:i:s'),
            TextEntry::make('outlet.name')->label('Outlet')->placeholder('—'),
            TextEntry::make('user.name')->label('Kasir')->placeholder('—'),
            TextEntry::make('event_type')
                ->label('Jenis Kejadian')
                ->badge()
                ->formatStateUsing(fn (string $state): string => OutletOfflineIncident::EVENT_LABELS[$state] ?? $state),
            TextEntry::make('started_at')->label('Mulai Offline')->dateTime('d M Y H:i:s')->placeholder('—'),
            TextEntry::make('resolved_at')->label('Pulih / Selesai')->dateTime('d M Y H:i:s')->placeholder('—'),
            TextEntry::make('duration_seconds')
                ->label('Durasi Offline')
                ->state(fn (OutletOfflineIncident $record): string => $record->duration_seconds !== null
                    ? app(OutletConnectivityService::class)->formatDuration($record->duration_seconds)
                    : '—'),
            TextEntry::make('orders_summary')
                ->label('Ringkasan Transaksi')
                ->state(fn (OutletOfflineIncident $record): string => "{$record->synced_orders_count} sinkron / {$record->offline_orders_count} total · {$record->failed_orders_count} gagal · {$record->warnings_count} warning"),
            TextEntry::make('client_info_json')
                ->label('Info Perangkat POS')
                ->state(fn (OutletOfflineIncident $record): string => self::formatJson($record->client_info))
                ->columnSpanFull(),
            TextEntry::make('details_json')
                ->label('Detail Diagnostik & Peringatan (JSON)')
                ->state(fn (OutletOfflineIncident $record): string => self::formatJson($record->details))
                ->columnSpanFull(),
        ])->columns(2);
    }

    private static function formatJson(?array $payload): string
    {
        if (! $payload) {
            return '—';
        }

        return (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
