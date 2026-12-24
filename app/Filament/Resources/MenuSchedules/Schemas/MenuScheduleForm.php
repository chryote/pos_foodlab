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
                ->description('Atur Jam Tersedia menu secara global di seluruh outlet. Di luar jam tersebut, menu otomatis bertanda "Tidak Dapat Dijual" dan tidak bisa diklik/dibeli.')
                ->columns(2)
                ->schema([
                    Select::make('product_id')
                        ->label('Menu')
                        ->options(fn (?MenuSchedule $record): array => Product::query()
                            ->with('category')
                            ->where('is_active', true)
                            ->whereDoesntHave('schedules', function ($sub) use ($record): void {
                                $sub->when($record, fn ($q) => $q->whereKeyNot($record->id));
                            })
                            ->when($record?->product_id, fn ($query, int $productId) => $query->orWhereKey($productId))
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
                        ->unique(table: 'menu_schedules', column: 'product_id', ignoreRecord: true)
                        ->validationMessages([
                            'unique' => 'Menu ini sudah memiliki jadwal Menu Berjangka. Ubah data yang sudah ada.',
                        ])
                        ->helperText('Menu yang sudah memiliki jadwal Menu Berjangka (aktif maupun nonaktif) tidak ditampilkan lagi di daftar ini.'),
                    Toggle::make('is_active')
                        ->label('Aktif')
                        ->default(true)
                        ->inline(false)
                        ->helperText('Nonaktifkan sementara tanpa menghapus aturan jam tersedia.'),
                    TimePicker::make('available_from')
                        ->label('Tersedia mulai pukul (WIB)')
                        ->seconds(false)
                        ->native(true)
                        ->required()
                        ->helperText('Contoh: 06:00 berarti menu mulai dapat dibeli pukul 06:00 WIB.'),
                    TimePicker::make('available_until')
                        ->label('Tersedia sampai pukul (WIB)')
                        ->seconds(false)
                        ->native(true)
                        ->required()
                        ->rule(fn (Get $get): Closure => function (string $attribute, $value, Closure $fail) use ($get): void {
                            if (blank($value)) {
                                return;
                            }

                            $from = substr((string) $get('available_from'), 0, 5);
                            $until = substr((string) $value, 0, 5);

                            if ($from !== '' && $from === $until) {
                                $fail('Jam selesai tidak boleh sama dengan jam mulai.');
                            }
                        })
                        ->helperText('Contoh: 15:00 berarti mulai pukul 15:00 WIB menu otomatis berstatus "Tidak Dapat Dijual".'),
                    CheckboxList::make('days_of_week')
                        ->label('Hari tersedia (opsional)')
                        ->options(MenuSchedule::DAY_LABELS)
                        ->columns(4)
                        ->columnSpanFull()
                        ->helperText('Kosongkan semua centang agar Jam Tersedia berlaku setiap hari.'),
                    TextInput::make('note')
                        ->label('Catatan / Alasan (opsional)')
                        ->maxLength(255)
                        ->placeholder('Mis. Menu pagi, hanya tersedia pukul 06:00 - 15:00')
                        ->columnSpanFull(),
                ]),
        ]);
    }
}
