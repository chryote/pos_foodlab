<?php

namespace App\Filament\Resources\Shipments\Tables;

use App\Filament\Resources\Shipments\ShipmentActions;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Services\Dsh\TaskInboxService;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ShipmentsTable
{
    protected const STATUS_LABELS = [
        'dalam_perjalanan' => 'Dalam Perjalanan',
        'terkirim' => 'Tiba di Outlet',
    ];

    protected const STATUS_COLORS = [
        'dalam_perjalanan' => 'warning',
        'terkirim' => 'success',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query
                ->with(['outlet', 'shippedBy', 'deliveredBy', 'packingOrder.productionBatch.purchaseOrder'])
                ->withCount('incidents')
                ->withExists('deliveryInvoice'))
            ->columns([
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn ($record) => $record->isLate() ? 'danger' : (self::STATUS_COLORS[$record->status] ?? 'gray'))
                    ->description(function ($record) {
                        if ($since = $record->inTransitSince()) {
                            return ($record->isLate() ? '⚠ lewat batas '.config('shipping.transit_sla_hours').' jam · ' : 'di jalan ').TaskInboxService::ageLabel($since);
                        }

                        $by = $record->delivered_source === 'outlet' ? 'dikonfirmasi kasir outlet' : ($record->deliveredBy?->name ? 'dikonfirmasi '.$record->deliveredBy->name : null);

                        return $by;
                    }),
                TextColumn::make('packingOrder.productionBatch.batch_no')
                    ->label('No. Batch')
                    // Satu kotak cari untuk no. batch, no. PO, outlet, ekspedisi, dan resi.
                    ->searchable(query: fn ($query, string $search) => $query
                        ->where(fn ($q) => $q
                            ->where('vendor_logistik', 'like', "%{$search}%")
                            ->orWhere('tracking_no', 'like', "%{$search}%")
                            ->orWhereHas('outlet', fn ($o) => $o->where('name', 'like', "%{$search}%"))
                            ->orWhereHas('packingOrder.productionBatch', fn ($b) => $b
                                ->where('batch_no', 'like', "%{$search}%")
                                ->orWhereHas('purchaseOrder', fn ($po) => $po->where('po_no', 'like', "%{$search}%")))))
                    ->weight('semibold')
                    ->description(fn ($record) => collect([
                        $record->outlet?->name,
                        $record->packingOrder?->productionBatch?->purchaseOrder?->po_no,
                    ])->filter()->implode(' · ')),
                TextColumn::make('vendor_logistik')
                    ->label('Ekspedisi')
                    ->placeholder('—')
                    ->description(fn ($record) => collect([
                        $record->tracking_no ? 'Resi '.$record->tracking_no : null,
                        $record->boxes_picked ? $record->boxes_picked.' kardus' : null,
                    ])->filter()->implode(' · ') ?: null),
                TextColumn::make('incidents_count')
                    ->label('Kendala')
                    ->badge()
                    ->color('warning')
                    ->formatStateUsing(fn ($state) => $state > 0 ? $state.' laporan' : '—')
                    ->placeholder('—'),
                TextColumn::make('packingOrder.handover_note')
                    ->label('Catatan Packing')
                    ->placeholder('—')
                    ->limit(40)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('shippedBy.name')
                    ->label('Dikirim Oleh')
                    ->visibleFrom('xl'),
                TextColumn::make('shipped_at')
                    ->label('Dikirim')
                    ->dateTime('d M Y H:i')
                    ->visibleFrom('lg'),
                TextColumn::make('delivered_at')
                    ->label('Sampai')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—')
                    ->visibleFrom('lg'),
            ])
            // Yang masih di jalan di atas (terlama dulu — paling mungkin terlambat), lalu yang sudah tiba, terbaru dulu.
            ->defaultSort(fn ($query) => $query
                ->orderByRaw("case shipments.status when 'dalam_perjalanan' then 1 else 2 end")
                ->orderByRaw("case when shipments.status = 'dalam_perjalanan' then shipments.shipped_at end asc")
                ->orderByDesc('shipments.shipped_at'))
            ->recordUrl(fn ($record) => ShipmentResource::getUrl('view', ['record' => $record]))
            // Antrean kerja: setiap kunjungan mulai tanpa filter tersimpan (filter dari kartu dasbor tidak 'menempel').
            ->persistFiltersInSession(false)
            ->filters([
                SelectFilter::make('status')->options(self::STATUS_LABELS),
                Filter::make('perlu_tindakan')
                    ->label('Perlu tindakan saya (masih di jalan)')
                    ->toggle()
                    ->query(fn ($query) => $query->where('shipments.status', 'dalam_perjalanan')),
                Filter::make('terlambat')
                    ->label('Lewat batas waktu')
                    ->toggle()
                    ->query(fn ($query) => $query->where('shipments.status', 'dalam_perjalanan')->where('shipments.shipped_at', '<=', now()->subHours((int) config('shipping.transit_sla_hours')))),
                Filter::make('ada_kendala')
                    ->label('Ada kendala dilaporkan')
                    ->toggle()
                    ->query(fn ($query) => $query->has('incidents')),
                Filter::make('menunggu_invoice')
                    ->label('Tiba, menunggu invoice outlet')
                    ->toggle()
                    ->query(fn ($query) => $query->where('shipments.status', 'terkirim')->whereDoesntHave('deliveryInvoice')),
            ])
            ->emptyStateIcon(Heroicon::OutlinedTruck)
            ->emptyStateHeading('Belum ada pengiriman')
            ->emptyStateDescription('Klik "Mulai Pengiriman" di atas untuk mengambil paket yang sudah lolos QC dari Packing.')
            // Aksi di kiri: tabel lebar tidak memaksa tombol keluar dari layar (sama seperti Packing).
            ->recordActions([
                ViewAction::make()->iconButton(),
                ShipmentActions::deliver(),
                ShipmentActions::incident()->iconButton()->tooltip('Lapor kendala'),
                ...ShipmentActions::documents(),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start');
    }
}
