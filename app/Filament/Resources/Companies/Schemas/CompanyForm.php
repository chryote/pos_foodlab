<?php

namespace App\Filament\Resources\Companies\Schemas;

use App\Filament\Support\SharedCredentialSupport;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class CompanyForm
{
    public const TYPES = [
        'holding' => 'Holding',
        'produksi' => 'Produksi',
        'packing' => 'Packing',
        'pengiriman' => 'Pengiriman',
        'penjualan' => 'Penjualan',
    ];

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Identitas Perusahaan')
                ->columns(2)
                ->schema([
                    TextInput::make('code')
                        ->label('Kode')
                        ->required()
                        ->maxLength(50)
                        ->unique(table: 'companies', column: 'code', ignoreRecord: true)
                        ->dehydrateStateUsing(fn (?string $state) => $state !== null ? Str::upper(trim($state)) : null)
                        ->helperText('Kode singkat huruf kapital, mis. HOLDING, PRODUKSI, PENJUALAN.'),
                    Select::make('type')
                        ->label('Jenis PT')
                        ->options(self::TYPES)
                        ->required()
                        ->native(false)
                        ->helperText('Menentukan modul SCM dan peran staf yang sah di PT ini.'),
                    TextInput::make('name')
                        ->label('Nama Perusahaan')
                        ->required()
                        ->maxLength(255)
                        ->columnSpanFull(),
                    Toggle::make('is_active')
                        ->label('Aktif')
                        ->default(true)
                        ->helperText('Perusahaan nonaktif tetap menyimpan data historisnya.'),
                ]),

            SharedCredentialSupport::section(
                table: 'companies',
                description: 'Dipakai untuk login bersama staf perusahaan ini di /staff/login (lalu pilih akun staf).',
                usernameHelper: 'Mis. produksi.staff — kosongkan bersama password jika belum ingin mengaktifkan.'
            ),
        ]);
    }
}
