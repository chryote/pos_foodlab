<?php

namespace App\Filament\Resources\PayrollPeriods\Tables;

use App\Services\Sdm\PayrollService;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use RuntimeException;

class PayrollPeriodsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('company.name')
                    ->label('PT')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('period_month')
                    ->label('Periode')
                    ->date('F Y')
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => \App\Models\PayrollPeriod::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => \App\Models\PayrollPeriod::STATUS_COLORS[$state] ?? 'gray'),
                TextColumn::make('payslips_count')
                    ->label('Jumlah Slip')
                    ->counts('payslips'),
            ])
            // Periode yang belum final (perlu tindakan) di atas, lalu menurut periode terbaru.
            ->defaultSort(fn ($query) => $query->orderByRaw("FIELD(payroll_periods.status, 'draft', 'final', 'dibayar')")->orderByDesc('payroll_periods.period_month'))
            ->persistFiltersInSession(false)
            ->filters([
                \Filament\Tables\Filters\Filter::make('perlu_tindakan')
                    ->label('Perlu tindakan saya (belum final / belum dibayar)')
                    ->toggle()
                    ->query(fn ($query) => $query->whereIn('payroll_periods.status', ['draft', 'final'])),
            ])
            ->emptyStateIcon(Heroicon::OutlinedBanknotes)
            ->emptyStateHeading('Belum ada periode payroll')
            ->emptyStateDescription('Klik "Generate Slip Gaji" di atas untuk membuat periode baru.')
            ->recordActions([
                ViewAction::make(),
                Action::make('finalize')
                    ->label('Finalisasi')
                    ->requiresConfirmation()
                    ->modalDescription('Setelah difinalisasi, periode ini tidak bisa digenerate ulang.')
                    ->modalSubmitActionLabel('Ya, Finalisasi')
                    ->modalCancelActionLabel('Batal')
                    ->visible(fn ($record) => $record->status === 'draft')
                    ->action(function ($record, PayrollService $service) {
                        try {
                            $service->finalize($record);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Periode payroll difinalisasi.')->success()->send();
                    }),
                Action::make('markPaid')
                    ->label('Tandai dibayar')
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->color('success')
                    ->modalHeading(fn ($record) => 'Tandai gaji '.$record->company->name.' '.$record->period_month->translatedFormat('F Y').' sudah dibayar')
                    ->modalDescription('Pastikan gaji sudah benar-benar ditransfer ke seluruh karyawan. Setelah ditandai, status tidak bisa dikembalikan.')
                    ->schema([
                        \Filament\Forms\Components\DatePicker::make('paid_on')->label('Tanggal transfer')->default(now())->maxDate(now())->required()->native(false),
                        \Filament\Forms\Components\Textarea::make('payment_note')->label('Catatan (opsional, mis. bank / nomor bukti)')->rows(2)->maxLength(500),
                    ])
                    ->modalSubmitActionLabel('Ya, sudah dibayar')
                    ->visible(fn ($record) => $record->status === 'final')
                    ->action(function (array $data, $record, PayrollService $service) {
                        try {
                            $service->markPaid($record, auth()->user(), $data['paid_on'], $data['payment_note'] ?? null);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Gaji ditandai sudah dibayar.')->success()->send();
                    }),
            ], position: \Filament\Tables\Enums\RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start');
    }
}
