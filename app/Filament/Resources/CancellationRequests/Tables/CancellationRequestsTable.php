<?php

namespace App\Filament\Resources\CancellationRequests\Tables;

use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\Idr;
use App\Models\CancellationRequest;
use App\Models\Outlet;
use App\Services\Dsh\TaskInboxService;
use App\Services\Pos\OrderCancellationService;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class CancellationRequestsTable
{
    private const ORDER_STATUS_LABELS = [
        'diproses' => 'Diproses',
        'siap' => 'Siap Diambil',
        'diambil' => 'Diambil',
        'dibatalkan' => 'Dibatalkan',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => CancellationRequest::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'menunggu' => 'warning',
                        'disetujui' => 'success',
                        default => 'danger',
                    })
                    ->description(function (CancellationRequest $record): ?string {
                        if ($record->status !== 'menunggu' || ! $record->requested_at) {
                            return null;
                        }

                        return 'menunggu '.TaskInboxService::ageLabel($record->requested_at);
                    }),
                TextColumn::make('order.invoice_no')
                    ->label('Pesanan')
                    ->weight('semibold')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('order', fn (Builder $q): Builder => $q
                        ->where('invoice_no', 'like', "%{$search}%")
                        ->orWhereHas('outlet', fn (Builder $o): Builder => $o->where('name', 'like', "%{$search}%"))))
                    ->description(fn (CancellationRequest $record): string => '#'.str_pad((string) ($record->order?->queue_no ?? 0), 3, '0', STR_PAD_LEFT).' · '.($record->order?->outlet?->name ?? '—')),
                TextColumn::make('order.status')
                    ->label('Status Antrian')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::ORDER_STATUS_LABELS[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => match ($state) {
                        'diproses' => 'warning',
                        'siap' => 'info',
                        'diambil' => 'success',
                        'dibatalkan' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('items_summary')
                    ->label('Item')
                    ->state(fn (CancellationRequest $record): string => $record->order?->items
                        ?->map(fn ($it): string => $it->qty.'× '.($it->product?->name ?? 'Produk dihapus'))
                        ->implode(', ') ?: '—')
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('order.total')
                    ->label('Total')
                    ->formatStateUsing(fn ($state): string => Idr::format($state ?? 0))
                    ->description(fn (CancellationRequest $record): string => strtoupper((string) ($record->order?->payment_method ?? '')))
                    ->alignEnd(),
                TextColumn::make('requestedBy.name')
                    ->label('Diajukan Oleh')
                    ->placeholder('—')
                    ->description(fn (CancellationRequest $record): ?string => $record->requested_at?->format('d M Y H:i')),
                TextColumn::make('note')
                    ->label('Catatan Kasir')
                    ->placeholder('—')
                    ->limit(40)
                    ->tooltip(fn (CancellationRequest $record): ?string => $record->note)
                    ->toggleable(),
                TextColumn::make('decision_note')
                    ->label('Alasan / Catatan Admin')
                    ->placeholder('—')
                    ->limit(50)
                    ->tooltip(fn (CancellationRequest $record): ?string => $record->decision_note)
                    ->description(fn (CancellationRequest $record): ?string => $record->resolved_at
                        ? ($record->approvedBy?->name ?? 'Sistem (Otomatis)').' · '.$record->resolved_at->format('d M Y H:i')
                        : null),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw("case when cancellation_requests.status = 'menunggu' then 1 else 2 end")
                ->orderByRaw("case when cancellation_requests.status = 'menunggu' then cancellation_requests.id end asc")
                ->orderByDesc('cancellation_requests.id'))
            ->persistFiltersInSession(false)
            ->filters([
                Filter::make('perlu_tindakan')
                    ->label('Perlu tindakan (menunggu persetujuan)')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('cancellation_requests.status', 'menunggu')),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(CancellationRequest::STATUSES),
                SelectFilter::make('outlet_id')
                    ->label('Outlet')
                    ->options(fn (): array => Outlet::orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('order', fn (Builder $q): Builder => $q->where('outlet_id', $data['value']))
                        : $query),
            ])
            ->recordActions([
                ViewAction::make()->iconButton()->tooltip('Lihat detail'),
                Action::make('approve')
                    ->label('Setujui')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->authorize(fn (): bool => AdminPusatAccess::check())
                    ->visible(fn (CancellationRequest $record): bool => AdminPusatAccess::check()
                        && $record->status === 'menunggu'
                        && in_array($record->order?->status, OrderCancellationService::CANCELLABLE_STATUSES, true))
                    ->modalHeading(fn (CancellationRequest $record): string => 'Setujui pembatalan #'.str_pad((string) ($record->order?->queue_no ?? 0), 3, '0', STR_PAD_LEFT).'?')
                    ->modalDescription('Pesanan akan ditandai Dibatalkan dan tidak masuk hitungan penjualan maupun kas shift. Alasan pembatalan wajib diisi.')
                    ->modalSubmitActionLabel('Ya, Batalkan Pesanan')
                    ->modalCancelActionLabel('Batal')
                    ->schema([
                        Textarea::make('decision_note')
                            ->label('Alasan pembatalan')
                            ->required()
                            ->maxLength(500)
                            ->rows(3),
                    ])
                    ->action(function (array $data, CancellationRequest $record, OrderCancellationService $service): void {
                        try {
                            $service->approve($record, Auth::user(), $data['decision_note']);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()
                            ->title("Pembatalan #{$record->order->queue_no} disetujui, pesanan dibatalkan.")
                            ->success()
                            ->send();
                    }),
                Action::make('reject')
                    ->label('Tolak')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->authorize(fn (): bool => AdminPusatAccess::check())
                    ->visible(fn (CancellationRequest $record): bool => AdminPusatAccess::check()
                        && $record->status === 'menunggu')
                    ->modalHeading(fn (CancellationRequest $record): string => 'Tolak pembatalan #'.str_pad((string) ($record->order?->queue_no ?? 0), 3, '0', STR_PAD_LEFT).'?')
                    ->modalDescription('Pesanan akan tetap dilanjutkan di antrian outlet. Alasan penolakan wajib diisi.')
                    ->modalSubmitActionLabel('Ya, Tolak')
                    ->modalCancelActionLabel('Batal')
                    ->schema([
                        Textarea::make('decision_note')
                            ->label('Alasan penolakan')
                            ->required()
                            ->maxLength(500)
                            ->rows(3),
                    ])
                    ->action(function (array $data, CancellationRequest $record, OrderCancellationService $service): void {
                        try {
                            $service->reject($record, Auth::user(), $data['decision_note']);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()
                            ->title("Pembatalan #{$record->order->queue_no} ditolak, pesanan dilanjutkan.")
                            ->success()
                            ->send();
                    }),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedXCircle)
            ->emptyStateHeading('Belum ada pengajuan pembatalan')
            ->emptyStateDescription('Pengajuan pembatalan dari kasir outlet maupun pembatalan langsung oleh Admin Pusat akan tampil di sini.');
    }
}
