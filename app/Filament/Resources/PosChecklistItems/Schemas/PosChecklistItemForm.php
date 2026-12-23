<?php

namespace App\Filament\Resources\PosChecklistItems\Schemas;

use App\Models\PosChecklistItem;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class PosChecklistItemForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Detail Item Checklist')
                ->description('Item ini tampil pada layar "Checklist Sebelum Buka Booth" saat kasir login di semua outlet.')
                ->columns(2)
                ->schema([
                    TextInput::make('label')
                        ->label('Teks checklist')
                        ->required()
                        ->maxLength(255)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (Set $set, Get $get, ?string $state, string $operation): void {
                            if ($operation === 'create' && blank($get('key')) && filled($state)) {
                                $set('key', (string) Str::of($state)->slug('_')->limit(50, ''));
                            }
                        })
                        ->helperText('Teks instruksi yang dibaca dan dicentang kasir (mis. Bersihkan meja & area booth).'),
                    TextInput::make('key')
                        ->label('Kode item')
                        ->required(fn (string $operation): bool => $operation === 'edit')
                        ->maxLength(60)
                        ->alphaDash()
                        ->unique(table: 'pos_checklist_items', column: 'key', ignoreRecord: true)
                        ->disabled(fn (?PosChecklistItem $record): bool => $record?->isUsedInShifts() ?? false)
                        ->dehydrated()
                        ->helperText('Huruf kecil, angka, garis bawah/hubung. Otomatis dibuat dari teks bila dikosongkan; terkunci bila sudah dipakai riwayat shift.'),
                    TextInput::make('sort_order')
                        ->label('Urutan tampil')
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->default(0),
                    Toggle::make('is_active')
                        ->label('Aktif')
                        ->default(true)
                        ->helperText('Item nonaktif disembunyikan dari layar checklist kasir di seluruh outlet.'),
                ]),
        ]);
    }
}
