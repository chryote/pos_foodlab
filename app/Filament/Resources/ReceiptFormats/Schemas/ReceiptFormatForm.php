<?php

namespace App\Filament\Resources\ReceiptFormats\Schemas;

use App\Filament\Support\FileUploadCopy;
use App\Models\Outlet;
use App\Models\ReceiptFormat;
use App\Services\DocumentService;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Validation\ImplicitRule;

class ReceiptFormatForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Cakupan & Status')
                ->columns(2)
                ->schema([
                    Select::make('outlet_id')
                        ->label('Outlet')
                        ->options(fn (): array => Outlet::orderBy('name')->pluck('name', 'id')->all())
                        ->placeholder('Semua Outlet (Default Global)')
                        ->native(false)
                        ->searchable()
                        ->helperText('Kosongkan untuk format default global. Pilih outlet tertentu untuk menimpa bagian yang diisi.')
                        ->rules([
                            fn (?ReceiptFormat $record): ImplicitRule => new class($record) implements ImplicitRule
                            {
                                private string $errorMessage = 'Format nota untuk cakupan ini sudah ada.';

                                public function __construct(private readonly ?ReceiptFormat $record) {}

                                public function passes($attribute, $value): bool
                                {
                                    $query = ReceiptFormat::query()->when(
                                        $this->record,
                                        fn ($q) => $q->whereKeyNot($this->record->id),
                                    );

                                    $exists = blank($value)
                                        ? $query->whereNull('outlet_id')->exists()
                                        : $query->where('outlet_id', $value)->exists();

                                    if ($exists) {
                                        $this->errorMessage = blank($value)
                                            ? 'Format default global (Semua Outlet) sudah ada. Silakan ubah data yang sudah ada.'
                                            : 'Outlet ini sudah memiliki format nota khusus.';

                                        return false;
                                    }

                                    return true;
                                }

                                public function message(): string
                                {
                                    return $this->errorMessage;
                                }
                            },
                        ]),
                    Toggle::make('is_active')
                        ->label('Aktif')
                        ->default(true)
                        ->inline(false),
                ]),

            Section::make('Gambar Nota')
                ->description('Gambar dicetak pada pratinjau struk, cetak peramban, maupun printer thermal (Bluetooth/USB).')
                ->columns(2)
                ->schema([
                    FileUpload::make('header_image_path')
                        ->label('Gambar Header Nota (opsional)')
                        ->placeholder(FileUploadCopy::placeholder('gambar header nota'))
                        ->image()
                        ->maxSize(5120)
                        ->disk(fn (?ReceiptFormat $record): string => self::diskFor($record, 'receipt-headers'))
                        ->directory('receipt-headers')
                        ->visibility(fn (?ReceiptFormat $record): string => self::visibilityFor($record, 'receipt-headers'))
                        ->imageResizeMode('contain')
                        ->imageResizeTargetWidth('800')
                        ->imageResizeTargetHeight('400')
                        ->imageResizeUpscale(false)
                        ->helperText('Logo atau banner di bagian paling atas nota (di atas nama outlet). Rekomendasi ukuran: 384 × 120 px (kertas 58 mm) atau 576 × 180 px (kertas 80 mm), rasio ±3:1, format PNG/JPG kontras tinggi dengan latar putih.'),
                    FileUpload::make('qris_image_path')
                        ->label('Gambar QRIS Nota (opsional)')
                        ->placeholder(FileUploadCopy::placeholder('gambar QRIS nota'))
                        ->image()
                        ->maxSize(5120)
                        ->disk(fn (?ReceiptFormat $record): string => self::diskFor($record, 'receipt-qris'))
                        ->directory('receipt-qris')
                        ->visibility(fn (?ReceiptFormat $record): string => self::visibilityFor($record, 'receipt-qris'))
                        ->imageResizeMode('contain')
                        ->imageResizeTargetWidth('800')
                        ->imageResizeTargetHeight('800')
                        ->imageResizeUpscale(false)
                        ->helperText('Selalu dicetak di bagian bawah setiap nota (semua metode bayar). Rekomendasi ukuran: 300 × 300 px hingga 500 × 500 px (rasio 1:1 persegi), format PNG tajam dengan latar putih agar mudah dipindai.'),
                ]),

            Section::make('Teks Header & Footer')
                ->columns(2)
                ->schema([
                    TextInput::make('header_subtitle')
                        ->label('Subjudul Header (opsional)')
                        ->maxLength(120)
                        ->placeholder(ReceiptFormat::DEFAULT_SUBTITLE)
                        ->helperText('Tampil di bawah nama outlet. Kosongkan untuk memakai bawaan global / "Kopi Booth".'),
                    Textarea::make('footer_text')
                        ->label('Teks Footer Nota (opsional)')
                        ->rows(3)
                        ->maxLength(300)
                        ->placeholder(ReceiptFormat::DEFAULT_FOOTER)
                        ->helperText('Tampil di bagian bawah nota sebelum QRIS. Kosongkan untuk memakai bawaan global.'),
                ]),
        ]);
    }

    private static function diskFor(?ReceiptFormat $record, string $collection): string
    {
        return $record?->documents()->where('collection', $collection)->latest('id')->value('disk')
            ?? app(DocumentService::class)->defaultDisk();
    }

    private static function visibilityFor(?ReceiptFormat $record, string $collection): string
    {
        $documents = app(DocumentService::class);
        $visibility = $record?->documents()->where('collection', $collection)->latest('id')->value('visibility');

        return $visibility ?? $documents->resolveVisibility($documents->defaultDisk());
    }
}
