<?php

namespace App\Filament\Resources\CancellationRequests\Schemas;

use App\Filament\Support\Idr;
use App\Models\CancellationRequest;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class CancellationRequestInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('status')
                ->label('Status Pengajuan')
                ->badge()
                ->formatStateUsing(fn (string $state): string => CancellationRequest::STATUSES[$state] ?? $state)
                ->color(fn (string $state): string => match ($state) {
                    'menunggu' => 'warning',
                    'disetujui' => 'success',
                    default => 'danger',
                }),
            TextEntry::make('order.status')
                ->label('Status Pesanan')
                ->badge()
                ->formatStateUsing(fn (?string $state): string => match ($state) {
                    'diproses' => 'Diproses',
                    'siap' => 'Siap Diambil',
                    'diambil' => 'Diambil',
                    'dibatalkan' => 'Dibatalkan',
                    default => $state ?? '—',
                })
                ->color(fn (?string $state): string => match ($state) {
                    'diproses' => 'warning',
                    'siap' => 'info',
                    'diambil' => 'success',
                    'dibatalkan' => 'danger',
                    default => 'gray',
                }),
            TextEntry::make('order.invoice_no')->label('No. Invoice'),
            TextEntry::make('order.queue_no')
                ->label('No. Antrian')
                ->formatStateUsing(fn ($state): string => '#'.str_pad((string) $state, 3, '0', STR_PAD_LEFT)),
            TextEntry::make('order.outlet.name')->label('Outlet')->placeholder('—'),
            TextEntry::make('order.total')
                ->label('Total')
                ->formatStateUsing(fn ($state): string => Idr::format($state ?? 0)),
            TextEntry::make('order.payment_method')
                ->label('Metode Bayar')
                ->formatStateUsing(fn (?string $state): string => strtoupper((string) $state)),
            TextEntry::make('items_summary')
                ->label('Rincian Pesanan')
                ->state(fn (CancellationRequest $record): string => $record->order?->items
                    ?->map(fn ($it): string => $it->qty.'× '.($it->product?->name ?? 'Produk dihapus'))
                    ->implode(', ') ?: '—')
                ->columnSpanFull(),
            TextEntry::make('requestedBy.name')->label('Diajukan Oleh')->placeholder('—'),
            TextEntry::make('requested_at')->label('Waktu Pengajuan')->dateTime('d M Y H:i'),
            TextEntry::make('note')->label('Catatan Kasir')->placeholder('—')->columnSpanFull(),
            TextEntry::make('approved_by_display')
                ->label('Diputuskan Oleh')
                ->state(fn (CancellationRequest $record): string => $record->resolved_at
                    ? ($record->approvedBy?->name ?? 'Sistem (Otomatis)')
                    : '—'),
            TextEntry::make('resolved_at')->label('Waktu Keputusan')->dateTime('d M Y H:i')->placeholder('—'),
            TextEntry::make('decision_note')->label('Alasan / Catatan Admin')->placeholder('Belum ada catatan.')->columnSpanFull(),
        ])->columns(2);
    }
}
