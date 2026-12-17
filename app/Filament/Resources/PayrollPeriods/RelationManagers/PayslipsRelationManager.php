<?php

namespace App\Filament\Resources\PayrollPeriods\RelationManagers;

use App\Filament\Support\Idr;
use App\Services\Sdm\PayrollService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Slip gaji cuma dibuat lewat aksi "Generate Slip Gaji" (lihat
 * ListPayrollPeriods) — panel ini murni lihat hasil + drill-down tanggal
 * hadir, tidak ada create/edit/delete manual di sini.
 */
class PayslipsRelationManager extends RelationManager
{
    protected static string $relationship = 'payslips';

    protected static ?string $title = 'Slip Gaji';

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->columns([
                TextColumn::make('employee.user.name')
                    ->label('Pegawai')
                    ->searchable(),
                TextColumn::make('total_shift_hadir')
                    ->label('Hari Hadir'),
                TextColumn::make('gaji_pokok')
                    ->label('Gaji Pokok')
                    ->formatStateUsing(fn ($state) => Idr::format($state)),
                TextColumn::make('total_gaji')
                    ->label('Total Diterima')
                    ->formatStateUsing(fn ($state) => Idr::format($state)),
            ])
            ->headerActions([])
            ->recordActions([
                Action::make('attendanceDetail')
                    ->label('Lihat Detail Kehadiran')
                    ->modalHeading(fn ($record) => 'Kehadiran — '.$record->employee->user->name)
                    ->modalContent(function ($record) {
                        $start = Carbon::parse($record->payrollPeriod->period_month)->startOfMonth();
                        $end = Carbon::parse($record->payrollPeriod->period_month)->endOfMonth();
                        $dates = app(PayrollService::class)->hadirDates($record->employee, $start, $end);

                        return view('filament.payslip-attendance-modal', ['dates' => $dates]);
                    })
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),
                Action::make('komponen')
                    ->label('Tambahan / potongan')
                    ->icon(\Filament\Support\Icons\Heroicon::OutlinedAdjustmentsHorizontal)
                    ->visible(fn ($record) => $record->payrollPeriod->status === 'draft' && \App\Filament\Support\CompanyRoleAccess::check(['admin_pusat']))
                    ->modalHeading(fn ($record) => 'Tambahan / potongan — '.$record->employee->user->name)
                    ->modalDescription('Contoh: lembur, bonus, tunjangan (tambahan); kasbon, keterlambatan (potongan). Hanya bisa diubah selama periode masih draft. Gaji pokok tidak berubah.')
                    ->fillForm(fn ($record) => ['components' => $record->components->map(fn ($c) => ['type' => $c->type, 'label' => $c->label, 'amount' => (float) $c->amount])->all()])
                    ->schema([
                        \Filament\Forms\Components\Repeater::make('components')
                            ->label('Komponen')
                            ->schema([
                                \Filament\Forms\Components\Select::make('type')->label('Jenis')->options(\App\Models\PayslipComponent::TYPES)->required()->native(false),
                                \Filament\Forms\Components\TextInput::make('label')->label('Nama')->required()->maxLength(100),
                                \Filament\Forms\Components\TextInput::make('amount')->label('Nominal (Rp)')->numeric()->minValue(1)->required(),
                            ])
                            ->columns(3)
                            ->defaultItems(0)
                            ->addActionLabel('Tambah komponen'),
                    ])
                    ->action(function (array $data, $record, PayrollService $service) {
                        try {
                            $service->setComponents($record, $data['components'] ?? [], auth()->user());
                        } catch (\RuntimeException $e) {
                            \Filament\Notifications\Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        \Filament\Notifications\Notification::make()->title('Komponen gaji disimpan.')->success()->send();
                    }),
                \App\Filament\Support\DocumentActions::print('cetakPdf', 'payslip', 'Cetak')->color('gray'),
                Action::make('unduhPdf')
                    ->label('Unduh PDF')
                    ->icon(\Filament\Support\Icons\Heroicon::OutlinedArrowDownTray)
                    ->color('gray')
                    ->action(fn ($record) => app(\App\Services\Pdf\DocumentPdf::class)->payslip($record)),
            ])
            ->toolbarActions([]);
    }
}
