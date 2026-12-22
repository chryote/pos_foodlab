<?php

namespace App\Filament\Resources\ExpenseCategories\Tables;

use App\Filament\Support\AdminPusatAccess;
use App\Models\ExpenseCategory;
use App\Services\ActivityLogger;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class ExpenseCategoriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->modifyQueryUsing(fn ($query) => $query->withCount('outletNeeds'))
            ->columns([
                TextColumn::make('name')->label('Nama kategori')->searchable()->sortable(),
                TextColumn::make('key')->label('Kode')->fontFamily('mono')->searchable()->sortable(),
                TextColumn::make('outlet_needs_count')->label('Kebutuhan terkait')->alignCenter(),
                TextColumn::make('sort_order')->label('Urutan')->alignCenter()->sortable(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Status')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (ExpenseCategory $record): bool => AdminPusatAccess::check() && ! $record->isUsedInExpenses() && ! $record->outletNeeds()->exists())
                    ->after(fn (ExpenseCategory $record) => ActivityLogger::log('settings.expense_category_deleted', "Menghapus kategori pengeluaran {$record->name} ({$record->key})", $record)),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedTag)
            ->emptyStateHeading('Belum ada kategori pengeluaran')
            ->emptyStateDescription('Tambahkan kategori untuk dipakai pada Pengeluaran lain di POS.');
    }
}
