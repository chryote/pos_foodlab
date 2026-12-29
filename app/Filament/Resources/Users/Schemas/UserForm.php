<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Models\Company;
use App\Models\Outlet;
use App\Services\Sdm\UserAdministrationService as Svc;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Data akun')
                ->description('Username dipakai untuk login. Password sementara dibuat otomatis saat akun disimpan dan hanya ditampilkan sekali.')
                ->columns(2)
                ->schema([
                    TextInput::make('name')->label('Nama lengkap')->required()->maxLength(255),
                    TextInput::make('username')
                        ->label('Username')
                        ->required()
                        ->minLength(3)
                        ->maxLength(50)
                        ->regex('/^[a-z0-9._-]+$/')
                        ->validationMessages(['regex' => 'Hanya huruf kecil, angka, titik, garis bawah, atau strip.'])
                        ->unique(table: 'users', column: 'username', ignoreRecord: true)
                        ->helperText('Huruf kecil tanpa spasi, mis. siti.aminah'),
                    TextInput::make('email')->label('Email (opsional)')->email()->maxLength(255)->unique(table: 'users', column: 'email', ignoreRecord: true),
                ]),

            Section::make('Peran panel (back-office)')
                ->description('Menentukan menu dan data yang bisa dibuka di panel. Tiap peran hanya sah di jenis PT-nya.')
                ->schema([
                    Repeater::make('company_roles')
                        ->label('')
                        ->schema([
                            Select::make('role')
                                ->label('Peran')
                                ->options(Svc::COMPANY_ROLES)
                                ->required()
                                ->live()
                                ->native(false),
                            Select::make('company_id')
                                ->label('PT')
                                ->options(function (Get $get) {
                                    $role = Svc::ROLE_COMPANY_TYPE[$get('role')] ?? null;

                                    return $role
                                        ? Company::query()->forOperationalRole($role)->orderBy('name')->pluck('name', 'id')
                                        : [];
                                })
                                ->required()
                                ->native(false)
                                ->helperText('Pilihan PT menyesuaikan peran.'),
                        ])
                        ->columns(2)
                        ->addActionLabel('Tambah peran panel')
                        ->defaultItems(0)
                        ->reorderable(false),
                ]),

            Section::make('Peran di aplikasi kasir (outlet)')
                ->description('Menentukan outlet tempat kasir bekerja di aplikasi POS.')
                ->collapsible()
                ->schema([
                    Repeater::make('outlet_roles')
                        ->label('')
                        ->schema([
                            Select::make('role')->label('Peran')->options(Svc::OUTLET_ROLES)->required()->native(false),
                            Select::make('outlet_id')->label('Outlet')->options(fn () => Outlet::orderBy('name')->pluck('name', 'id'))->required()->native(false),
                            Select::make('shift')->label('Shift')->options(Svc::OUTLET_SHIFTS)->required()->native(false),
                        ])
                        ->columns(3)
                        ->addActionLabel('Tambah peran outlet')
                        ->defaultItems(0)
                        ->reorderable(false),
                ]),
        ]);
    }
}
