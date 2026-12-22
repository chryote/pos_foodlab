<?php

namespace App\Filament\Resources\OutletNeeds\Tables;

use App\Filament\Support\AdminPusatAccess;
use App\Models\ExpenseCategory;
use App\Models\OutletNeed;
use App\Services\ActivityLogger;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class OutletNeedsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->modifyQueryUsing(fn ($query) => $query->with('expenseCategory:id,name')->withCount('expenseOutletNeeds'))
            ->columns([
                TextColumn::make('name')->label('Nama item')->searchable()->sortable()->wrap(),
                TextColumn::make('unit')->label('Satuan'),
                TextColumn::make('expenseCategory.name')->label('Kategori default')->badge()->placeholder('—'),
                TextColumn::make('sort_order')->label('Urutan')->alignCenter()->sortable(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->filters([
                SelectFilter::make('expense_category_id')
                    ->label('Kategori default')
                    ->options(fn (): array => ExpenseCategory::query()->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all()),
                TernaryFilter::make('is_active')
                    ->label('Status')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (OutletNeed $record): bool => AdminPusatAccess::check() && $record->expense_outlet_needs_count === 0)
                    ->after(fn (OutletNeed $record) => ActivityLogger::log('settings.outlet_need_deleted', "Menghapus kebutuhan outlet {$record->name}", $record)),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedWrenchScrewdriver)
            ->emptyStateHeading('Belum ada kebutuhan outlet')
            ->emptyStateDescription('Tambahkan item kebutuhan non-stok (seperti gunting atau perlengkapan) agar bisa dipilih kasir.');
    }
}
