<?php

namespace App\Filament\Resources\Shipments;

use App\Filament\Support\DocumentActions;
use App\Filament\Support\FileUploadCopy;
use App\Models\PackingOrder;
use App\Services\DocumentService;
use App\Services\Scm\ShipmentService;
use App\Support\QcPhotos;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/** Aksi SPV Pengiriman yang dipakai bersama di daftar, detail, dan header halaman Pengiriman. */
class ShipmentActions
{
    private const OTHER = '__lainnya';

    /** Paket yang bisa diambil sekarang: lolos QC dan belum punya pengiriman (terlama dulu). */
    public static function readyPackages()
    {
        return PackingOrder::where('status', 'qc_lolos')->whereDoesntHave('shipment')
            ->with('productionBatch.purchaseOrder.outlet')
            ->orderBy('qc_passed_at')->get();
    }

    private static function packageLabel(PackingOrder $p): string
    {
        $note = $p->handover_note ? " — ⚠ {$p->handover_note}" : '';

        return "{$p->productionBatch->batch_no} — {$p->productionBatch->purchaseOrder?->outlet?->name} — ".($p->box_count ? "{$p->box_count} kardus" : 'kardus ?').$note;
    }

    private static function photoField(string $label, string $documentType, bool $required = false): FileUpload
    {
        return FileUpload::make('photos')
            ->label($label)
            ->placeholder(FileUploadCopy::placeholder($documentType))
            ->image()
            ->multiple()
            ->maxFiles((int) config('qc.max_photos'))
            ->maxSize(5120)
            ->disk(QcPhotos::DISK)
            ->directory('shipments')
            ->visibility('private')
            ->imageResizeMode('contain')
            ->imageResizeTargetWidth((string) QcPhotos::MAX_SIDE)
            ->imageResizeTargetHeight((string) QcPhotos::MAX_SIDE)
            ->imageResizeUpscale(false)
            ->required($required);
    }

    /** Mulai Pengiriman: pilih satu atau beberapa paket, satu ekspedisi, kardus dicocokkan secara fisik. */
    public static function start(): Action
    {
        return Action::make('start')
            ->label('Mulai Pengiriman')
            ->icon(Heroicon::OutlinedTruck)
            ->modalHeading('Mulai Pengiriman')
            ->modalDescription('Pilih paket yang diambil dari Packing (boleh beberapa sekaligus untuk satu ekspedisi). Cocokkan jumlah kardus fisik dengan yang tertulis. Bila tidak cocok atau kemasan bermasalah, gunakan "Tolak Paket".')
            ->modalWidth('2xl')
            ->modalSubmitActionLabel('Mulai Kirim')
            ->modalCancelActionLabel('Batal')
            ->visible(fn () => true)
            ->schema([
                CheckboxList::make('packages')
                    ->label('Paket yang diambil')
                    ->options(fn () => self::readyPackages()->mapWithKeys(fn ($p) => [$p->id => self::packageLabel($p)])->all())
                    ->required()
                    ->minItems(1)
                    ->bulkToggleable()
                    ->noSearchResultsMessage('Tidak ada paket siap kirim.')
                    ->validationMessages(['required' => 'Pilih minimal satu paket.', 'min' => 'Pilih minimal satu paket.']),
                Select::make('vendor')
                    ->label('Ekspedisi')
                    ->options(fn () => collect(config('shipping.vendors'))->mapWithKeys(fn ($v) => [$v => $v])->put(self::OTHER, 'Lainnya (ketik sendiri)')->all())
                    ->native(false)
                    ->live()
                    ->required(),
                TextInput::make('vendor_other')
                    ->label('Nama ekspedisi')
                    ->maxLength(150)
                    ->visible(fn (Get $get) => $get('vendor') === self::OTHER)
                    ->required(fn (Get $get) => $get('vendor') === self::OTHER),
                TextInput::make('tracking_no')
                    ->label('No. resi / nomor kendaraan (opsional)')
                    ->maxLength(100),
                Toggle::make('boxes_checked')
                    ->label('Jumlah kardus fisik sudah saya cocokkan dengan tulisan di atas')
                    ->accepted()
                    ->validationMessages(['accepted' => 'Cocokkan jumlah kardus fisik dulu.']),
            ])
            ->action(function (array $data, ShipmentService $service) {
                $vendor = $data['vendor'] === self::OTHER ? ($data['vendor_other'] ?? null) : $data['vendor'];
                $result = $service->dispatchMany(array_map('intval', $data['packages']), Auth::user(), $vendor, $data['tracking_no'] ?? null);
                $ok = count($result['shipments']);

                if ($ok > 0) {
                    Notification::make()->title($ok === 1 ? 'Pengiriman dimulai.' : "{$ok} pengiriman dimulai.")->success()->send();
                }

                foreach ($result['failed'] as $message) {
                    Notification::make()->title($message)->danger()->send();
                }
            });
    }

