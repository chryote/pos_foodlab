<?php

namespace App\Filament\Resources\Employees\Schemas;

use App\Models\Company;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class EmployeeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('user_id')
                    ->label('Pegawai')
                    ->relationship(
                        name: 'user',
                        titleAttribute: 'name',
                        // Pilihan dibatasi ke user yang BELUM jadi pegawai — tapi
                        // saat edit, user yang sudah terpasang di record ini tetap
                        // harus muncul (bukan cuma daftar "yang belum").
                        modifyQueryUsing: fn ($query, $record) => $record
                            ? $query
                            : $query->whereDoesntHave('employee'),
                    )
                    ->searchable()
                    ->preload()
                    ->required()
                    ->disabledOn('edit'),
                Select::make('company_id')
                    ->label('PT')
                    ->options(fn () => Company::orderBy('name')->pluck('name', 'id'))
                    ->searchable()
                    ->required(),
                Radio::make('jenis_kelamin')
                    ->label('Jenis Kelamin')
                    ->options(['L' => 'Laki-laki', 'P' => 'Perempuan'])
                    ->inline(),
                TextInput::make('no_hp')
                    ->label('Nomor HP')
                    ->tel()
                    ->maxLength(20),
                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->maxLength(255),
                Select::make('employment_type')
                    ->label('Jenis Kepegawaian')
                    ->options(['tetap' => 'Tetap', 'paruh_waktu' => 'Paruh Waktu'])
                    ->required(),
                TextInput::make('base_salary')
                    ->label('Gaji Pokok')
                    ->prefix('Rp')
                    ->numeric()
                    ->minValue(0)
                    ->required(),
                DatePicker::make('joined_at')
                    ->label('Tanggal Bergabung')
                    ->required(),
                DatePicker::make('ended_at')
                    ->label('Tanggal Berhenti (kalau ada)'),
                Select::make('status')
                    ->label('Status')
                    ->options(['aktif' => 'Aktif', 'nonaktif' => 'Nonaktif'])
                    ->default('aktif')
                    ->required(),
            ]);
    }
}
