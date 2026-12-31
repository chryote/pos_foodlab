<?php

namespace App\Filament\Resources\PackingOrders\Tables;

use App\Filament\Resources\PackingOrders\PackingOrderResource;
use App\Filament\Support\DocumentActions;
use App\Filament\Support\FileUploadCopy;
use App\Services\DocumentService;
use App\Services\Dsh\TaskInboxService;
use App\Services\Scm\PackingOrderService;
use App\Support\PackingStatus;
use App\Support\QcChecklist;
use App\Support\QcPhotos;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class PackingOrdersTable
{
    public const STATUS_LABELS = PackingStatus::LABELS;

    public const STATUS_COLORS = PackingStatus::COLORS;

    /** Menu dokumen: Cetak (tab baru, siap print) atau Unduh (file) — dokumen sama, hak akses sama. */
    private static function documentGroup(bool $print): ActionGroup
    {
        $make = fn (string $name, string $doc, string $label, array $schema = [], ?\Closure $params = null) => $print
            ? DocumentActions::print('print'.$name, $doc, $label, $params, $schema)
            : DocumentActions::download('download'.$name, $doc, $label, $params, $schema);

        $boxes = [TextInput::make('boxes')->label('Jumlah dus')->numeric()->integer()->minValue(1)->maxValue(30)->default(fn ($record) => $record->box_count ?? 1)->required()];

        return ActionGroup::make([
            $make('PickList', 'pick_list', 'Daftar Ambil (lot FEFO)')
                ->visible(fn ($record) => $record->status === 'menunggu'),
            $make('Labels', 'package_labels', 'Label Paket (kotak luar)', $boxes, fn ($record, array $data) => ['boxes' => $data['boxes'] ?? null])
                ->icon(Heroicon::OutlinedQrCode)
                ->modalHeading('Label kotak luar')
                ->modalDescription('Satu label per dus: outlet tujuan, no. PO, nomor dus, catatan serah terima, dan kode QR. Kertas A4 (2 kolom).')
                ->visible(fn ($record) => $record->items_exists ?? $record->items()->exists()),
            $make('PackingList', 'packing_list', 'Packing List')
                ->visible(fn ($record) => $record->items_exists ?? $record->items()->exists()),
            $make('Destruction', 'packing_destruction', 'Berita Acara Pemusnahan')
                ->visible(fn ($record) => $record->status === 'dimusnahkan'),
        ])
            ->label($print ? 'Cetak' : 'Unduh')
            ->tooltip($print ? 'Cetak dokumen (buka di tab baru)' : 'Unduh dokumen (file PDF)')
            ->icon($print ? Heroicon::OutlinedPrinter : Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->iconButton();
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['productionBatch.purchaseOrder.outlet', 'packedBy', 'shipment.shippedBy'])->withExists('items'))
            ->columns([
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => self::STATUS_COLORS[$state] ?? 'gray')
                    ->description(function ($record) {
                        if ($record->shipment) {
                            return 'diambil '.$record->shipment->shipped_at?->format('d M Y H:i').' oleh '.($record->shipment->shippedBy?->name ?? '—')
                                .($record->shipment->vendor_logistik ? ' ('.$record->shipment->vendor_logistik.')' : '');
                        }

                        $since = $record->waitingSince();

                        if (! $since) {
                            return null;
                        }

                        return ($record->isOverdue() ? '⚠ lewat batas '.$record->slaHours().' jam · ' : 'menunggu ')
                            .TaskInboxService::ageLabel($since);
                    }),
                TextColumn::make('productionBatch.batch_no')
                    ->label('No. Batch')
                    // Satu kotak cari untuk no. batch, no. PO, dan nama outlet.
                    ->searchable(query: fn ($query, string $search) => $query->whereHas('productionBatch', fn ($batch) => $batch
                        ->where('batch_no', 'like', "%{$search}%")
                        ->orWhereHas('purchaseOrder', fn ($po) => $po
                            ->where('po_no', 'like', "%{$search}%")
                            ->orWhereHas('outlet', fn ($outlet) => $outlet->where('name', 'like', "%{$search}%")))))
                    ->weight('semibold')
                    ->description(fn ($record) => collect([
                        $record->productionBatch->purchaseOrder?->outlet?->name,
                        $record->productionBatch->purchaseOrder?->po_no,
                    ])->filter()->implode(' · ')),
                TextColumn::make('packedBy.name')
                    ->label('Dikemas Oleh')
                    ->state(fn ($record) => $record->packed_at ? $record->packedBy?->name : null)
                    ->placeholder('—')
                    ->visibleFrom('xl'),
                TextColumn::make('shortfall_reason')
                    ->label('Kemas kurang')
                    ->formatStateUsing(fn ($state) => PackingOrderService::SHORTFALL_REASONS[$state] ?? $state)
                    ->badge()
                    ->color('warning')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('qc_fail_reason')
                    ->label('Alasan QC gagal')
                    ->formatStateUsing(fn ($state) => PackingOrderService::QC_FAIL_REASONS[$state] ?? $state)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('repack_count')
                    ->label('Kemas ulang')
                    ->suffix('×')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('packed_at')
                    ->label('Dikemas')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—')
                    ->visibleFrom('lg'),
            ])
            // Yang butuh tindakan di atas (QC gagal → menunggu QC → menunggu dikemas → siap diserahkan), terlama dulu;
            // sisanya (sudah diserahkan / dimusnahkan) menyusul, terbaru dulu.
            ->defaultSort(fn ($query) => $query
                ->orderByRaw("case packing_orders.status when 'qc_gagal' then 1 when 'dikemas' then 2 when 'menunggu' then 3 when 'qc_lolos' then 4 else 5 end")
                ->orderByRaw("case when packing_orders.status in ('qc_gagal','dikemas','menunggu','qc_lolos') then packing_orders.id end asc")
                ->orderByDesc('packing_orders.id'))
            ->recordUrl(fn ($record) => PackingOrderResource::getUrl('view', ['record' => $record]))
            // Antrean kerja: setiap kunjungan mulai tanpa filter tersimpan (filter dari kartu dasbor tidak 'menempel' ke kunjungan berikutnya).
            ->persistFiltersInSession(false)
            ->filters([
                SelectFilter::make('status')->options(self::STATUS_LABELS),
                Filter::make('menunggu_diambil')
                    ->label('Menunggu diambil Pengiriman')
                    ->toggle()
                    ->query(fn ($query) => $query->where('packing_orders.status', 'qc_lolos')->whereDoesntHave('shipment')),
                Filter::make('diserahkan_7_hari')
                    ->label('Diserahkan 7 hari terakhir')
                    ->toggle()
                    ->query(fn ($query) => $query->whereHas('shipment', fn ($s) => $s->where('shipped_at', '>=', now()->subDays(7)))),
                Filter::make('sudah_diambil')
                    ->label('Sudah diambil Pengiriman')
                    ->toggle()
                    ->query(fn ($query) => $query->whereHas('shipment')),
                Filter::make('perlu_tindakan')
                    ->label('Perlu tindakan saya')
                    ->toggle()
                    ->query(fn ($query) => $query->whereIn('packing_orders.status', PackingStatus::ACTIONABLE)),
            ])
            ->emptyStateIcon(Heroicon::OutlinedArchiveBox)
            ->emptyStateHeading('Belum ada paket')
            ->emptyStateDescription('Paket muncul otomatis begitu batch produksi selesai — tidak perlu memulai manual.')
            ->recordActions([
                ViewAction::make()->iconButton(),
                self::documentGroup(true),
                self::documentGroup(false),
                Action::make('pack')
                    ->label('Catat Hasil Kemas')
                    ->icon(Heroicon::OutlinedArchiveBoxArrowDown)
                    ->color('primary')
                    ->visible(fn ($record) => $record->status === 'menunggu')
                    ->modalHeading('Catat Hasil Kemas')
                    ->modalDescription('Isi jumlah bahan yang benar-benar dikemas. Tidak boleh melebihi hasil produksi batch maupun jumlah pesanan. Bila ada yang dikemas kurang dari hasil produksi, pilih alasannya — sisa barang tetap di gudang dan PO susulan dibuat otomatis.')
                    ->modalWidth('4xl')
                    ->modalSubmitActionLabel('Simpan')
                    ->modalCancelActionLabel('Batal')
                    ->schema(fn ($record) => [
                        Repeater::make('items')
                            ->label('Item Dikemas')
                            ->live()
                            ->schema([
                                Hidden::make('ingredient_id'),
                                Hidden::make('produced'),
                                Hidden::make('max_qty'),
                                TextInput::make('ingredient_name')
                                    ->label('Bahan')
                                    ->disabled()
                                    ->dehydrated(false),
                                TextInput::make('plan')
                                    ->label('Dipesan / hasil batch')
                                    ->disabled()
                                    ->dehydrated(false),
                                TextInput::make('qty_dikemas')
                                    ->label('Qty Dikemas')
                                    ->numeric()
                                    ->minValue(0)
                                    ->maxValue(fn (Get $get) => (float) $get('max_qty'))
                                    ->step(0.01)
                                    ->required()
                                    ->live(onBlur: true),
                            ])
                            ->columns(3)
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable(false)
                            ->default(fn () => self::packRows($record)),
                        Select::make('shortfall_reason')
                            ->label('Alasan dikemas kurang dari hasil produksi')
                            ->options(PackingOrderService::SHORTFALL_REASONS)
                            ->native(false)
                            ->live()
                            ->visible(fn (Get $get) => self::hasShortfall($get))
                            ->required(fn (Get $get) => self::hasShortfall($get)),
                        Textarea::make('shortfall_note')
                            ->label('Keterangan')
                            ->maxLength(255)
                            ->visible(fn (Get $get) => self::hasShortfall($get))
                            ->required(fn (Get $get) => self::hasShortfall($get) && $get('shortfall_reason') === 'lainnya'),
                        Checkbox::make('create_backorder')
                            ->label('Buat PO susulan otomatis untuk kekurangannya (prioritas di Order Masuk)')
                            ->default(true)
                            ->visible(fn (Get $get) => self::hasShortfall($get)),
                    ])
                    ->action(function (array $data, $record, PackingOrderService $service) {
                        try {
                            $service->pack($record, collect($data['items'])->map(fn ($item) => [
                                'ingredient_id' => $item['ingredient_id'],
                                'qty_dikemas' => $item['qty_dikemas'],
                            ])->all(), Auth::user(), $data['shortfall_reason'] ?? null, (bool) ($data['create_backorder'] ?? true), $data['shortfall_note'] ?? null);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Item hasil kemas tercatat, siap QC.')->success()->send();
                    }),
                Action::make('qcPass')
                    ->label('QC Lolos')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn ($record) => $record->status === 'dikemas')
                    ->modalHeading(fn ($record) => 'QC lolos — '.$record->productionBatch->batch_no)
                    ->modalDescription('Periksa paket, centang SEMUA poin, dan lampirkan foto paket sebelum disegel. PO ditandai siap dikirim ke PT Pengiriman. Bukti ini dipakai bila nanti ada selisih penerimaan di outlet.')
                    ->modalWidth('2xl')
                    ->modalSubmitActionLabel('Ya, Lolos')
                    ->modalCancelActionLabel('Batal')
                    ->schema([
                        CheckboxList::make('checklist')
                            ->label('Daftar periksa QC')
                            ->options(QcChecklist::items())
                            ->required()
                            ->live()
                            ->minItems(count(QcChecklist::items()))
                            ->validationMessages(['min' => 'Semua poin daftar periksa harus dicentang.']),
                        FileUpload::make('photos')
                            ->label('Foto paket (wajib, maksimal '.config('qc.max_photos').' lembar)')
                            ->placeholder(FileUploadCopy::placeholder('foto paket'))
                            ->image()
                            ->multiple()
                            ->minFiles(1)
                            ->maxFiles((int) config('qc.max_photos'))
                            ->maxSize(5120)
                            ->disk(QcPhotos::DISK)
                            ->directory(QcPhotos::DIRECTORY)
                            ->visibility('private')
                            ->imageResizeMode('contain')
                            ->imageResizeTargetWidth((string) QcPhotos::MAX_SIDE)
                            ->imageResizeTargetHeight((string) QcPhotos::MAX_SIDE)
                            ->imageResizeUpscale(false)
                            ->required(),
                        TextInput::make('box_count')->label('Jumlah kardus')->live(onBlur: true)->numeric()->integer()->minValue(1)->maxValue(PackingOrderService::MAX_BOXES)->default(fn ($record) => $record->box_count ?? 1)->required(),
                        Textarea::make('note')->label('Catatan QC (opsional)')->maxLength(255)->rows(2),
                        Textarea::make('handover_note')
                            ->label('Catatan serah terima untuk PT Pengiriman (opsional)')
                            ->placeholder('mis. mudah pecah, simpan dingin, 3 kardus')
                            ->maxLength(255)
                            ->rows(2),
                    ])
                    ->action(function (array $data, $record, PackingOrderService $service, DocumentService $documents) {
                        $docs = $documents->registerManyExisting(
                            array_values($data['photos'] ?? []),
                            disk: QcPhotos::DISK,
                            visibility: 'private',
                            documentable: $record,
                            uploadedBy: Auth::user(),
                            collection: QcPhotos::DIRECTORY,
                            compressImage: true,
                        );
                        $photos = $docs->pluck('path')->all();

                        try {
                            $service->qc($record, Auth::user(), true, $data['note'] ?? null, null, $photos, array_values($data['checklist'] ?? []), $data['handover_note'] ?? null, (int) $data['box_count']);
                        } catch (RuntimeException $e) {
                            $documents->delete($docs);   // ditolak: jangan sisakan foto yatim
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title("QC {$record->productionBatch->batch_no}: lolos, PO ditandai siap dikirim.")->success()->send();
                    }),
                Action::make('qcFail')
                    ->label('QC Gagal')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn ($record) => $record->status === 'dikemas')
                    ->modalHeading(fn ($record) => 'QC gagal — karantina '.$record->productionBatch->batch_no)
                    ->modalDescription('Pilih alasan dan lampirkan foto kerusakan / kesalahan sebagai bukti. Setelah itu SPV Packing memutuskan: kemas ulang atau musnahkan dan produksi ulang.')
                    ->modalWidth('2xl')
                    ->modalSubmitActionLabel('Ya, Gagal')
                    ->modalCancelActionLabel('Batal')
                    ->schema([
                        Select::make('reason')->label('Alasan')->options(PackingOrderService::QC_FAIL_REASONS)->required()->native(false)->live(),
                        FileUpload::make('photos')
                            ->label('Foto bukti (wajib, maksimal '.config('qc.max_photos').' lembar)')
                            ->placeholder(FileUploadCopy::placeholder('foto bukti'))
                            ->image()
                            ->multiple()
                            ->minFiles(1)
                            ->maxFiles((int) config('qc.max_photos'))
                            ->maxSize(5120)
                            ->disk(QcPhotos::DISK)
                            ->directory(QcPhotos::DIRECTORY)
                            ->visibility('private')
                            ->imageResizeMode('contain')
                            ->imageResizeTargetWidth((string) QcPhotos::MAX_SIDE)
                            ->imageResizeTargetHeight((string) QcPhotos::MAX_SIDE)
                            ->imageResizeUpscale(false)
                            ->required(),
                        Textarea::make('note')->label('Catatan')->maxLength(500)
                            ->required(fn (Get $get) => $get('reason') === 'lainnya'),
                    ])
                    ->action(function (array $data, $record, PackingOrderService $service, DocumentService $documents) {
                        $docs = $documents->registerManyExisting(
                            array_values($data['photos'] ?? []),
                            disk: QcPhotos::DISK,
                            visibility: 'private',
                            documentable: $record,
                            uploadedBy: Auth::user(),
                            collection: QcPhotos::DIRECTORY,
                            compressImage: true,
                        );
                        $photos = $docs->pluck('path')->all();

                        try {
                            $service->qc($record, Auth::user(), false, $data['note'] ?? null, $data['reason'], $photos);
                        } catch (RuntimeException $e) {
                            $documents->delete($docs);
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title("QC {$record->productionBatch->batch_no}: gagal, paket di karantina.")->success()->send();
                    }),
                Action::make('addEvidence')
                    ->label('Tambah Bukti')
                    ->icon(Heroicon::OutlinedPhoto)
                    ->color('gray')
                    ->visible(fn ($record) => $record->status === 'qc_lolos' && ! $record->shipment)
                    ->modalHeading(fn ($record) => 'Tambah foto / catatan koreksi — '.$record->productionBatch->batch_no)
                    ->modalDescription('Hanya menambah: bukti QC yang sudah ada tidak dihapus atau diganti. Setiap tambahan tercatat waktu dan pelakunya. Bisa dipakai selama paket belum diambil PT Pengiriman.')
                    ->modalSubmitActionLabel('Simpan Tambahan')
                    ->modalCancelActionLabel('Batal')
                    ->schema([
                        FileUpload::make('photos')
                            ->label('Foto tambahan (opsional, maksimal '.config('qc.max_photos').' lembar)')
                            ->placeholder(FileUploadCopy::placeholder('foto tambahan'))
                            ->image()
                            ->multiple()
                            ->maxFiles((int) config('qc.max_photos'))
                            ->maxSize(5120)
                            ->disk(QcPhotos::DISK)
                            ->directory(QcPhotos::DIRECTORY)
                            ->visibility('private')
                            ->imageResizeMode('contain')
                            ->imageResizeTargetWidth((string) QcPhotos::MAX_SIDE)
                            ->imageResizeTargetHeight((string) QcPhotos::MAX_SIDE)
                            ->imageResizeUpscale(false),
                        Textarea::make('note')->label('Catatan koreksi')->maxLength(500)->rows(3),
                    ])
                    ->action(function (array $data, $record, PackingOrderService $service, DocumentService $documents) {
                        $docs = $documents->registerManyExisting(
                            array_values($data['photos'] ?? []),
                            disk: QcPhotos::DISK,
                            visibility: 'private',
                            documentable: $record,
                            uploadedBy: Auth::user(),
                            collection: QcPhotos::DIRECTORY,
                            compressImage: true,
                        );
                        $photos = $docs->pluck('path')->all();

                        try {
                            $service->addEvidence($record, Auth::user(), $photos, $data['note'] ?? null);
                        } catch (RuntimeException $e) {
                            $documents->delete($docs);
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title("{$record->productionBatch->batch_no}: bukti tambahan disimpan.")->success()->send();
                    }),
                Action::make('recall')
                    ->label('Tarik ke QC')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('warning')
                    ->visible(fn ($record) => $record->status === 'qc_lolos')
                    ->modalHeading(fn ($record) => 'Tarik kembali ke QC — '.$record->productionBatch->batch_no)
                    ->modalDescription('Hanya bisa selama paket belum diambil PT Pengiriman. Paket kembali ke antrean QC (stok tidak berubah), PO tidak lagi tampil siap kirim, dan hasil QC lolos sebelumnya dibatalkan.')
                    ->modalSubmitActionLabel('Tarik ke QC')
                    ->modalCancelActionLabel('Batal')
                    ->schema([
                        Select::make('reason')->label('Alasan')->options(PackingOrderService::RECALL_REASONS)->required()->native(false)->live(),
                        Textarea::make('note')->label('Catatan')->maxLength(255)
                            ->required(fn (Get $get) => $get('reason') === 'lainnya'),
                    ])
                    ->action(function (array $data, $record, PackingOrderService $service) {
                        try {
                            $service->recall($record, Auth::user(), $data['reason'], $data['note'] ?? null);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title("{$record->productionBatch->batch_no}: ditarik kembali ke antrean QC.")->success()->send();
                    }),
                Action::make('repack')
                    ->label('Kemas Ulang')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('warning')
                    ->visible(fn ($record) => $record->status === 'qc_gagal' && $record->repack_count < PackingOrderService::MAX_REPACK)
                    ->modalHeading('Kemas ulang paket')
                    ->modalDescription(fn ($record) => 'Paket kembali ke antrean QC tanpa memotong stok lagi. Kemas ulang ke-'.($record->repack_count + 1).' dari maksimal '.PackingOrderService::MAX_REPACK.'.')
                    ->modalSubmitActionLabel('Kemas Ulang')
                    ->modalCancelActionLabel('Batal')
                    ->schema([
                        Textarea::make('note')->label('Tindakan perbaikan (opsional)')->maxLength(255),
                    ])
                    ->action(function (array $data, $record, PackingOrderService $service) {
                        try {
                            $service->repack($record, Auth::user(), $data['note'] ?? null);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Paket dikemas ulang, menunggu QC.')->success()->send();
                    }),
                Action::make('destroy')
                    ->label('Musnahkan')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->visible(fn ($record) => $record->status === 'qc_gagal')
                    ->modalHeading('Musnahkan paket dan produksi ulang')
                    ->modalDescription(fn ($record) => 'Batch dinyatakan dimusnahkan dan PO '.($record->productionBatch->purchaseOrder?->po_no ?? '').' kembali ke Order Masuk SPV Produksi sebagai produksi ulang (tanpa persetujuan ulang).'.($record->repack_count >= PackingOrderService::MAX_REPACK ? ' Paket sudah dikemas ulang '.PackingOrderService::MAX_REPACK.'×, jadi wajib dimusnahkan.' : ''))
                    ->modalSubmitActionLabel('Musnahkan')
                    ->modalCancelActionLabel('Batal')
                    ->schema([
                        Textarea::make('note')->label('Keterangan pemusnahan')->required()->maxLength(255),
                    ])
                    ->action(function (array $data, $record, PackingOrderService $service) {
                        try {
                            $service->destroy($record, Auth::user(), $data['note']);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Paket dimusnahkan, PO kembali ke Order Masuk untuk produksi ulang.')->success()->send();
                    }),
            ], position: RecordActionsPosition::BeforeCells);
    }

    /** Baris awal form kemas: hasil batch per bahan, batas atas = min(hasil batch, pesanan PO). */
    public static function packRows($record): array
    {
        $batch = $record->productionBatch->load('items.ingredient');
        $ordered = $batch->purchaseOrder?->items->mapWithKeys(fn ($i) => [$i->ingredient_id => (float) ($i->qty_disetujui ?? $i->qty_diminta)]);

        return $batch->items->groupBy('ingredient_id')->map(function ($rows) use ($ordered) {
            $first = $rows->first();
            $produced = (float) $rows->sum('qty_dihasilkan');
            $max = $ordered && $ordered->has($first->ingredient_id) ? min($produced, $ordered[$first->ingredient_id]) : $produced;
            $unit = $first->ingredient->unit;
            $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');

            return [
                'ingredient_id' => $first->ingredient_id,
                'produced' => $produced,
                'max_qty' => $max,
                'ingredient_name' => $first->ingredient->name.' ('.$unit.')',
                'plan' => ($ordered && $ordered->has($first->ingredient_id) ? $fmt($ordered[$first->ingredient_id]) : '—').' / '.$fmt($produced),
                'qty_dikemas' => $max,
            ];
        })->values()->all();
    }

    /** Ada bahan yang jumlah kemasnya di bawah hasil produksi batch. */
    private static function hasShortfall(Get $get): bool
    {
        return collect($get('items') ?? [])->contains(
            fn ($i) => (float) ($i['qty_dikemas'] ?? 0) < (float) ($i['produced'] ?? 0) - 0.0001
        );
    }
}
