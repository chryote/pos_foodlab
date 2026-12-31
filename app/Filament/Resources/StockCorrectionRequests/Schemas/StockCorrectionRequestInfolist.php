<?php

namespace App\Filament\Resources\StockCorrectionRequests\Schemas;

use App\Models\StockCorrectionRequest;
use App\Services\Pos\OutletLotService;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Schema;

class StockCorrectionRequestInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('request_no')->label('No. Pengajuan')->weight('semibold'),
            TextEntry::make('status')
                ->label('Status')
                ->badge()
                ->formatStateUsing(fn (string $state): string => StockCorrectionRequest::STATUSES[$state] ?? $state)
                ->color(fn (string $state): string => match ($state) {
                    'menunggu' => 'warning',
                    'disetujui' => 'success',
                    default => 'danger',
                }),
            TextEntry::make('outlet.name')->label('Outlet')->placeholder('—'),
            TextEntry::make('reason')
                ->label('Alasan')
                ->formatStateUsing(fn (string $state): string => OutletLotService::ADMIN_REASONS[$state] ?? $state),
            TextEntry::make('invoice_ref')
                ->label('Referensi Invoice')
                ->state(fn (StockCorrectionRequest $record): string => $record->deliveryInvoice?->invoice_no ?? $record->invoice_code ?? '—'),
            TextEntry::make('requestedBy.name')->label('Diajukan Oleh')->placeholder('—'),
            TextEntry::make('created_at')->label('Waktu Pengajuan')->dateTime('d M Y H:i'),
            TextEntry::make('note')->label('Keterangan Admin')->placeholder('—')->columnSpanFull(),
            ViewEntry::make('items_table')
                ->label('Rincian Item Koreksi')
                ->view('filament.stock-corrections.review')
                ->viewData(fn (StockCorrectionRequest $record): array => ['request' => $record])
                ->columnSpanFull(),
            TextEntry::make('reviewedBy.name')->label('Diputuskan Oleh')->placeholder('Menunggu Holding'),
            TextEntry::make('reviewed_at')->label('Waktu Keputusan')->dateTime('d M Y H:i')->placeholder('—'),
            TextEntry::make('review_note')->label('Catatan Holding')->placeholder('Belum ada catatan.')->columnSpanFull(),
        ])->columns(2);
    }
}
