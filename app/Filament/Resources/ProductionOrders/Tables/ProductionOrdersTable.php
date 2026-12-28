<?php

namespace App\Filament\Resources\ProductionOrders\Tables;

use App\Filament\Support\Idr;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Services\Dsh\TaskInboxService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\WarehouseLotService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class ProductionOrdersTable
{
    public static function qty(float|string|null $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 4, ',', '.'), '0'), ',');
    }

    /** Subquery: jumlah batch dimusnahkan (>0 = PO produksi ulang). */
    private const REWORK_SUB = "(select count(*) from production_batches pb where pb.purchase_order_id = purchase_orders.id and pb.status = 'dimusnahkan')";

    /** Stok layak kemas (belum kedaluwarsa) cukup untuk seluruh isi PO. */
    public static function stockEnough(PurchaseOrder $po): bool
    {
        $companyId = Company::idForOperationalRole('produksi');
        $lots = app(WarehouseLotService::class);

        return $po->items->isNotEmpty() && $po->items->every(
            fn ($i) => $lots->usableQty($companyId, $i->ingredient_id) + 1e-9 >= (float) ($i->qty_disetujui ?? $i->qty_diminta)
        );
    }

    public static function configure(Table $table): Table
    {
        $slaHours = (int) config('tasks.sla_hours.po_produksi');

        return $table
            ->modifyQueryUsing(fn ($query) => $query->addSelect('purchase_orders.*')->selectRaw(self::REWORK_SUB.' as rework_count'))
            ->defaultSort(fn ($query) => $query->orderByRaw("(rework_count > 0 or purchase_orders.source in ('retur','susulan')) desc")->orderBy('purchase_orders.approved_at'))
            ->columns([
                TextColumn::make('po_no')->label('No. PO')->searchable()->weight('bold'),
                TextColumn::make('outlet.name')->label('Outlet')->searchable(),
                TextColumn::make('jenis')
                    ->label('Jenis')
                    ->badge()
                    ->state(fn (PurchaseOrder $record) => match (true) {
                        (int) $record->rework_count > 0 => 'Produksi ulang',
                        $record->source === 'retur' => 'Ganti retur',
                        $record->source === 'susulan' => 'Susulan',
                        default => 'Baru',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'Produksi ulang' => 'danger',
                        'Ganti retur', 'Susulan' => 'warning',
                        default => 'gray',
                    })
                    ->description(fn (PurchaseOrder $record) => match ($record->source) {
                        'retur' => 'Prioritas — penggantian barang rusak',
                        'susulan' => 'Prioritas — kekurangan dari '.($record->parentPo?->po_no ?? 'PO sebelumnya'),
                        default => null,
                    }),
                TextColumn::make('items_list')
                    ->label('Item dipesan')
                    ->state(fn (PurchaseOrder $record) => $record->items->map(
                        fn ($i) => $i->ingredient->name.' — '.self::qty($i->qty_disetujui ?? $i->qty_diminta).' '.$i->ingredient->unit
                    )->all())
                    ->listWithLineBreaks()
                    ->limitList(3)
                    ->expandableLimitedList(),
                TextColumn::make('nilai')
                    ->label('Nilai')
                    ->state(fn (PurchaseOrder $record) => $record->estimatedValue())
                    ->formatStateUsing(fn ($state) => Idr::format($state))
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('stok')
                    ->label('Stok gudang')
                    ->state(fn (PurchaseOrder $record) => self::stockEnough($record) ? 'Cukup' : 'Perlu produksi')
                    ->badge()
                    ->color(fn (string $state) => $state === 'Cukup' ? 'success' : 'gray')
                    ->description(fn (PurchaseOrder $record) => self::stockEnough($record) ? 'Bisa langsung dikemas' : null),
                TextColumn::make('waiting')
                    ->label('Menunggu')
                    ->state(fn (PurchaseOrder $record) => TaskInboxService::ageLabel($record->readySince()))
                    ->badge()
                    ->color(fn (PurchaseOrder $record) => $record->readySince()->diffInHours(now()) >= $slaHours ? 'danger' : 'gray')
                    ->description(fn (PurchaseOrder $record) => $record->readySince()->diffInHours(now()) >= $slaHours ? 'Lewat batas '.$slaHours.' jam' : null),
                TextColumn::make('approved_at')->label('Disetujui')->dateTime('d M Y H:i')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('outlet_id')->label('Outlet')->relationship('outlet', 'name'),
                SelectFilter::make('jenis')
                    ->label('Jenis')
                    ->options(['baru' => 'Baru', 'ulang' => 'Produksi ulang', 'retur' => 'Ganti retur', 'susulan' => 'Susulan'])
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'ulang' => $query->whereRaw(self::REWORK_SUB.' > 0'),
                        'retur' => $query->where('purchase_orders.source', 'retur'),
                        'susulan' => $query->where('purchase_orders.source', 'susulan'),
                        'baru' => $query->whereRaw(self::REWORK_SUB.' = 0')->whereNotIn('purchase_orders.source', ['retur', 'susulan']),
                        default => $query,
                    }),
            ])
            ->recordActions([
                Action::make('fromStock')
                    ->label('Penuhi dari Stok')
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->color('success')
                    ->visible(fn (PurchaseOrder $record) => self::stockEnough($record))
                    ->requiresConfirmation()
                    ->modalHeading(fn (PurchaseOrder $record) => 'Penuhi '.$record->po_no.' dari stok gudang?')
                    ->modalDescription('Stok layak kemas sudah cukup, jadi tidak perlu memproduksi lagi. Pesanan langsung siap dikemas (stok keluar saat dikemas, lot terdekat kedaluwarsa dulu).')
                    ->modalSubmitActionLabel('Ya, Penuhi dari Stok')
                    ->action(function (PurchaseOrder $record, ProductionBatchService $service) {
                        try {
                            $batch = $service->fulfillFromStock($record, Auth::user());
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title("{$record->po_no} dipenuhi dari stok ({$batch->batch_no}), siap dikemas.")->success()->send();
                    }),
                Action::make('start')
                    ->label('Mulai Produksi')
                    ->icon(Heroicon::OutlinedPlay)
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading(fn (PurchaseOrder $record) => 'Mulai produksi '.$record->po_no.'?')
                    ->modalDescription(fn (PurchaseOrder $record) => 'Batch baru dibuat untuk '.$record->outlet->name.'. Hasil produksi dicatat saat batch diselesaikan.')
                    ->modalSubmitActionLabel('Mulai')
                    ->action(function (PurchaseOrder $record, ProductionBatchService $service) {
                        try {
                            $batch = $service->start($record, Auth::user());
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title("Batch {$batch->batch_no} dimulai.")->success()->send();
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('startSelected')
                    ->label('Mulai produksi terpilih')
                    ->icon(Heroicon::OutlinedPlay)
                    ->requiresConfirmation()
                    ->modalDescription('Satu batch dibuat untuk setiap PO yang dipilih.')
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records, ProductionBatchService $service) {
                        $ok = 0;
                        $failed = [];

                        foreach ($records as $po) {
                            try {
                                $service->start($po, Auth::user());
                                $ok++;
                            } catch (RuntimeException $e) {
                                $failed[] = $po->po_no;
                            }
                        }

                        Notification::make()
                            ->title("{$ok} batch dimulai".($failed ? ', gagal: '.implode(', ', $failed) : '.'))
                            ->color($failed ? 'warning' : 'success')
                            ->send();
                    }),
            ])
            ->emptyStateIcon(Heroicon::OutlinedInboxArrowDown)
            ->emptyStateHeading('Tidak ada order masuk')
            ->emptyStateDescription('PO yang disetujui SPV Regional atau perlu diproduksi ulang akan muncul di sini.');
    }
}
