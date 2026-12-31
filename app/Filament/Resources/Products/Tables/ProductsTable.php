<?php

namespace App\Filament\Resources\Products\Tables;

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Support\Idr;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\DocumentService;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ProductsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['brand', 'category', 'ingredients.ingredient', 'documents'])->orderByDesc('is_active')->orderBy('category_id')->orderBy('name'))
            ->persistFiltersInSession(false)
            ->paginated([25, 50, 100])->defaultPaginationPageOption(25)
            ->columns([
                ImageColumn::make('photo_path')
                    ->label('Foto')
                    ->disk(fn (Product $record): string => $record->documents->sortByDesc('id')->first()?->disk ?? app(DocumentService::class)->defaultDisk())
                    ->visibility(function (Product $record): string {
                        $documents = app(DocumentService::class);

                        return $record->documents->sortByDesc('id')->first()?->visibility
                            ?? $documents->resolveVisibility($documents->defaultDisk());
                    })
                    ->imageHeight(44)
                    ->square()
                    ->placeholder('—'),
                TextColumn::make('name')->label('Menu')->searchable()->weight('bold'),
                TextColumn::make('brand.name')->label('Brand')->badge()->color('info')->placeholder('—')->sortable(),
                TextColumn::make('category.name')->label('Kategori')->badge()->color('gray'),
                TextColumn::make('price')->label('Harga')->formatStateUsing(fn ($state) => Idr::format($state)),
                TextColumn::make('cost')->label('Biaya bahan')->state(fn ($record) => $record->recipeCost())->formatStateUsing(fn ($state) => Idr::format($state)),
                TextColumn::make('margin')->label('Margin')->badge()
                    ->state(fn ($record) => $record->marginPercent())
                    ->formatStateUsing(fn ($state) => $state === null ? '—' : round($state).'%')
                    ->color(fn ($state) => $state === null ? 'gray' : ($state < config('menu.min_margin') ? 'danger' : ($state < config('menu.warn_margin') ? 'warning' : 'success'))),
                TextColumn::make('recipe_lines')->label('Bahan')->state(fn ($record) => $record->ingredients->count().' bahan')->color('gray'),
                TextColumn::make('is_active')->label('Status')->badge()
                    ->formatStateUsing(fn ($state) => $state ? 'Aktif' : 'Nonaktif')
                    ->color(fn ($state) => $state ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('brand_id')->label('Brand')->relationship('brand', 'name'),
                SelectFilter::make('category_id')->label('Kategori')->options(fn () => ProductCategory::orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('is_active')->label('Status')->options([1 => 'Aktif', 0 => 'Nonaktif']),
                Filter::make('margin_rendah')->label('Margin rendah (perlu perhatian)')->toggle()
                    ->query(fn ($query) => $query->whereRaw('(select coalesce(sum(pi.qty_per_unit * if(i.transfer_price > 0, i.transfer_price, i.cost_per_unit)), 0) from product_ingredients pi join ingredients i on i.id = pi.ingredient_id where pi.product_id = products.id) > products.price * ?', [1 - config('menu.warn_margin') / 100])),
            ])
            ->recordActions([
                EditAction::make()->label('Ubah')->visible(fn ($record) => ProductResource::canEdit($record)),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedBeaker)
            ->emptyStateHeading('Belum ada menu')
            ->emptyStateDescription('Tambahkan menu beserta resepnya agar bisa dijual di kasir.');
    }
}
