<?php

namespace App\Filament\Resources\StockCorrectionRequests\Tables;

use App\Filament\Support\CompanyRoleAccess;
use App\Models\Outlet;
use App\Models\StockCorrectionRequest;
use App\Services\Dsh\TaskInboxService;
use App\Services\Pos\OutletLotService;
use App\Services\Pos\StockCorrectionService;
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

class StockCorrectionRequestsTable
{
    private static function fmt(float|string|null $v): string
    {
        if ($v === null) {
            return '—';
        }

        return rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => StockCorrectionRequest::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'menunggu' => 'warning',
                        'disetujui' => 'success',
                        default => 'danger',
                    })
                    ->description(function (StockCorrectionRequest $record): ?string {
                        if ($record->status !== 'menunggu' || ! $record->created_at) {
                            return null;
                        }

                        return 'menunggu '.TaskInboxService::ageLabel($record->created_at);
                    }),
                TextColumn::make('request_no')
                    ->label('No. Pengajuan')
                    ->weight('semibold')
                    ->searchable()
                    ->description(fn (StockCorrectionRequest $record): string => $record->outlet?->name ?? '—'),
                TextColumn::make('reason')
                    ->label('Alasan')
                    ->formatStateUsing(fn (string $state): string => OutletLotService::ADMIN_REASONS[$state] ?? $state)
                    ->description(fn (StockCorrectionRequest $record): ?string => $record->note ?: ($record->deliveryInvoice?->invoice_no ?? $record->invoice_code)),
                TextColumn::make('items_summary')
                    ->label('Rincian Koreksi')
                    ->state(fn (StockCorrectionRequest $record): array => $record->items->map(function ($item): string {
                        $unit = $item->ingredient?->unit ?? '';
                        $delta = round((float) $item->counted_qty - (float) $item->expected_current_stock, 4);
                        $sign = $delta > 0 ? '+' : '';

                        return ($item->ingredient?->name ?? '—').': '
                            .self::fmt($item->expected_current_stock).' → '
                            .self::fmt($item->counted_qty).' '.$unit
                            ." ({$sign}".self::fmt($delta).')';
                    })->all())
                    ->listWithLineBreaks()
                    ->limitList(3)
                    ->expandableLimitedList(),
                TextColumn::make('requestedBy.name')
                    ->label('Diajukan Oleh')
                    ->placeholder('—')
                    ->description(fn (StockCorrectionRequest $record): ?string => $record->created_at?->format('d M Y H:i')),
                TextColumn::make('review_note')
                    ->label('Keputusan Holding')
                    ->placeholder('Menunggu persetujuan')
                    ->limit(50)
                    ->tooltip(fn (StockCorrectionRequest $record): ?string => $record->review_note)
                    ->description(fn (StockCorrectionRequest $record): ?string => $record->reviewed_at
                        ? ($record->reviewedBy?->name ?? 'Holding').' · '.$record->reviewed_at->format('d M Y H:i')
                        : null),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw("case when stock_correction_requests.status = 'menunggu' then 1 else 2 end")
                ->orderByRaw("case when stock_correction_requests.status = 'menunggu' then stock_correction_requests.id end asc")
                ->orderByDesc('stock_correction_requests.id'))
            ->persistFiltersInSession(false)
            ->filters([
                Filter::make('perlu_tindakan')
                    ->label('Perlu persetujuan (menunggu Holding)')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('stock_correction_requests.status', 'menunggu')),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(StockCorrectionRequest::STATUSES),
                SelectFilter::make('outlet_id')
                    ->label('Outlet')
                    ->options(fn (): array => Outlet::orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->recordActions([
                ViewAction::make()->iconButton()->tooltip('Lihat detail'),
                Action::make('approve')
                    ->label('Setujui')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->authorize(fn (): bool => CompanyRoleAccess::isHolding())
                    ->visible(fn (StockCorrectionRequest $record): bool => CompanyRoleAccess::isHolding()
                        && $record->status === 'menunggu')
                    ->modalHeading(fn (StockCorrectionRequest $record): string => 'Setujui koreksi stok '.$record->request_no.'?')
                    ->modalDescription('Setelah disetujui, stok sistem dan lot di outlet akan langsung diperbarui sesuai jumlah fisik yang diajukan.')
                    ->modalWidth('3xl')
                    ->modalContent(fn (StockCorrectionRequest $record) => view('filament.stock-corrections.review', ['request' => $record]))
                    ->modalSubmitActionLabel('Ya, Setujui & Terapkan')
                    ->modalCancelActionLabel('Batal')
                    ->schema([
                        Textarea::make('review_note')
                            ->label('Catatan persetujuan (opsional)')
                            ->maxLength(500)
                            ->rows(2),
                    ])
                    ->action(function (array $data, StockCorrectionRequest $record, StockCorrectionService $service): void {
                        try {
                            $service->approve($record, Auth::user(), $data['review_note'] ?? null);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()
                            ->title("Koreksi stok {$record->request_no} disetujui dan diterapkan.")
                            ->success()
                            ->send();
                    }),
                Action::make('reject')
                    ->label('Tolak')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->authorize(fn (): bool => CompanyRoleAccess::isHolding())
                    ->visible(fn (StockCorrectionRequest $record): bool => CompanyRoleAccess::isHolding()
                        && $record->status === 'menunggu')
                    ->modalHeading(fn (StockCorrectionRequest $record): string => 'Tolak koreksi stok '.$record->request_no.'?')
                    ->modalDescription('Stok sistem tidak akan diubah. Alasan penolakan wajib diisi.')
                    ->modalWidth('3xl')
                    ->modalContent(fn (StockCorrectionRequest $record) => view('filament.stock-corrections.review', ['request' => $record]))
                    ->modalSubmitActionLabel('Ya, Tolak')
                    ->modalCancelActionLabel('Batal')
                    ->schema([
                        Textarea::make('review_note')
                            ->label('Alasan penolakan')
                            ->required()
                            ->maxLength(500)
                            ->rows(3),
                    ])
                    ->action(function (array $data, StockCorrectionRequest $record, StockCorrectionService $service): void {
                        try {
                            $service->reject($record, Auth::user(), $data['review_note']);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()
                            ->title("Koreksi stok {$record->request_no} ditolak.")
                            ->success()
                            ->send();
                    }),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->emptyStateHeading('Belum ada pengajuan koreksi stok')
            ->emptyStateDescription('Koreksi stok outlet yang diajukan oleh Admin Pusat akan muncul di sini untuk persetujuan Holding.');
    }
}
