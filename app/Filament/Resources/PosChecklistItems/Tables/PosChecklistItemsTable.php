<?php

namespace App\Filament\Resources\PosChecklistItems\Tables;

use App\Filament\Support\AdminPusatAccess;
use App\Models\PosChecklistItem;
use App\Services\ActivityLogger;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class PosChecklistItemsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('label')->label('Teks checklist')->searchable()->sortable()->wrap(),
                TextColumn::make('key')->label('Kode')->fontFamily('mono')->searchable()->sortable(),
                TextColumn::make('sort_order')->label('Urutan')->alignCenter()->sortable(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
                TextColumn::make('updated_at')->label('Diubah')->dateTime('d M Y H:i')->sortable()->toggleable(isToggledHiddenByDefault: true),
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
                    ->visible(fn (): bool => AdminPusatAccess::check())
                    ->after(fn (PosChecklistItem $record) => ActivityLogger::log(
                        'settings.pos_checklist_deleted',
                        "Menghapus item checklist POS {$record->label} ({$record->key})",
                        $record,
                    )),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedClipboardDocumentCheck)
            ->emptyStateHeading('Belum ada item checklist POS')
            ->emptyStateDescription('Tambahkan item untuk ditampilkan di layar "Checklist Sebelum Buka Booth" pada semua outlet.');
    }
}
