<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Filament\Support\FileUploadCopy;
use App\Filament\Support\Idr;
use App\Models\Brand;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\DocumentService;
use Closure;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class ProductForm
{
    /** Biaya bahan dari baris resep yang sedang diisi (harga serah, jatuh ke biaya produksi). */
    public static function costOf(?array $lines): float
    {
        $lines = collect($lines)->filter(fn ($l) => filled($l['ingredient_id'] ?? null) && is_numeric($l['qty_per_unit'] ?? null));
        $ingredients = Ingredient::whereIn('id', $lines->pluck('ingredient_id'))->get()->keyBy('id');

        return (float) $lines->sum(function ($l) use ($ingredients) {
            $i = $ingredients[$l['ingredient_id']] ?? null;
            if (! $i) {
                return 0;
            }
            $price = (float) $i->transfer_price > 0 ? (float) $i->transfer_price : (float) $i->cost_per_unit;

            return (float) $l['qty_per_unit'] * $price;
        });
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Menu')
                ->columns(2)
                ->schema([
                    TextInput::make('name')->label('Nama menu')->required()->maxLength(120)->unique(ignoreRecord: true),
                    Select::make('brand_id')->label('Brand')->required()->native(false)->searchable()->preload()->live()
                        ->options(fn (?Product $record): array => Brand::query()
                            ->where('is_active', true)
                            ->when($record?->brand_id, fn ($q, $id) => $q->orWhereKey($id))
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                            $brandId = filled($state) ? (int) $state : null;
                            $rows = $get('ingredients');
                            if (! is_array($rows)) {
                                return;
                            }

                            $validIds = $brandId !== null
                                ? Ingredient::where('brand_id', $brandId)->pluck('id')->all()
                                : [];

                            $updated = [];
                            foreach ($rows as $key => $row) {
                                $ingId = isset($row['ingredient_id']) && filled($row['ingredient_id'])
                                    ? (int) $row['ingredient_id']
                                    : null;
                                if ($ingId !== null && ! in_array($ingId, $validIds, true)) {
                                    $row['ingredient_id'] = null;
                                }
                                $updated[$key] = $row;
                            }
                            $set('ingredients', $updated);
                        }),
                    Select::make('category_id')->label('Kategori')->required()->native(false)
                        ->options(fn () => ProductCategory::orderBy('name')->pluck('name', 'id'))
                        ->createOptionForm([TextInput::make('name')->label('Nama kategori')->required()->maxLength(80)])
                        ->createOptionUsing(fn (array $data) => ProductCategory::create($data)->id),
                    TextInput::make('price')->label('Harga jual (Rp)')->numeric()->minValue(1000)->required()->live(onBlur: true),
                    Toggle::make('is_active')->label('Aktif (tampil di kasir)')->default(true)->inline(false),
                    FileUpload::make('photo_path')
                        ->label('Foto menu (opsional)')
                        ->placeholder(FileUploadCopy::placeholder('foto menu'))
                        ->image()
                        ->maxSize(5120)
                        ->disk(fn (?Product $record): string => $record?->documents()->latest('id')->value('disk') ?? app(DocumentService::class)->defaultDisk())
                        ->directory('products')
                        ->visibility(function (?Product $record): string {
                            $documents = app(DocumentService::class);
                            $visibility = $record?->documents()->latest('id')->value('visibility');

                            return $visibility ?? $documents->resolveVisibility($documents->defaultDisk());
                        })
                        ->imageResizeMode('contain')
                        ->imageResizeTargetWidth((string) config('documents.image_max_side', 1600))
                        ->imageResizeTargetHeight((string) config('documents.image_max_side', 1600))
                        ->imageResizeUpscale(false)
                        ->columnSpanFull(),
                ]),

            Section::make('Resep per 1 porsi')
                ->description('Bahan yang berkurang dari stok outlet setiap menu ini terjual. Menu tanpa resep tidak mengurangi stok apa pun.')
                ->schema([
                    Repeater::make('ingredients')
                        ->relationship()
                        ->label('Bahan')
                        ->minItems(1)
                        ->defaultItems(1)
                        ->addActionLabel('Tambah bahan')
                        ->live()
                        ->columns(2)
                        ->schema([
                            Select::make('ingredient_id')->label('Bahan')->required()->native(false)->searchable()->live()->distinct()
                                ->options(function (Get $get): array {
                                    $brandId = $get('../../brand_id');
                                    if (blank($brandId)) {
                                        return [];
                                    }

                                    return Ingredient::where('is_active', true)
                                        ->where('brand_id', (int) $brandId)
                                        ->orderBy('name')
                                        ->pluck('name', 'id')
                                        ->all();
                                })
                                ->helperText(fn (Get $get): ?string => blank($get('../../brand_id')) ? 'Pilih brand menu terlebih dahulu.' : null)
                                ->rule(fn (Get $get): Closure => function (string $attribute, $value, Closure $fail) use ($get): void {
                                    if (blank($value)) {
                                        return;
                                    }

                                    $brandId = $get('../../brand_id');
                                    if (blank($brandId)) {
                                        $fail('Pilih brand menu terlebih dahulu.');

                                        return;
                                    }

                                    $ingredientBrandId = Ingredient::whereKey((int) $value)->value('brand_id');
                                    if ((int) $ingredientBrandId !== (int) $brandId) {
                                        $fail('Item harus berasal dari brand yang sama dengan resep.');
                                    }
                                }),
                            TextInput::make('qty_per_unit')->label('Takaran')->numeric()->minValue(0.0001)->required()->live(onBlur: true)
                                ->suffix(fn (Get $get) => Ingredient::whereKey($get('ingredient_id'))->value('unit')),
                        ]),
                    Placeholder::make('hpp')->label('Biaya bahan & margin')
                        ->content(function (Get $get) {
                            $cost = self::costOf($get('ingredients'));
                            $price = (float) $get('price');
                            $margin = $price > 0 ? round(($price - $cost) / $price * 100) : null;
                            $tone = $margin === null ? '' : ($margin < config('menu.min_margin') ? 'color:#b91c1c' : ($margin < config('menu.warn_margin') ? 'color:#b45309' : 'color:#15803d'));

                            return new HtmlString('Biaya bahan <strong>'.e(Idr::format($cost)).'</strong> per porsi'
                                .($margin === null ? '' : ' · margin <strong style="'.$tone.'">'.$margin.'%</strong>'
                                    .($margin < config('menu.min_margin') ? ' — harga terlalu rendah (di bawah '.config('menu.min_margin').'%)' : '')));
                        }),
                ]),
        ]);
    }
}
