<?php

namespace App\Filament\Resources\Ingredients\Schemas;

use App\Models\Brand;
use App\Models\Ingredient;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class IngredientForm
{
    public const CATEGORIES = ['Bahan baku', 'Produk antara', 'Kemasan', 'Operasional'];

    public const COST_GROUPS = [
        'hpp' => 'HPP',
        'biaya_operasional' => 'Biaya Operasional',
    ];

    public const UNITS = ['unit' => 'unit'];

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Identitas')
                ->columns(2)
                ->schema([
                    TextInput::make('code')->label('Kode item')->required()->maxLength(20)
                        ->unique(ignoreRecord: true)->helperText('Contoh: RM-COF-002, PK-CUP-016'),
                    TextInput::make('name')->label('Nama item')->required()->maxLength(255),
                    Select::make('brand_id')->label('Brand')->required()->native(false)->searchable()->preload()
                        ->options(fn (?Ingredient $record): array => Brand::query()
                            ->where('is_active', true)
                            ->when($record?->brand_id, fn ($q, $id) => $q->orWhereKey($id))
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all()),
                    Select::make('category')->label('Kategori')->required()->native(false)
                        ->options(array_combine(self::CATEGORIES, self::CATEGORIES)),
                    Select::make('cost_group')->label('Kelompok biaya')->required()->native(false)
                        ->options(self::COST_GROUPS)->default('hpp')
                        ->helperText('Tentukan apakah item ini masuk perhitungan HPP atau Biaya Operasional.'),
                    TextInput::make('item_form')->label('Bentuk')->maxLength(255)->helperText('Mis. Sachet, Botol, Pack'),
                    Toggle::make('is_active')->label('Aktif')->default(true)
                        ->helperText('Item nonaktif tidak muncul di form baru, riwayat tetap utuh.'),
                    Toggle::make('outlet_purchasable')->label('Boleh dibeli outlet sendiri')
                        ->helperText('Hanya untuk stok habis atau darurat. Item ini muncul di Stock Kecil kasir.'),
                ]),

            Section::make('Satuan')
                ->description('Stok, resep, dan semua hitungan memakai satuan stok. Satuan beli hanya informasi pembelian.')
                ->columns(2)
                ->hidden()
                ->schema([
                    Select::make('unit')->label('Satuan stok')->required()->native(false)->options(self::UNITS)->default('unit'),
                    TextInput::make('purchase_uom')->label('Satuan beli')->maxLength(255)->helperText('Mis. pack, karton, botol'),
                    TextInput::make('purchase_conversion')->label('Isi per satuan beli (dalam satuan stok)')
                        ->numeric()->minValue(0)->helperText('Mis. 1 case = 600 unit → 600. Kosongkan bila belum dikonfirmasi.'),
                    TextInput::make('net_content')->label('Isi bersih per kemasan')->numeric()->minValue(0),
                    TextInput::make('net_content_uom')->label('Satuan isi bersih')->maxLength(10),
                    Toggle::make('needs_confirmation')->label('Perlu konfirmasi klien')
                        ->helperText('Isi kemasan / konversi belum pasti.'),
                ]),

            Section::make('Batas stok outlet')
                ->description('Batas ini berlaku sama untuk semua outlet. Kosongkan keduanya jika belum ditentukan.')
                ->columns(2)
                ->schema([
                    TextInput::make('min_stock_qty')->label('Stok minimum')
                        ->numeric()->minValue(0)->maxValue(9999999999.9999)
                        ->rules(['nullable', 'required_with:data.max_stock_qty'])
                        ->helperText('Jika stok outlet turun di bawah batas ini, item ditandai menipis.'),
                    TextInput::make('max_stock_qty')->label('Stok maksimum')
                        ->numeric()->minValue(0)->maxValue(9999999999.9999)
                        ->rules(['nullable', 'required_with:data.min_stock_qty', 'gt:data.min_stock_qty'])
                        ->helperText('Target pengisian ulang; harus lebih besar daripada stok minimum.'),
                ]),

            Section::make('Batch & kedaluwarsa')
                ->columns(2)
                ->hidden()
                ->schema([
                    Toggle::make('track_batch')->label('Catat nomor batch'),
                    Toggle::make('track_expiry')->label('Catat tanggal kedaluwarsa'),
                    TextInput::make('shelf_life_days')->label('Masa simpan default (hari)')
                        ->numeric()->minValue(1)->maxValue(3650)
                        ->helperText('Dipakai mengisi tanggal kedaluwarsa otomatis saat produksi. Kosongkan bila tidak kedaluwarsa.'),
                ]),

            Section::make('Pengadaan & biaya')
                ->columns(2)
                ->hidden()
                ->schema([
                    TextInput::make('transfer_price')->label('Harga serah ke outlet per satuan stok (Rp)')->numeric()->minValue(0)->default(0)
                        ->helperText('Harga yang dibayar outlet ke PT Produksi. Dikunci di PO/invoice saat dibuat, jadi perubahan tidak mengubah dokumen lama. Dasar HPP outlet.'),
                    TextInput::make('cost_per_unit')->label('Biaya produksi per satuan stok (estimasi, Rp)')->numeric()->minValue(0)->default(0)
                        ->helperText('Estimasi biaya PT Produksi — dasar nilai susut (dimusnahkan, dibuang, kedaluwarsa) sampai modul bahan mentah aktif.'),
                    Textarea::make('notes')->label('Catatan')->columnSpanFull()->rows(2),
                ]),
        ]);
    }
}