    /** Tolak Paket saat serah terima: paket kembali ke antrean QC Packing. */
    public static function reject(): Action
    {
        return Action::make('rejectPackage')
            ->label('Tolak Paket')
            ->icon(Heroicon::OutlinedHandRaised)
            ->color('danger')
            ->outlined()
            ->modalHeading('Tolak paket saat serah terima')
            ->modalDescription('Paket dikembalikan ke antrean QC PT Packing dengan alasan di bawah; PO tidak lagi tampil siap kirim sampai Packing memperbaikinya dan QC ulang.')
            ->modalSubmitActionLabel('Tolak & Kembalikan ke Packing')
            ->modalCancelActionLabel('Batal')
            ->schema([
                Select::make('package')
                    ->label('Paket')
                    ->options(fn () => self::readyPackages()->mapWithKeys(fn ($p) => [$p->id => self::packageLabel($p)])->all())
                    ->searchable()
                    ->native(false)
                    ->required(),
                Select::make('reason')->label('Alasan')->options(ShipmentService::REJECT_REASONS)->native(false)->live()->required(),
                Textarea::make('note')->label('Catatan')->rows(2)->maxLength(255)
                    ->required(fn (Get $get) => $get('reason') === 'lainnya'),
            ])
            ->action(function (array $data, ShipmentService $service) {
                try {
                    $service->reject(PackingOrder::findOrFail($data['package']), Auth::user(), $data['reason'], $data['note'] ?? null);
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Paket dikembalikan ke Packing untuk diperbaiki.')->success()->send();
            });
    }

    /** Konfirmasi Tiba: catatan penerima + foto bukti (opsional). */
    public static function deliver(): Action
    {
        return Action::make('deliver')
            ->label('Konfirmasi Tiba')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn ($record) => $record->status === 'dalam_perjalanan')
            ->modalHeading(fn ($record) => 'Konfirmasi tiba — '.($record->outlet?->name ?? 'outlet'))
            ->modalDescription('Menandai pengiriman sudah sampai di outlet. PO berstatus "Tiba di outlet" sampai kasir mengonfirmasi penerimaan. Catatan dan foto bukti tiba boleh dikosongkan.')
            ->modalSubmitActionLabel('Ya, Sudah Sampai')
            ->modalCancelActionLabel('Batal')
            ->schema([
                TextInput::make('note')->label('Diterima oleh / catatan (opsional)')->maxLength(255),
                self::photoField('Foto bukti tiba (opsional)', 'foto bukti tiba'),
            ])
            ->action(function (array $data, $record, ShipmentService $service, DocumentService $documents) {
                $docs = $documents->registerManyExisting(
                    array_values($data['photos'] ?? []),
                    disk: QcPhotos::DISK,
                    visibility: 'private',
                    documentable: $record,
                    uploadedBy: Auth::user(),
                    collection: 'shipments',
                    compressImage: true,
                );
                $photos = $docs->pluck('path')->all();

                try {
                    $service->markDelivered($record, Auth::user(), $data['note'] ?? null, $photos);
                } catch (RuntimeException $e) {
                    $documents->delete($docs);
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Pengiriman tiba di outlet — menunggu konfirmasi penerimaan kasir.')->success()->send();
            });
    }

    /** Lapor Kendala: rusak (foto wajib), hilang, tertunda, ditolak outlet, lainnya. */
    public static function incident(): Action
    {
        return Action::make('incident')
            ->label('Lapor Kendala')
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->color('warning')
            ->visible(fn ($record) => $record->status === 'dalam_perjalanan' || ($record->status === 'terkirim' && ! ($record->delivery_invoice_exists ?? $record->deliveryInvoice)))
            ->modalHeading(fn ($record) => 'Lapor kendala — '.($record->packingOrder?->productionBatch?->batch_no))
            ->modalDescription('Dicatat permanen (hanya menambah) dan terlihat oleh Admin Pusat saat memvalidasi penerimaan. Foto wajib untuk paket rusak.')
            ->modalSubmitActionLabel('Simpan Laporan')
            ->modalCancelActionLabel('Batal')
            ->schema([
                Select::make('type')->label('Jenis kendala')->options(ShipmentService::INCIDENT_TYPES)->native(false)->live()->required(),
                Textarea::make('note')->label('Keterangan')->rows(3)->maxLength(500)->required(),
                self::photoField('Foto bukti (maksimal '.config('qc.max_photos').', wajib untuk paket rusak)', 'foto bukti')
                    ->required(fn (Get $get) => $get('type') === 'rusak'),
            ])
            ->action(function (array $data, $record, ShipmentService $service, DocumentService $documents) {
                $docs = $documents->registerManyExisting(
                    array_values($data['photos'] ?? []),
                    disk: QcPhotos::DISK,
                    visibility: 'private',
                    uploadedBy: Auth::user(),
                    collection: 'shipments',
                    compressImage: true,
                );
                $photos = $docs->pluck('path')->all();

                try {
                    $incident = $service->reportIncident($record, Auth::user(), $data['type'], $data['note'], $photos);
                    $documents->attachTo($docs, $incident);
                } catch (RuntimeException $e) {
                    $documents->delete($docs);
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Kendala dicatat.')->success()->send();
            });
    }

    /** Surat Jalan: Cetak (tab baru) dan Unduh (file) sebagai dua ikon. */
    public static function documents(): array
    {
        return [
            DocumentActions::print('printNote', 'delivery_note', 'Cetak Surat Jalan')->iconButton()->tooltip('Cetak surat jalan (tab baru)')->color('gray'),
            DocumentActions::download('downloadNote', 'delivery_note', 'Unduh Surat Jalan')->iconButton()->tooltip('Unduh surat jalan (PDF)')->color('gray'),
        ];
    }
}
