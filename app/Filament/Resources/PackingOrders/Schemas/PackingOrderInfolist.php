<?php

namespace App\Filament\Resources\PackingOrders\Schemas;

use App\Models\Company;
use App\Models\WarehouseStockLot;
use App\Services\Dsh\PoTimelineService;
use App\Services\Scm\PackingOrderService;
use App\Support\PackingStatus;
use App\Support\QcChecklist;
use App\Support\QcPhotos;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;

class PackingOrderInfolist
{
    protected const STATUS_LABELS = PackingStatus::LABELS;

    protected const STATUS_COLORS = PackingStatus::COLORS;

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('productionBatch.batch_no')->label('No. Batch'),
                TextEntry::make('productionBatch.purchaseOrder.po_no')->label('PO'),
                TextEntry::make('productionBatch.purchaseOrder.outlet.name')->label('Outlet'),
                TextEntry::make('packedBy.name')->label('Dikemas Oleh')
                    ->state(fn ($record) => $record->packed_at ? $record->packedBy?->name : null)
                    ->placeholder('Belum dikemas'),
                TextEntry::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => self::STATUS_COLORS[$state] ?? 'gray'),
                TextEntry::make('packed_at')->label('Dikemas')->dateTime('d M Y H:i')->placeholder('—'),
                TextEntry::make('shipment.shipped_at')->label('Diambil Pengiriman')->dateTime('d M Y H:i')
                    ->state(fn ($record) => $record->shipment?->shipped_at)
                    ->placeholder(fn ($record) => $record->status === 'qc_lolos' ? 'Belum diambil' : '—'),
                TextEntry::make('shipment.shippedBy.name')->label('Diambil oleh')
                    ->state(fn ($record) => $record->shipment ? ($record->shipment->shippedBy?->name ?? '—').($record->shipment->vendor_logistik ? ' ('.$record->shipment->vendor_logistik.')' : '') : null)
                    ->placeholder('—'),
                TextEntry::make('qcBy.name')->label('Di-QC Oleh')->placeholder('—'),
                TextEntry::make('qc_note')->label('Catatan QC')->placeholder('—'),
                TextEntry::make('qc_fail_reason')->label('Alasan QC gagal')
                    ->formatStateUsing(fn ($state) => PackingOrderService::QC_FAIL_REASONS[$state] ?? $state)
                    ->placeholder('—')
                    ->visible(fn ($record) => $record->qc_fail_reason !== null),
                TextEntry::make('repack_count')->label('Kemas ulang')->suffix('×')
                    ->visible(fn ($record) => $record->repack_count > 0 || $record->status === 'qc_gagal'),
                TextEntry::make('disposition')->label('Tindak lanjut')
                    ->formatStateUsing(fn ($state) => ['kemas_ulang' => 'Kemas ulang', 'dimusnahkan' => 'Dimusnahkan + produksi ulang'][$state] ?? $state)
                    ->visible(fn ($record) => $record->disposition !== null),
                TextEntry::make('disposition_note')->label('Keterangan tindak lanjut')->placeholder('—')
                    ->visible(fn ($record) => $record->disposition !== null),
                TextEntry::make('shortfall_reason')->label('Kemas kurang dari hasil produksi')
                    ->formatStateUsing(fn ($state, $record) => (PackingOrderService::SHORTFALL_REASONS[$state] ?? $state).($record->shortfall_note ? ' — '.$record->shortfall_note : ''))
                    ->placeholder('—')
                    ->visible(fn ($record) => $record->shortfall_reason !== null),
                RepeatableEntry::make('to_pack')
                    ->label('Isi paket')
                    ->state(fn ($record) => PackingOrderInfolist::toPack($record))
                    ->schema([
                        TextEntry::make('name')->label('Bahan'),
                        TextEntry::make('ordered')->label('Dipesan (PO)'),
                        TextEntry::make('produced')->label('Hasil batch'),
                        TextEntry::make('packed')->label('Dikemas'),
                        TextEntry::make('expiry')->label('Kedaluwarsa'),
                        TextEntry::make('lots')->label('Lot terpakai'),
                    ])
                    ->columns(6)
                    ->columnSpanFull(),
                TextEntry::make('qc_checklist')
                    ->label('Daftar periksa QC')
                    ->state(fn ($record) => $record->qc_checklist
                        ? collect(QcChecklist::items())->map(fn ($label, $key) => (in_array($key, $record->qc_checklist, true) ? '✓ ' : '✗ ').$label)->values()->all()
                        : null)
                    ->listWithLineBreaks()
                    ->columnSpanFull()
                    ->visible(fn ($record) => ! empty($record->qc_checklist)),
                ImageEntry::make('qc_photo_paths')
                    ->label('Foto bukti QC')
                    ->disk(QcPhotos::DISK)
                    ->visibility('private')
                    ->imageHeight(120)
                    ->columnSpanFull()
                    ->visible(fn ($record) => ! empty($record->qc_photo_paths)),
                ImageEntry::make('qc_fail_photo_paths')
                    ->label('Foto QC gagal sebelumnya')
                    ->disk(QcPhotos::DISK)
                    ->visibility('private')
                    ->imageHeight(120)
                    ->columnSpanFull()
                    ->visible(fn ($record) => ! empty($record->qc_fail_photo_paths) && $record->qc_fail_photo_paths !== $record->qc_photo_paths),
                TextEntry::make('box_count')->label('Jumlah kardus')->placeholder('—')->visible(fn ($record) => $record->box_count !== null),
                TextEntry::make('handover_note')
                    ->label('Catatan serah terima ke Pengiriman')
                    ->columnSpanFull()
                    ->visible(fn ($record) => $record->handover_note !== null),
                ViewEntry::make('qc_history_view')
                    ->label('')
                    ->view('filament.infolists.qc-history')
                    ->columnSpanFull()
                    ->visible(fn ($record) => ! empty($record->qc_addenda) || ! empty($record->qc_history)),
                PoTimelineService::entry(fn ($record) => $record->productionBatch->purchaseOrder),
            ]);
    }

    /** Per bahan: dipesan di PO, hasil batch, sudah dikemas, dan kedaluwarsa (lot terpakai, atau lot terdekat yang tersedia). */
    public static function toPack($record): array
    {
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
        $batch = $record->productionBatch->load('items.ingredient', 'purchaseOrder.items');
        $ordered = $batch->purchaseOrder?->items->mapWithKeys(fn ($i) => [$i->ingredient_id => (float) ($i->qty_disetujui ?? $i->qty_diminta)]);
        $packed = $record->items()->with('lots.lot')->get()->keyBy('ingredient_id');
        // Paket belum dikemas: pratinjau lot FEFO yang akan diambil (sama dengan Daftar Ambil).
        $pick = $record->status === 'menunggu'
            ? collect(app(PackingOrderService::class)->pickList($record))->keyBy('ingredient_id')
            : collect();
        $produksi = Company::idForOperationalRole('produksi');

        return $batch->items->groupBy('ingredient_id')->map(function ($rows) use ($ordered, $packed, $fmt, $produksi, $pick) {
            $first = $rows->first();
            $unit = $first->ingredient->unit;
            $item = $packed->get($first->ingredient_id);
            $plan = $pick->get($first->ingredient_id);
            $expiry = $item
                ? $item->earliestExpiry()
                : ($plan && $plan['lots'] ? collect($plan['lots'])->pluck('expiry')->filter()->min() : null) ?? WarehouseStockLot::where('company_id', $produksi)->where('ingredient_id', $first->ingredient_id)
                    ->where('qty_remaining', '>', 0)->whereNotNull('expiry_date')->where('expiry_date', '>=', now()->toDateString())->min('expiry_date');

            return [
                'name' => $first->ingredient->name,
                'ordered' => $ordered && $ordered->has($first->ingredient_id) ? $fmt($ordered[$first->ingredient_id]).' '.$unit : '—',
                'produced' => $fmt($rows->sum('qty_dihasilkan')).' '.$unit,
                'packed' => $item ? $fmt($item->qty_dikemas).' '.$unit : '—',
                'expiry' => $expiry ? Carbon::parse($expiry)->format('d M Y') : '—',
                'lots' => $item && $item->lots->isNotEmpty()
                    ? $item->lots->map(fn ($l) => ($l->lot?->lot_no ?? 'lot').' × '.$fmt($l->qty))->implode(', ')
                    : ($plan && $plan['lots']
                        ? collect($plan['lots'])->map(fn ($l) => $l['lot_no'].' × '.$fmt($l['qty']))->implode(', ').' (rencana ambil)'
                        : '—'),
            ];
        })->values()->all();
    }
}
