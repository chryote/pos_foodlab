<?php

namespace App\Filament\Resources\OutletNeeds\Schemas;

use App\Models\ExpenseCategory;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class OutletNeedForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Detail Kebutuhan Outlet')
                ->description('Daftar kebutuhan operasional non-stok yang bisa dibeli outlet tanpa masuk hitungan stok / closing stock.')
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label('Nama item')
                        ->required()
                        ->maxLength(150)
                        ->unique(table: 'outlet_needs', column: 'name', ignoreRecord: true)
                        ->helperText('Contoh: Gunting, Lakban, Sapu, Baterai.'),
                    TextInput::make('unit')
                        ->label('Satuan')
                        ->required()
                        ->maxLength(30)
                        ->default('pcs')
                        ->helperText('Mis. pcs, unit, pack, botol, roll.'),
                    Select::make('expense_category_id')
                        ->label('Kategori pengeluaran default (opsional)')
                        ->options(fn (): array => ExpenseCategory::activeManual()->pluck('name', 'id')->all())
                        ->native(false)
                        ->searchable()
                        ->nullable()
                        ->helperText('Otomatis terisi saat kasir memilih item ini di POS.'),
                    TextInput::make('sort_order')
                        ->label('Urutan tampil')
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->default(0),
                    Toggle::make('is_active')
                        ->label('Aktif')
                        ->default(true)
                        ->helperText('Item nonaktif tidak tampil di form POS baru, riwayat tetap utuh.'),
                ]),
        ]);
    }
}
