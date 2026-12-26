<?php

namespace App\Filament\Resources\DeliveryInvoices\Tables;

use App\Filament\Resources\DeliveryInvoices\Schemas\DeliveryInvoiceInfolist;
use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\DocumentActions;
use App\Filament\Support\Idr;
use App\Services\Pos\DeliveryInvoiceService;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class DeliveryInvoicesTable
{
    private static function fmt($v): string
    {
        return rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    }

    /** Ringkasan selisih untuk kolom tabel. */
    public static function varianceLabel($record): string
    {
        if (! $record->shipment_id) {
            return 'Manual (tanpa acuan)';
        }

        $items = $record->varianceItems();

        if ($items->isEmpty()) {
            return 'Sesuai';
        }

        $short = $items->filter(fn ($i) => $i->variance() < 0)->count();
        $excess = $items->filter(fn ($i) => $i->variance() > 0)->count();

        return collect([$short ? "Kurang {$short} bahan" : null, $excess ? "Lebih {$excess} bahan" : null])->filter()->implode(' · ');
    }

    /** Rincian selisih (teks) untuk modal validasi. */
    private static function varianceSummary($record): string
    {
        $items = $record->varianceItems()->load('ingredient');

        if ($items->isEmpty()) {
            return $record->shipment_id
                ? 'Jumlah sesuai kiriman.'
                : 'Invoice manual tanpa acuan pengiriman: menyetujui akan menambah stok bahan outlet sebesar jumlah yang diisi kasir.';
        }

        return $items->map(fn ($i) => $i->ingredient->name.': dikirim '.self::fmt($i->qty_kirim).', diterima '.self::fmt($i->qty_real)
            .' ('.($i->variance() > 0 ? '+' : '').self::fmt($i->variance()).' '.$i->ingredient->unit.') — '.(DeliveryInvoiceService::VARIANCE_REASONS[$i->variance_reason] ?? '—'))
            ->implode('; ').'. Barang yang diterima sudah masuk stok outlet (kurang maupun lebih). Nilai kekurangan '.Idr::format($record->shortageValue()).' akan DITAGIHKAN ke PT penanggung yang Anda pilih (penanggung Outlet = ditanggung outlet, tidak ditagihkan).';
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('items', 'shipment'))
            ->columns([
                TextColumn::make('invoice_no')
                    ->label('No. Invoice')
                    ->searchable(),
                TextColumn::make('outlet.name')
                    ->label('Outlet')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('tanggal')
                    ->date('d M Y')
                    ->sortable(),
                TextColumn::make('items_count')
                    ->label('Jumlah Item')
                    ->counts('items'),
                TextColumn::make('selisih')
                    ->label('Selisih')
                    ->state(fn ($record) => self::varianceLabel($record))
                    ->badge()
                    ->color(fn (string $state) => match (true) {
                        $state === 'Sesuai' => 'success',
                        str_starts_with($state, 'Manual') => 'gray',
                        str_contains($state, 'Kurang') => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('total')
                    ->label('Nilai')
                    ->state(fn ($record) => $record->total())
                    ->formatStateUsing(fn ($state) => Idr::format($state))
                    ->alignEnd(),
                TextColumn::make('status')
                    ->badge()
                    ->state(fn ($record) => DeliveryInvoiceInfolist::statusLabel($record))
                    ->color(fn ($record) => DeliveryInvoiceInfolist::statusColor($record)),
            ])
            // Yang butuh tindakan Pusat di atas.
            ->defaultSort(fn ($query) => $query->orderByRaw("status = 'menunggu_approval' desc")->orderByDesc('tanggal')->orderByDesc('id'))
            ->filters([
                SelectFilter::make('status')
                    ->options(['menunggu_approval' => 'Menunggu validasi Pusat', 'cek_ulang' => 'Menunggu cek ulang kasir', 'disetujui' => 'Sah / divalidasi']),
                SelectFilter::make('validation')
                    ->label('Cara pengesahan')
                    ->options(['otomatis' => 'Sah otomatis (tanpa selisih)', 'pusat' => 'Divalidasi Pusat']),
            ])
            ->emptyStateIcon(Heroicon::OutlinedDocumentText)
            ->emptyStateHeading('Belum ada invoice pengiriman')
            ->emptyStateDescription('Penerimaan barang yang dikonfirmasi kasir tampil di sini. Hanya yang punya selisih (atau tanpa acuan pengiriman) menunggu validasi Pusat.')
            ->recordActions([
                ViewAction::make(),
                DocumentActions::print('cetakPdf', 'delivery_invoice', 'Cetak PDF')->color('gray'),
                DocumentActions::download('unduhPdf', 'delivery_invoice', 'Unduh PDF')->color('gray'),
                Action::make('approve')
                    ->label('Validasi')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->modalHeading(fn ($record) => 'Validasi penerimaan '.$record->invoice_no)
                    ->modalDescription(fn ($record) => self::varianceSummary($record))
                    ->modalContent(fn ($record) => view('filament.partials.packing-evidence', ['invoice' => $record]))
                    ->modalWidth('3xl')
                    ->modalSubmitActionLabel('Ya, Validasi')
                    ->modalCancelActionLabel('Batal')
                    ->authorize(fn (): bool => AdminPusatAccess::check())
                    ->visible(fn ($record) => $record->status === 'menunggu_approval')
                    ->schema(fn ($record) => [
                        Select::make('responsible')
                            ->label('Penanggung selisih kurang (ditagih ke PT ini)')
                            ->options(DeliveryInvoiceService::RESPONSIBLE)
                            ->native(false)
                            ->visible($record->hasShortage())
                            ->required($record->hasShortage()),
                        Textarea::make('note')->label('Catatan penyelesaian')->maxLength(255)->rows(2),
                    ])
                    ->action(function (array $data, $record, DeliveryInvoiceService $service) {
                        try {
                            $service->approve($record, Auth::user(), $data['responsible'] ?? null, $data['note'] ?? null);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Penerimaan divalidasi Pusat, PO diterima.')->success()->send();
                    }),
                Action::make('recheck')
                    ->label('Minta Cek Ulang')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('warning')
                    ->modalHeading(fn ($record) => 'Minta kasir cek ulang '.$record->invoice_no)
                    ->modalDescription('Invoice dikembalikan ke kasir outlet untuk dihitung ulang dan dikoreksi. Stok yang sudah masuk hanya disesuaikan sebesar selisih koreksinya.')
                    ->modalSubmitActionLabel('Kirim ke Kasir')
                    ->modalCancelActionLabel('Batal')
                    ->authorize(fn (): bool => AdminPusatAccess::check())
                    ->visible(fn ($record) => $record->status === 'menunggu_approval')
                    ->schema([
                        Textarea::make('note')->label('Catatan untuk kasir')->required()->maxLength(255)->rows(3),
                    ])
                    ->action(function (array $data, $record, DeliveryInvoiceService $service) {
                        try {
                            $service->requestRecheck($record, Auth::user(), $data['note']);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Dikembalikan ke kasir untuk cek ulang.')->success()->send();
                    }),
            ], position: RecordActionsPosition::BeforeCells);
    }
}
