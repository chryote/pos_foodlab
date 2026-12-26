<?php

namespace App\Filament\Resources\ReturnRequests\Tables;

use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\DocumentActions;
use App\Filament\Support\Idr;
use App\Models\ReturnRequest;
use App\Services\Scm\ReturnRequestService;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class ReturnRequestsTable
{
    public const STATUS_LABELS = [
        'diajukan' => 'Diajukan',
        'disetujui_spv' => 'Disetujui Admin',
        'diambil_pengiriman' => 'Diambil Pengiriman',
        'selesai' => 'Selesai',
        'ditolak' => 'Ditolak',
    ];

    public const STATUS_COLORS = [
        'diajukan' => 'gray',
        'disetujui_spv' => 'warning',
        'diambil_pengiriman' => 'warning',
        'selesai' => 'success',
        'ditolak' => 'danger',
    ];

    private static function qty(float|string $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    }

    /** Status retur yang menunggu tindakan peran yang sedang login. */
    public static function waitingStatuses(): array
    {
        return match (true) {
            CompanyRoleAccess::check(['admin_pusat']) => ['diajukan'],
            CompanyRoleAccess::check(['spv_pengiriman']) => ['disetujui_spv'],
            CompanyRoleAccess::check(['spv_produksi']) => ['disetujui_spv', 'diambil_pengiriman'],
            default => [],
        };
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['outlet', 'requestedBy', 'items.ingredient', 'replacementPo']))
            ->columns([
                TextColumn::make('outlet.name')->label('Outlet')->searchable()
                    ->description(fn (ReturnRequest $record) => $record->created_at->format('d M Y H:i')),
                TextColumn::make('type')
                    ->label('Tipe')
                    ->badge()
                    ->color(fn (string $state) => $state === 'barang_rusak' ? 'danger' : 'info')
                    ->formatStateUsing(fn (string $state) => $state === 'barang_rusak' ? 'Barang Rusak' : 'Kelebihan Stok'),
                TextColumn::make('items_list')
                    ->label('Bahan')
                    ->state(fn (ReturnRequest $record) => $record->items->map(
                        fn ($i) => $i->ingredient->name.' — '.self::qty($i->qty).' '.$i->ingredient->unit
                    )->all())
                    ->listWithLineBreaks()
                    ->limitList(2)
                    ->expandableLimitedList(),
                ImageColumn::make('photo_paths')
                    ->label('Foto')
                    ->disk('public')
                    ->circular()
                    ->stacked()
                    ->limit(2)
                    ->imageSize(30),
                TextColumn::make('deliveryInvoice.invoice_no')->label('No. Invoice')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('requestedBy.name')->label('Diajukan Oleh')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => self::STATUS_COLORS[$state] ?? 'gray'),
                TextColumn::make('disposition')
                    ->label('Keputusan')
                    ->formatStateUsing(fn ($state) => ReturnRequestService::DISPOSITIONS[$state] ?? '—')
                    ->description(fn (ReturnRequest $record) => $record->replacementPo ? 'PO '.$record->replacementPo->po_no : ($record->disposition === 'kredit' ? 'Nota kredit '.Idr::format($record->creditValue()) : null))
                    ->placeholder('—'),
            ])
            // Yang menunggu tindakan peran ini di atas (terlama dulu), sisanya terbaru dulu.
            ->defaultSort(function ($query) {
                $waiting = self::waitingStatuses();

                if ($waiting === []) {
                    return $query->orderByDesc('return_requests.id');
                }

                $in = "'".implode("','", $waiting)."'";

                return $query->orderByRaw("case when return_requests.status in ({$in}) then 1 else 2 end")
                    ->orderByRaw("case when return_requests.status in ({$in}) then return_requests.id end asc")
                    ->orderByDesc('return_requests.id');
            })
            ->persistFiltersInSession(false)
            ->filters([
                Filter::make('perlu_tindakan')
                    ->label('Perlu tindakan saya')
                    ->toggle()
                    ->query(fn ($query) => $query->whereIn('return_requests.status', self::waitingStatuses() ?: ['-'])),
                SelectFilter::make('status')->options(self::STATUS_LABELS),
                SelectFilter::make('type')->label('Tipe')->options(['barang_rusak' => 'Barang Rusak', 'kelebihan_stok' => 'Kelebihan Stok']),
            ])
            ->emptyStateIcon(Heroicon::OutlinedArrowUturnLeft)
            ->emptyStateHeading('Belum ada retur')
            ->emptyStateDescription(fn () => CompanyRoleAccess::check(['admin_pusat'])
                ? 'Retur yang diajukan outlet akan muncul di sini.'
                : 'Retur yang sudah disetujui Admin Pusat akan muncul di sini.')
            ->recordActions([
                ViewAction::make()->iconButton()->tooltip('Lihat detail'),
                DocumentActions::print('printNote', 'return_note')->iconButton()->color('gray')->tooltip('Cetak nota retur (tab baru)'),
                DocumentActions::download('downloadNote', 'return_note')->iconButton()->color('gray')->tooltip('Unduh nota retur (PDF)'),
                self::regionalAction('approveByRegional', 'Setujui', Heroicon::OutlinedCheckCircle, 'success', 'approve', 'Retur disetujui.'),
                self::regionalAction('rejectByRegional', 'Tolak', Heroicon::OutlinedXCircle, 'danger', 'reject', 'Retur ditolak.'),
                self::pickupAction(),
                self::decideAction(),
                self::inspectAction(),
            ], position: RecordActionsPosition::BeforeCells);
    }

    private static function regionalAction(string $name, string $label, Heroicon $icon, string $color, string $method, string $done): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->authorize(fn (): bool => CompanyRoleAccess::check(['admin_pusat']))
            ->visible(fn ($record) => CompanyRoleAccess::check(['admin_pusat']) && $record->status === 'diajukan')
            ->modalHeading(fn ($record) => $label.' retur '.$record->outlet->name.'?')
            ->modalContent(fn ($record) => view('filament.returns.review', ['record' => $record]))
            ->modalDescription($method === 'approve'
                ? 'Setelah disetujui, retur diteruskan ke PT Produksi/Pengiriman. Barang rusak langsung dihapusbukukan dari stok outlet.'
                : 'Outlet perlu mengajukan ulang bila penolakan ini keliru.')
            ->modalSubmitActionLabel('Ya, '.$label)
            ->modalCancelActionLabel('Batal')
            ->schema($method === 'reject' ? [
                Textarea::make('note')->label('Alasan penolakan (wajib, terlihat oleh outlet dan Pusat)')->required()->maxLength(500)->rows(3),
            ] : [])
            ->action(function (array $data, $record, ReturnRequestService $service) use ($method, $done) {
                try {
                    $method === 'reject' ? $service->reject($record, Auth::user(), $data['note'] ?? null) : $service->approve($record, Auth::user());
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title($done)->success()->send();
            });
    }

    private static function pickupAction(): Action
    {
        return Action::make('pickup')
            ->label('Tandai Diambil')
            ->icon(Heroicon::OutlinedArchiveBoxArrowDown)
            ->color('primary')
            ->authorize(fn (): bool => CompanyRoleAccess::check(['spv_pengiriman']))
            ->visible(fn ($record) => CompanyRoleAccess::check(['spv_pengiriman'])
                && $record->type === 'kelebihan_stok'
                && $record->status === 'disetujui_spv')
            ->modalHeading('Retur sudah diambil dari outlet?')
            ->modalContent(fn ($record) => view('filament.returns.review', ['record' => $record]))
            ->modalDescription('Stok outlet dikurangi sebesar jumlah retur. Barang lalu diperiksa SPV Produksi sebelum masuk kembali ke gudang.')
            ->modalSubmitActionLabel('Ya, Sudah Diambil')
            ->modalCancelActionLabel('Batal')
            ->action(function ($record, ReturnRequestService $service) {
                try {
                    $service->markPickedUp($record);
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Retur ditandai sudah diambil, menunggu pemeriksaan SPV Produksi.')->success()->send();
            });
    }

    /** SPV Produksi memutuskan retur barang rusak: ganti baru / kredit / tolak klaim. */
    private static function decideAction(): Action
    {
        return Action::make('decide')
            ->label('Putuskan')
            ->icon(Heroicon::OutlinedScale)
            ->color('primary')
            ->authorize(fn (): bool => CompanyRoleAccess::check(['spv_produksi']))
            ->visible(fn ($record) => CompanyRoleAccess::check(['spv_produksi'])
                && $record->type === 'barang_rusak'
                && $record->status === 'disetujui_spv')
            ->modalHeading(fn ($record) => 'Putuskan retur barang rusak — '.$record->outlet->name)
            ->modalContent(fn ($record) => view('filament.returns.review', ['record' => $record]))
            ->modalWidth('3xl')
            ->modalSubmitActionLabel('Simpan Keputusan')
            ->modalCancelActionLabel('Batal')
            ->schema(fn ($record) => [
                Radio::make('disposition')
                    ->label('Keputusan')
                    ->options([
                        'ganti_baru' => 'Ganti baru',
                        'kredit' => 'Kredit (dicatat susut, tanpa pengganti)',
                        'tolak_klaim' => 'Tolak klaim',
                    ])
                    ->descriptions([
                        'ganti_baru' => 'PO pengganti prioritas dibuat otomatis di Order Masuk, tanpa persetujuan Regional ulang.',
                        'kredit' => 'Kerugian dicatat sebagai susut; outlet tidak menerima barang pengganti.',
                        'tolak_klaim' => 'Klaim tidak diakui. Alasan wajib diisi.',
                    ])
                    ->default('ganti_baru')
                    ->required()
                    ->live(),
                Repeater::make('items')
                    ->label('Jumlah yang diakui')
                    ->visible(fn (Get $get) => $get('disposition') !== 'tolak_klaim')
                    ->schema([
                        Hidden::make('id'),
                        TextInput::make('name')->label('Bahan')->disabled()->dehydrated(false),
                        TextInput::make('diklaim')->label('Diklaim outlet')->disabled()->dehydrated(false),
                        TextInput::make('qty_diakui')->label('Diakui')->numeric()->minValue(0)->step(0.01)->required(),
                    ])
                    ->columns(3)
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->default($record->items->load('ingredient')->map(fn ($i) => [
                        'id' => $i->id,
                        'name' => $i->ingredient->name,
                        'diklaim' => self::qty($i->qty).' '.$i->ingredient->unit,
                        'qty_diakui' => (float) $i->qty,
                    ])->all()),
                Textarea::make('note')
                    ->label('Catatan')
                    ->maxLength(255)
                    ->required(fn (Get $get) => $get('disposition') === 'tolak_klaim'),
            ])
            ->action(function (array $data, $record, ReturnRequestService $service) {
                try {
                    $accepted = collect($data['items'] ?? [])->mapWithKeys(fn ($r) => [(int) $r['id'] => $r['qty_diakui']])->all();
                    $done = $service->decideDamaged($record, Auth::user(), $data['disposition'], $accepted, $data['note'] ?? null);
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title('Keputusan tersimpan: '.ReturnRequestService::DISPOSITIONS[$data['disposition']]
                        .($done->replacementPo ? ' (PO '.$done->replacementPo->po_no.' masuk Order Masuk)' : ''))
                    ->success()
                    ->send();
            });
    }

    /** SPV Produksi memeriksa retur kelebihan stok: yang layak masuk kembali ke gudang sebagai lot. */
    private static function inspectAction(): Action
    {
        return Action::make('inspect')
            ->label('Periksa & Terima')
            ->icon(Heroicon::OutlinedClipboardDocumentCheck)
            ->color('primary')
            ->authorize(fn (): bool => CompanyRoleAccess::check(['spv_produksi']))
            ->visible(fn ($record) => CompanyRoleAccess::check(['spv_produksi'])
                && $record->type === 'kelebihan_stok'
                && $record->status === 'diambil_pengiriman')
            ->modalHeading(fn ($record) => 'Periksa retur kelebihan stok — '.$record->outlet->name)
            ->modalContent(fn ($record) => view('filament.returns.review', ['record' => $record]))
            ->modalDescription('Bagian yang layak masuk kembali ke gudang sebagai lot baru; sisanya dicatat tidak layak dan tidak menambah stok.')
            ->modalWidth('4xl')
            ->modalSubmitActionLabel('Simpan Hasil Pemeriksaan')
            ->modalCancelActionLabel('Batal')
            ->schema(fn ($record) => [
                Repeater::make('items')
                    ->label('Hasil pemeriksaan')
                    ->schema([
                        Hidden::make('id'),
                        Hidden::make('track_expiry'),
                        TextInput::make('name')->label('Bahan')->disabled()->dehydrated(false),
                        TextInput::make('qty_retur')->label('Diretur')->disabled()->dehydrated(false),
                        TextInput::make('qty_layak')->label('Layak masuk gudang')->numeric()->minValue(0)->step(0.01)->required(),
                        DatePicker::make('expiry_date')
                            ->label('Kedaluwarsa')
                            ->minDate(now()->startOfDay())
                            ->visible(fn (Get $get) => (bool) $get('track_expiry')),
                    ])
                    ->columns(4)
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->default($record->items->load('ingredient')->map(fn ($i) => [
                        'id' => $i->id,
                        'track_expiry' => $i->ingredient->track_expiry,
                        'name' => $i->ingredient->name,
                        'qty_retur' => self::qty($i->qty).' '.$i->ingredient->unit,
                        'qty_layak' => (float) $i->qty,
                        'expiry_date' => null,
                    ])->all()),
                Textarea::make('note')->label('Catatan pemeriksaan (opsional)')->maxLength(255),
            ])
            ->action(function (array $data, $record, ReturnRequestService $service) {
                try {
                    $inspection = collect($data['items'])->mapWithKeys(fn ($r) => [
                        (int) $r['id'] => ['qty_layak' => $r['qty_layak'], 'expiry_date' => $r['expiry_date'] ?? null],
                    ])->all();
                    $service->inspectSurplus($record, Auth::user(), $inspection, $data['note'] ?? null);
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Pemeriksaan tersimpan, stok gudang diperbarui.')->success()->send();
            });
    }
}
