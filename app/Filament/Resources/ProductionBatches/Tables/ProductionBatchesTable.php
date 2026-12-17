<?php

namespace App\Filament\Resources\ProductionBatches\Tables;

use App\Filament\Support\BatchStage;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Services\Scm\ProductionBatchService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class ProductionBatchesTable
{
    public const STATUS_LABELS = [
        'diproses' => 'Diproses', 'selesai' => 'Selesai', 'dibatalkan' => 'Dibatalkan', 'dimusnahkan' => 'Dimusnahkan',
    ];

    public const KIND_LABELS = ['pesanan' => 'Pesanan', 'stok' => 'Produksi stok', 'dari_stok' => 'Dari stok'];

    public const KIND_COLORS = ['pesanan' => 'gray', 'stok' => 'info', 'dari_stok' => 'success'];

    public const STATUS_COLORS = [
        'diproses' => 'warning', 'selesai' => 'success', 'dibatalkan' => 'gray', 'dimusnahkan' => 'danger',
    ];

    /** Menu dokumen: Cetak (tab baru, siap print) atau Unduh (file). */
    private static function documentGroup(bool $print): ActionGroup
    {
        $make = fn (string $name, string $doc, string $label, array $schema = [], ?\Closure $params = null) => $print
            ? \App\Filament\Support\DocumentActions::print('print'.$name, $doc, $label, $params, $schema)
            : \App\Filament\Support\DocumentActions::download('download'.$name, $doc, $label, $params, $schema);

        return ActionGroup::make([
            $make('Spp', 'production_order', 'Surat Perintah Produksi'),
            $make('Labels', 'lot_labels', 'Label Lot (A4)', [
                TextInput::make('copies')->label('Jumlah label per bahan')->numeric()->integer()->minValue(1)->maxValue(48)->default(6)->required(),
            ], fn ($record, array $data) => ['copies' => $data['copies'] ?? null])
                ->icon(Heroicon::OutlinedQrCode)
                ->modalHeading('Label lot')
                ->modalDescription('Satu label per bahan hasil batch, lengkap dengan kode QR. Kertas A4 (2 kolom).')
                ->visible(fn ($record) => $record->status === 'selesai' && $record->kind !== 'dari_stok' && $record->items->isNotEmpty()),
        ])
            ->label($print ? 'Cetak' : 'Unduh')
            ->icon($print ? Heroicon::OutlinedPrinter : Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->button()
            ->outlined();
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['purchaseOrder.outlet', 'items', 'packingOrder', 'producedBy']))
            ->columns([
                TextColumn::make('batch_no')->label('No. Batch')->searchable(),
                TextColumn::make('kind')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::KIND_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => self::KIND_COLORS[$state] ?? 'gray'),
                TextColumn::make('purchaseOrder.po_no')->label('PO')->searchable()->placeholder('—'),
                TextColumn::make('purchaseOrder.outlet.name')->label('Outlet')->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => self::STATUS_COLORS[$state] ?? 'gray'),
                TextColumn::make('stage')
                    ->label('Posisi')
                    ->state(fn ($record) => BatchStage::of($record)[0])
                    ->badge()
                    ->color(fn ($record) => BatchStage::of($record)[1]),
                TextColumn::make('yield')
                    ->label('Hasil vs rencana')
                    ->state(fn ($record) => BatchStage::yieldPercent($record))
                    ->formatStateUsing(fn ($state) => $state === null ? '—' : $state.'%')
                    ->placeholder('—')
                    ->color(fn ($state) => $state !== null && $state < 95 ? 'danger' : null),
                TextColumn::make('duration')
                    ->label('Durasi')
                    ->state(fn ($record) => BatchStage::duration($record))
                    ->placeholder('—'),
                TextColumn::make('producedBy.name')->label('Diproses Oleh')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('started_at')->label('Mulai')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('finished_at')->label('Selesai')->dateTime('d M Y H:i')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('started_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(self::STATUS_LABELS),
                SelectFilter::make('kind')->label('Jenis')->options(self::KIND_LABELS),
                SelectFilter::make('outlet')
                    ->label('Outlet')
                    ->options(fn () => Outlet::orderBy('name')->pluck('name', 'id'))
                    ->query(fn (Builder $query, array $data) => $data['value']
                        ? $query->whereHas('purchaseOrder', fn ($q) => $q->where('outlet_id', $data['value']))
                        : $query),
                Filter::make('periode')
                    ->label('Periode')
                    ->schema([
                        DatePicker::make('dari')->label('Mulai dari'),
                        DatePicker::make('sampai')->label('Sampai'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['dari'] ?? null, fn ($q, $d) => $q->whereDate('started_at', '>=', $d))
                        ->when($data['sampai'] ?? null, fn ($q, $d) => $q->whereDate('started_at', '<=', $d)))
                    ->indicateUsing(function (array $data): array {
                        $out = [];
                        if ($data['dari'] ?? null) {
                            $out[] = 'Dari '.Carbon::parse($data['dari'])->format('d M Y');
                        }
                        if ($data['sampai'] ?? null) {
                            $out[] = 'Sampai '.Carbon::parse($data['sampai'])->format('d M Y');
                        }

                        return $out;
                    }),
            ])
            ->emptyStateIcon(Heroicon::OutlinedBuildingOffice2)
            ->emptyStateHeading('Belum ada batch produksi')
            ->emptyStateDescription('Mulai produksi dari menu Order Masuk.')
            ->recordActions([
                ViewAction::make(),
                self::finishAction(),
                self::cancelAction(),
                self::releaseAction(),
                self::documentGroup(true),
                self::documentGroup(false),
            ]);
    }

    /** Ada bahan yang jumlah hasilnya di bawah rencana (hanya batch pesanan). */
    private static function hasShortfall($record, Get $get): bool
    {
        return $record->kind === 'pesanan' && collect($get('items') ?? [])->contains(
            fn ($i) => (float) ($i['qty_dihasilkan'] ?? 0) < (float) ($i['plan_qty'] ?? 0) - 0.0001
        );
    }

    private static function finishAction(): Action
    {
        return Action::make('finish')
            ->label('Selesaikan')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn ($record) => $record->status === 'diproses')
            ->modalHeading('Selesaikan Produksi')
            ->modalDescription('Isi jumlah yang benar-benar dihasilkan (boleh beda dari rencana). Tanggal kedaluwarsa terisi otomatis dari masa simpan bahan, boleh diubah.')
            ->modalWidth('3xl')
            ->modalSubmitActionLabel('Selesaikan')
            ->modalCancelActionLabel('Batal')
            ->schema(fn ($record) => [
                Repeater::make('items')
                    ->label('Hasil Produksi')
                    ->live()
                    ->schema([
                        Hidden::make('ingredient_id'),
                        Hidden::make('track_expiry'),
                        Hidden::make('plan_qty'),
                        TextInput::make('ingredient_name')->label('Bahan')->disabled()->dehydrated(false),
                        TextInput::make('plan')->label('Rencana')->disabled()->dehydrated(false),
                        TextInput::make('qty_dihasilkan')->label('Qty Dihasilkan')->numeric()->minValue(0)->step(0.01)->required()->live(onBlur: true),
                        DatePicker::make('expiry_date')
                            ->label('Kedaluwarsa')
                            ->minDate(now()->startOfDay())
                            ->visible(fn (Get $get) => (bool) $get('track_expiry')),
                    ])
                    ->columns(4)
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->default(function () use ($record) {
                        $planned = app(ProductionBatchService::class)->plannedQuantities($record);
                        $ingredients = Ingredient::whereIn('id', array_keys($planned))->get()->keyBy('id');

                        return collect($planned)->map(function ($qty, $id) use ($ingredients) {
                            /** @var Ingredient $ing */
                            $ing = $ingredients[$id];

                            return [
                                'ingredient_id' => $id,
                                'track_expiry' => $ing->track_expiry,
                                'plan_qty' => $qty,
                                'ingredient_name' => $ing->name.' ('.$ing->unit.')',
                                'plan' => rtrim(rtrim(number_format($qty, 4, ',', '.'), '0'), ','),
                                'qty_dihasilkan' => $qty,
                                'expiry_date' => $ing->track_expiry && $ing->shelf_life_days
                                    ? now()->addDays($ing->shelf_life_days)->toDateString()
                                    : null,
                            ];
                        })->values()->all();
                    }),
                Select::make('shortfall_reason')
                    ->label('Alasan hasil di bawah rencana')
                    ->options(ProductionBatchService::SHORTFALL_REASONS)
                    ->native(false)
                    ->live()
                    ->visible(fn (Get $get) => self::hasShortfall($record, $get))
                    ->required(fn (Get $get) => self::hasShortfall($record, $get)),
                Textarea::make('shortfall_note')
                    ->label('Keterangan')
                    ->maxLength(255)
                    ->visible(fn (Get $get) => self::hasShortfall($record, $get))
                    ->required(fn (Get $get) => self::hasShortfall($record, $get) && $get('shortfall_reason') === 'lainnya'),
                Checkbox::make('create_backorder')
                    ->label('Buat PO susulan otomatis untuk kekurangannya (prioritas di Order Masuk)')
                    ->default(true)
                    ->visible(fn (Get $get) => self::hasShortfall($record, $get)),
            ])
            ->action(function (array $data, $record, ProductionBatchService $service) {
                try {
                    $service->finish($record, collect($data['items'])->map(fn ($item) => [
                        'ingredient_id' => $item['ingredient_id'],
                        'qty_dihasilkan' => $item['qty_dihasilkan'],
                        'expiry_date' => $item['expiry_date'] ?? null,
                    ])->all(), $data['shortfall_reason'] ?? null, (bool) ($data['create_backorder'] ?? true), $data['shortfall_note'] ?? null);
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Batch produksi selesai, stok gudang PT Produksi diperbarui.')->success()->send();
            });
    }

    /** Batch selesai pesanan/dari-stok yang belum dikemas: lepas cadangan dan kembalikan PO ke Order Masuk. */
    private static function releaseAction(): Action
    {
        return Action::make('release')
            ->label('Lepas Batch')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('warning')
            ->visible(fn ($record) => $record->status === 'selesai'
                && $record->kind !== 'stok'
                && (! $record->packingOrder || $record->packingOrder->status === 'menunggu'))
            ->modalHeading(fn ($record) => 'Lepas batch '.$record->batch_no)
            ->modalDescription('Dipakai bila hasil produksi hilang/rusak sebelum dikemas, atau PO berubah. Batch dibatalkan, PO kembali ke Order Masuk, dan cadangan stoknya dilepas. Sisa hasil di gudang tetap ada sebagai stok bebas. Paket yang masih menunggu dihapus.')
            ->modalSubmitActionLabel('Lepas Batch')
            ->modalCancelActionLabel('Kembali')
            ->schema([
                Select::make('reason')->label('Alasan')->options(ProductionBatchService::RELEASE_REASONS)->required()->native(false)->live(),
                Textarea::make('note')->label('Keterangan')->maxLength(255)
                    ->required(fn (Get $get) => $get('reason') === 'lainnya'),
            ])
            ->action(function (array $data, $record, ProductionBatchService $service) {
                try {
                    $service->release($record, Auth::user(), $data['reason'], $data['note'] ?? null);
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title("Batch {$record->batch_no} dilepas, PO kembali ke Order Masuk.")->success()->send();
            });
    }

    private static function cancelAction(): Action
    {
        return Action::make('cancel')
            ->label('Batalkan')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn ($record) => $record->status === 'diproses')
            ->modalHeading('Batalkan batch produksi')
            ->modalDescription('PO kembali ke Order Masuk dan bisa dimulai lagi. Stok gudang tidak berubah.')
            ->modalSubmitActionLabel('Batalkan Batch')
            ->modalCancelActionLabel('Kembali')
            ->schema([
                Select::make('reason')->label('Alasan')->options(ProductionBatchService::CANCEL_REASONS)->required()->native(false)->live(),
                Textarea::make('note')->label('Keterangan')->maxLength(255)
                    ->required(fn (Get $get) => $get('reason') === 'lainnya'),
            ])
            ->action(function (array $data, $record, ProductionBatchService $service) {
                try {
                    $service->cancel($record, Auth::user(), $data['reason'], $data['note'] ?? null);
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title("Batch {$record->batch_no} dibatalkan, PO kembali ke Order Masuk.")->success()->send();
            });
    }
}
