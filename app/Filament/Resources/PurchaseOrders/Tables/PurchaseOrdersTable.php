<?php

namespace App\Filament\Resources\PurchaseOrders\Tables;

use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\Idr;
use App\Models\PurchaseOrder;
use App\Services\Dsh\TaskInboxService;
use App\Services\Scm\PurchaseOrderContext;
use App\Services\Scm\PurchaseOrderService;
use App\Support\PoStatus;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class PurchaseOrdersTable
{
    protected const STATUS_LABELS = PoStatus::LABELS;

    protected const STATUS_COLORS = PoStatus::COLORS;

    private const SOURCE_LABELS = ['auto' => 'Otomatis (stok menipis)', 'retur' => 'Penggantian retur', 'susulan' => 'Susulan (kekurangan produksi)'];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['outlet', 'items.ingredient']))
            ->columns([
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => self::STATUS_COLORS[$state] ?? 'gray')
                    ->description(function (PurchaseOrder $record) {
                        if ($record->status !== 'menunggu_approval_spv') {
                            return null;
                        }

                        $late = $record->created_at->diffInHours(now()) >= (int) config('tasks.sla_hours.po_approval');

                        return ($late ? '⚠ lewat batas '.config('tasks.sla_hours.po_approval').' jam · ' : 'menunggu ').TaskInboxService::ageLabel($record->created_at);
                    }),
                TextColumn::make('po_no')
                    ->label('No. PO')
                    // Satu kotak cari untuk no. PO, outlet, dan nama bahan.
                    ->searchable(query: fn ($query, string $search) => $query->where(fn ($q) => $q
                        ->where('po_no', 'like', "%{$search}%")
                        ->orWhereHas('outlet', fn ($o) => $o->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('items.ingredient', fn ($i) => $i->where('name', 'like', "%{$search}%"))))
                    ->weight('semibold')
                    ->description(fn (PurchaseOrder $record) => $record->outlet?->name),
                TextColumn::make('source')
                    ->label('Sumber')
                    ->formatStateUsing(fn (string $state) => self::SOURCE_LABELS[$state] ?? 'Manual')
                    ->visibleFrom('lg'),
                TextColumn::make('nilai')
                    ->label('Nilai (est.)')
                    ->state(fn ($record) => $record->estimatedValue())
                    ->formatStateUsing(fn ($state) => Idr::format($state))
                    ->alignEnd(),
                TextColumn::make('decision_note')
                    ->label('Catatan Admin')
                    ->placeholder('—')
                    ->limit(40)
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('Diajukan')
                    ->dateTime('d M Y H:i')
                    ->visibleFrom('xl'),
            ])
            // Yang menunggu persetujuan di atas (terlama dulu), sisanya terbaru dulu.
            ->defaultSort(fn ($query) => $query
                ->orderByRaw("case when purchase_orders.status = 'menunggu_approval_spv' then 1 else 2 end")
                ->orderByRaw("case when purchase_orders.status = 'menunggu_approval_spv' then purchase_orders.id end asc")
                ->orderByDesc('purchase_orders.id'))
            ->recordUrl(fn ($record) => PurchaseOrderResource::getUrl('view', ['record' => $record]))
            ->persistFiltersInSession(false)
            ->filters([
                Filter::make('perlu_tindakan')
                    ->label('Perlu tindakan saya (menunggu persetujuan)')
                    ->toggle()
                    ->query(fn ($query) => $query->where('purchase_orders.status', 'menunggu_approval_spv')),
                SelectFilter::make('status')->options(self::STATUS_LABELS),
                SelectFilter::make('outlet_id')->label('Outlet')->relationship('outlet', 'name'),
            ])
            ->emptyStateIcon(Heroicon::OutlinedClipboardDocumentCheck)
            ->emptyStateHeading('Belum ada order bahan')
            ->emptyStateDescription('PO otomatis muncul di sini saat stok bahan outlet mencapai batas minimum.')
            // Aksi di kiri: tabel lebar tidak memaksa tombol keluar dari layar.
            ->recordActions([
                ViewAction::make()->iconButton(),
                self::approveAction(),
                self::rejectAction(),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start');
    }

    public static function approveAction(): Action
    {
        return Action::make('approve')
            ->label('Setujui')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->authorize(fn (): bool => CompanyRoleAccess::check(['admin_pusat']))
            ->visible(fn ($record) => $record->status === 'menunggu_approval_spv')
            ->modalHeading(fn ($record) => 'Setujui order bahan '.$record->po_no)
            ->modalDescription('Ubah jumlah bila perlu. Bila ada jumlah yang diubah, alasan wajib diisi. Semua jumlah 0 tidak bisa disetujui — gunakan Tolak.')
            ->modalWidth('3xl')
            ->modalContent(fn ($record) => view('filament.po.review', ['po' => $record, 'ctx' => PurchaseOrderContext::for($record)]))
            ->modalSubmitActionLabel('Setujui')
            ->modalCancelActionLabel('Batal')
            ->schema(fn ($record) => [
                Repeater::make('items')
                    ->label('Jumlah disetujui')
                    ->schema([
                        Hidden::make('id'),
                        TextInput::make('ingredient_name')->label('Bahan')->disabled()->dehydrated(false),
                        TextInput::make('qty_disetujui')->label('Disetujui')->numeric()->minValue(0)->step(0.01)->required(),
                    ])
                    ->columns(2)
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->default(fn ($record) => $record->items->load('ingredient')->map(fn ($item) => [
                        'id' => $item->id,
                        'ingredient_name' => $item->ingredient->name.' ('.$item->ingredient->unit.') — diminta '.rtrim(rtrim(number_format((float) $item->qty_diminta, 2, ',', '.'), '0'), ','),
                        'qty_disetujui' => (float) $item->qty_diminta,
                    ])->all()),
                Textarea::make('note')
                    ->label('Alasan perubahan jumlah (wajib bila ada yang diubah)')
                    ->maxLength(500)
                    ->rows(2),
            ])
            ->action(function (array $data, $record, PurchaseOrderService $service) {
                try {
                    $service->approve($record, $data['items'], Auth::user(), $data['note'] ?? null);
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title("PO {$record->po_no} disetujui.")->success()->send();
            });
    }

    public static function rejectAction(): Action
    {
        return Action::make('reject')
            ->label('Tolak')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->authorize(fn (): bool => CompanyRoleAccess::check(['admin_pusat']))
            ->visible(fn ($record) => $record->status === 'menunggu_approval_spv')
            ->modalHeading(fn ($record) => 'Tolak order bahan '.$record->po_no)
            ->modalDescription('Alasan wajib dan tercatat. Item PO otomatis ini tidak dipesan ulang otomatis selama '.config('ordering.reject_cooldown_days').' hari.')
            ->modalSubmitActionLabel('Ya, Tolak')
            ->modalCancelActionLabel('Batal')
            ->schema([
                Textarea::make('note')->label('Alasan penolakan')->required()->maxLength(500)->rows(3),
            ])
            ->action(function (array $data, $record, PurchaseOrderService $service) {
                try {
                    $service->reject($record, Auth::user(), $data['note']);
                } catch (RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title("PO {$record->po_no} ditolak.")->success()->send();
            });
    }
}
