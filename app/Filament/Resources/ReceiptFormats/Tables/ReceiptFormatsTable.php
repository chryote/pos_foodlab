<?php

namespace App\Filament\Resources\ReceiptFormats\Tables;

use App\Filament\Support\AdminPusatAccess;
use App\Models\ReceiptFormat;
use App\Services\ActivityLogger;
use App\Services\DocumentService;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReceiptFormatsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['outlet', 'updatedBy', 'documents'])
                ->orderByRaw('case when outlet_id is null then 0 else 1 end')
                ->orderBy('outlet_id'))
            ->persistFiltersInSession(false)
            ->columns([
                TextColumn::make('outlet.name')
                    ->label('Cakupan')
                    ->placeholder('Semua Outlet (Default Global)')
                    ->weight('semibold')
                    ->searchable(),
                ImageColumn::make('header_image_path')
                    ->label('Header')
                    ->disk(fn (ReceiptFormat $record): string => self::diskFor($record, 'receipt-headers'))
                    ->visibility(fn (ReceiptFormat $record): string => self::visibilityFor($record, 'receipt-headers'))
                    ->imageHeight(40)
                    ->placeholder('—'),
                ImageColumn::make('qris_image_path')
                    ->label('QRIS')
                    ->disk(fn (ReceiptFormat $record): string => self::diskFor($record, 'receipt-qris'))
                    ->visibility(fn (ReceiptFormat $record): string => self::visibilityFor($record, 'receipt-qris'))
                    ->imageHeight(40)
                    ->square()
                    ->placeholder('—'),
                TextColumn::make('header_subtitle')
                    ->label('Subjudul')
                    ->placeholder('Bawaan / '.ReceiptFormat::DEFAULT_SUBTITLE)
                    ->limit(30),
                TextColumn::make('footer_text')
                    ->label('Footer')
                    ->placeholder('Bawaan')
                    ->limit(40)
                    ->wrap(),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
                TextColumn::make('updatedBy.name')
                    ->label('Diubah Oleh')
                    ->placeholder('—')
                    ->description(fn (ReceiptFormat $record): ?string => $record->updated_at?->format('d M Y H:i'))
                    ->toggleable(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (): bool => AdminPusatAccess::check())
                    ->after(function (ReceiptFormat $record): void {
                        $scope = $record->outlet?->name ?? 'Semua Outlet (Default Global)';
                        ActivityLogger::log('settings.receipt_format_deleted', "Menghapus format nota untuk {$scope}");
                    }),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedPrinter)
            ->emptyStateHeading('Belum ada format nota kustom')
            ->emptyStateDescription('Tambahkan format nota default global atau per outlet untuk mengatur gambar header, QRIS, subjudul, dan teks footer.');
    }

    private static function diskFor(ReceiptFormat $record, string $collection): string
    {
        return $record->documents->where('collection', $collection)->sortByDesc('id')->first()?->disk
            ?? app(DocumentService::class)->defaultDisk();
    }

    private static function visibilityFor(ReceiptFormat $record, string $collection): string
    {
        $documents = app(DocumentService::class);

        return $record->documents->where('collection', $collection)->sortByDesc('id')->first()?->visibility
            ?? $documents->resolveVisibility($documents->defaultDisk());
    }
}
