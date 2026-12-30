<?php

namespace App\Filament\Resources\Coupons\Schemas;

use App\Models\Coupon;
use App\Models\Employee;
use App\Models\Outlet;
use App\Services\Pos\CouponService;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Validation\Rule;

class CouponForm
{
    /**
     * Skema field bersama untuk modal buat dan ubah kupon.
     *
     * @return array<int, mixed>
     */
    public static function fields(bool $isEdit = false): array
    {
        return [
            TextInput::make('code')
                ->label('Kode kupon (4 angka)')
                ->default(fn (): ?string => $isEdit ? null : app(CouponService::class)->nextAvailableCode())
                ->placeholder('Contoh: 1234')
                ->helperText('Tepat 4 digit angka (0000–9999). Otomatis dibuat acak, atau isi sendiri untuk kode kustom.')
                ->required()
                ->length(4)
                ->rules(fn (?Coupon $record): array => [
                    'regex:/^\d{4}$/',
                    Rule::unique('coupons', 'code')->ignore($record?->id),
                ])
                ->extraInputAttributes([
                    'inputmode' => 'numeric',
                    'maxlength' => '4',
                    'pattern' => '[0-9]{4}',
                ]),
            TextInput::make('usage_limit')
                ->label('Kuota pakai per kupon')
                ->numeric()
                ->integer()
                ->default(1)
                ->minValue(1)
                ->placeholder('Tak terbatas')
                ->helperText(fn (Get $get): string => (bool) $get('is_daily')
                    ? 'Berapa kali kupon yang sama bisa dipakai per hari. Kosongkan untuk tak terbatas.'
                    : 'Berapa kali kode yang sama bisa dipakai sebelum kedaluwarsa. Kosongkan untuk tak terbatas.'),
            TextInput::make('max_items')
                ->label('Maks. menu per transaksi')
                ->numeric()
                ->integer()
                ->minValue(1)
                ->placeholder('Tanpa batas')
                ->helperText('Jumlah menu yang ditanggung 1x pakai kupon (mis. 4 = maks. 4 menu gratis). Kosongkan jika tanpa batas.'),
            Checkbox::make('is_daily')
                ->label('Tiap Hari')
                ->helperText('Berlaku setiap hari tanpa kedaluwarsa (dibatasi oleh kuota pakai per kupon per hari).')
                ->default(false)
                ->live(),
            $isEdit
                ? DatePicker::make('expires_on')
                    ->label('Berlaku s.d.')
                    ->default(fn (): string => now()->addDays(CouponService::DEFAULT_VALID_DAYS)->toDateString())
                    ->native(false)
                    ->required(fn (Get $get): bool => ! (bool) $get('is_daily'))
                    ->visible(fn (Get $get): bool => ! (bool) $get('is_daily'))
                : TextInput::make('days')
                    ->label('Berlaku (hari)')
                    ->numeric()
                    ->default(CouponService::DEFAULT_VALID_DAYS)
                    ->minValue(1)
                    ->maxValue(365)
                    ->required(fn (Get $get): bool => ! (bool) $get('is_daily'))
                    ->visible(fn (Get $get): bool => ! (bool) $get('is_daily')),
            Select::make('outlet_id')
                ->label('Outlet')
                ->options(fn () => Outlet::orderBy('name')->pluck('name', 'id'))
                ->placeholder('Semua outlet')
                ->native(false),
            Select::make('employee_id')
                ->label('Karyawan (Opsional)')
                ->options(fn () => Employee::query()
                    ->whereIn('employee_type', ['office', 'outlet'])
                    ->where('status', 'aktif')
                    ->whereNotNull('name')
                    ->orderBy('name')
                    ->get(['id', 'name', 'employee_type'])
                    ->mapWithKeys(fn (Employee $employee): array => [
                        $employee->id => $employee->name.' ('.ucfirst((string) $employee->employee_type).')',
                    ])
                    ->all())
                ->placeholder('Tidak ditautkan ke karyawan')
                ->searchable()
                ->preload()
                ->native(false)
                ->helperText('Opsional: pilih nama karyawan ERP (Office / Outlet) untuk melacak pemakaian kupon.'),
            Toggle::make('is_active')
                ->label('Aktif')
                ->default(true)
                ->helperText('Nonaktifkan sementara tanpa membatalkan permanen.'),
            Textarea::make('note')
                ->label('Catatan (mis. penerima / alasan)')
                ->rows(2)
                ->maxLength(200),
        ];
    }
}
