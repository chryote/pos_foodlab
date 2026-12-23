<?php

namespace App\Filament\Resources\PrinterConnectionLogs\Schemas;

use App\Models\PrinterConnectionLog;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class PrinterConnectionLogInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('created_at')->label('Waktu')->dateTime('d M Y H:i:s'),
            TextEntry::make('outlet.name')->label('Outlet')->placeholder('—'),
            TextEntry::make('user.name')->label('Kasir')->placeholder('—'),
            TextEntry::make('mode')
                ->label('Mode')
                ->badge()
                ->formatStateUsing(fn (string $state): string => PrinterConnectionLog::MODE_LABELS[$state] ?? $state),
            TextEntry::make('operation')
                ->label('Aksi')
                ->formatStateUsing(fn (string $state): string => PrinterConnectionLog::OPERATION_LABELS[$state] ?? $state),
            TextEntry::make('printer_name')->label('Nama Printer')->placeholder('—'),
            TextEntry::make('device_label')->label('Perangkat Kasir')->placeholder('—'),
            TextEntry::make('ip_address')->label('Alamat IP')->placeholder('—'),
            TextEntry::make('error_name')->label('Tipe Error')->placeholder('—'),
            TextEntry::make('duration_ms')
                ->label('Durasi')
                ->state(fn (PrinterConnectionLog $record): string => $record->duration_ms !== null ? $record->duration_ms.' ms' : '—'),
            TextEntry::make('bytes_progress')
                ->label('Progress Data')
                ->state(fn (PrinterConnectionLog $record): string => $record->bytes_total !== null
                    ? ($record->bytes_sent ?? 0).' / '.$record->bytes_total.' byte'
                    : '—'),
            TextEntry::make('error_message')->label('Pesan Error')->columnSpanFull(),
            TextEntry::make('user_agent')->label('User Agent')->placeholder('—')->columnSpanFull(),
            TextEntry::make('handshake_json')
                ->label('Trace Handshake')
                ->state(fn (PrinterConnectionLog $record): string => self::formatJson($record->handshake))
                ->columnSpanFull(),
            TextEntry::make('metrics_json')
                ->label('Metrik & Layanan GATT')
                ->state(fn (PrinterConnectionLog $record): string => self::formatJson($record->metrics))
                ->columnSpanFull(),
            TextEntry::make('device_info_json')
                ->label('Info Perangkat & Izin')
                ->state(fn (PrinterConnectionLog $record): string => self::formatJson($record->device_info))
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
