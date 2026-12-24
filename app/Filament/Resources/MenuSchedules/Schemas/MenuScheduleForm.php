<?php

namespace App\Filament\Resources\MenuSchedules\Schemas;

use App\Models\MenuSchedule;
use App\Models\Product;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class MenuScheduleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Pengaturan Menu Berjangka')
                ->description('Menu yang diatur di sini otomatis bertanda "Habis" dan tidak bisa diklik/dibeli di seluruh outlet pada jam yang ditentukan (pengaturan global).')
                ->columns(2)
                ->schema([
                    Select::make('product_id')
                        ->label('Menu')
                        ->options(fn (?MenuSchedule $record): array => Product::query()
                            ->with('category')
                            ->where(function ($query) use ($record): void {
                                $query->where('is_active', true)
                                    ->when($record?->product_id, fn ($sub, $id) => $sub->orWhereKey($id));
                            })
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(fn (Product $product): array => [
                                $product->id => $product->category ? "{$product->name} ({$product->category->name})" : $product->name,
                            ])
                            ->all())
                        ->searchable()
                        ->preload()
                        ->native(false)
                        ->required()
                        ->helperText('Pilih menu yang akan otomatis berstatus "Habis" pada jadwal ini.'),
                    Toggle::make('is_active')
                        ->label('Aktif')
                        ->default(true)
                        ->inline(false)
                        ->helperText('Nonaktifkan sementara tanpa menghapus aturan jadwal.'),
                    TimePicker::make('unavailable_from')
                        ->label('Tidak tersedia mulai pukul (WIB)')
                        ->seconds(false)
                        ->native(true)
                        ->required()
                        ->helperText('Contoh: 15:00 berarti mulai pukul 15:00 WIB menu tidak dapat dibeli.'),
                    TimePicker::make('unavailable_until')
                        ->label('Sampai pukul (opsional, WIB)')
                        ->seconds(false)
                        ->native(true)
                        ->nullable()
                        ->rule(fn (Get $get): Closure => function (string $attribute, $value, Closure $fail) use ($get): void {
                            if (blank($value)) {
                                return;
                            }

                            $from = substr((string) $get('unavailable_from'), 0, 5);
                            $until = substr((string) $value, 0, 5);

                            if ($from !== '' && $from === $until) {
                                $fail('Jam selesai tidak boleh sama dengan jam mulai.');
                            }
                        })
                        ->helperText('Kosongkan jika menu tetap habis mulai jam di atas sampai akhir hari (23:59 WIB).'),
                    CheckboxList::make('days_of_week')
                        ->label('Hari berlaku (opsional)')
                        ->options(MenuSchedule::DAY_LABELS)
                        ->columns(4)
                        ->columnSpanFull()
                        ->helperText('Kosongkan semua centang agar berlaku setiap hari.'),
                    TextInput::make('note')
                        ->label('Catatan / Alasan (opsional)')
                        ->maxLength(255)
                        ->placeholder('Mis. Menu pagi, habis mulai pukul 15:00')
                        ->columnSpanFull(),
                ]),
        ]);
    }
}
