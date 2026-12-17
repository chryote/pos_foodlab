<?php

namespace App\Filament\Resources\PayrollPeriods\Pages;

use App\Filament\Resources\PayrollPeriods\PayrollPeriodResource;
use App\Models\Company;
use App\Services\Sdm\PayrollService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use RuntimeException;

class ListPayrollPeriods extends ListRecords
{
    protected static string $resource = PayrollPeriodResource::class;

    /**
     * Reuse PayrollService::generate() apa adanya — logic hitung kehadiran &
     * gaji tidak ditulis ulang, Filament cuma jadi lapisan form/UI baru.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate')
                ->label('Generate Slip Gaji')
                ->modalHeading('Generate Slip Gaji')
                ->modalDescription('Hitung ulang kehadiran & buat slip gaji untuk semua pegawai aktif di PT terpilih. Bisa dijalankan berulang selama periode masih draft.')
                ->schema([
                    Select::make('company_id')
                        ->label('PT')
                        ->options(fn () => Company::orderBy('name')->pluck('name', 'id'))
                        ->required(),
                    DatePicker::make('period_month')
                        ->label('Bulan')
                        ->displayFormat('F Y')
                        ->default(now()->startOfMonth())
                        ->required(),
                ])
                ->modalSubmitActionLabel('Generate')
                ->modalCancelActionLabel('Batal')
                ->action(function (array $data, PayrollService $service) {
                    try {
                        $service->generate(Company::findOrFail($data['company_id']), $data['period_month']);
                    } catch (RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()->title('Slip gaji berhasil digenerate.')->success()->send();
                }),
        ];
    }
}
