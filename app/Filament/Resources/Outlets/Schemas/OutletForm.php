<?php

namespace App\Filament\Resources\Outlets\Schemas;

use App\Filament\Support\SharedCredentialSupport;
use App\Models\Company;
use App\Models\Outlet;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class OutletForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Identitas Outlet')
                ->columns(2)
                ->schema([
                    Select::make('company_id')
                        ->label('Perusahaan (PT)')
                        ->options(fn () => Company::where('type', 'penjualan')->orderBy('name')->pluck('name', 'id'))
                        ->default(fn () => Company::where('type', 'penjualan')->value('id'))
                        ->required()
                        ->native(false),
                    TextInput::make('name')
                        ->label('Nama Outlet')
                        ->required()
                        ->maxLength(255)
                        ->unique(table: 'outlets', column: 'name', ignoreRecord: true)
                        ->helperText('Dipakai juga sebagai awalan username kredensial harian kasir.'),
                    TextInput::make('address')
                        ->label('Alamat')
                        ->maxLength(255)
                        ->columnSpanFull(),
                    TextInput::make('modal_awal')
                        ->label('Modal Awal Outlet')
                        ->numeric()
                        ->prefix('Rp')
                        ->minValue(0)
                        ->nullable()
                        ->helperText('Jika diisi, shift kasir langsung memakai nominal ini. Jika dikosongkan, kasir diminta mencatat modal satu kali saat shift pertama, lalu otomatis memakai modal dari tutup shift.'),
                    Toggle::make('is_active')
                        ->label('Aktif')
                        ->default(true)
                        ->helperText('Outlet nonaktif tidak menerima transaksi baru, riwayat tetap utuh.'),
                ]),

            SharedCredentialSupport::section(
                table: 'outlets',
                description: 'Dipakai untuk login bersama di /pos/login tanpa perlu menjalankan perintah artisan.',
                usernameHelper: 'Mis. kotabaru.pos — kosongkan bersama password jika belum ingin mengaktifkan.'
            ),

            Section::make('PIN Outlet')
                ->description('PIN 6 digit khusus outlet ini untuk verifikasi saat login POS (/pos/login).')
                ->columns(2)
                ->schema([
                    TextInput::make('outlet_pin')
                        ->label('PIN Outlet (6 Digit)')
                        ->password()
                        ->revealable()
                        ->inputMode('numeric')
                        ->maxLength(6)
                        ->rule('digits:6')
                        ->placeholder(fn (?Outlet $record): string => $record?->pin_hash ? '•••••• (sudah diatur)' : 'Belum diatur')
                        ->helperText(fn (?Outlet $record): string => $record?->pin_hash
                            ? 'Kosongkan jika tidak ingin mengubah PIN outlet yang sudah ada, atau gunakan tombol Putar PIN di tabel.'
                            : 'Opsional saat membuat outlet. Anda juga dapat menekan Generate PIN di daftar Outlet.'),
                ]),
        ]);
    }
}
