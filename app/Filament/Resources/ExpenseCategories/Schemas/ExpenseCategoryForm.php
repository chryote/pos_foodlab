<?php

namespace App\Filament\Resources\ExpenseCategories\Schemas;

use App\Models\ExpenseCategory;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class ExpenseCategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Detail Kategori')
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label('Nama kategori')
                        ->required()
                        ->maxLength(100)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (Set $set, Get $get, ?string $state, string $operation): void {
                            if ($operation === 'create' && blank($get('key')) && filled($state)) {
                                $set('key', (string) Str::of($state)->slug('_')->limit(30, ''));
                            }
                        })
                        ->helperText('Label yang tampil di layar kasir dan laporan (mis. Peralatan Outlet).'),
                    TextInput::make('key')
                        ->label('Kode kategori')
                        ->required()
                        ->maxLength(30)
                        ->alphaDash()
                        ->notIn(ExpenseCategory::RESERVED_KEYS)
                        ->unique(table: 'expense_categories', column: 'key', ignoreRecord: true)
                        ->disabled(fn (?ExpenseCategory $record): bool => $record?->isUsedInExpenses() ?? false)
                        ->dehydrated()
                        ->helperText('Huruf kecil, angka, garis bawah/hubung. Terkunci bila sudah dipakai transaksi.'),
                    TextInput::make('sort_order')
                        ->label('Urutan tampil')
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->default(0),
                    Toggle::make('is_active')
                        ->label('Aktif')
                        ->default(true)
                        ->helperText('Kategori nonaktif disembunyikan dari form kasir baru, riwayat tetap terbaca.'),
                ]),
        ]);
    }
}
