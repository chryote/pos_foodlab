<?php

namespace App\Filament\Resources\WarehouseStocks\RelationManagers;

use App\Filament\Resources\WarehouseStocks\Tables\WarehouseStocksTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\WarehouseStockLot;
use App\Services\Scm\WarehouseStockService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use RuntimeException;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

/** Lot (batch) stok satu bahan beserta kedaluwarsanya; urut FEFO — yang paling dulu kedaluwarsa di atas. */
class LotsRelationManager extends RelationManager
{
    protected static string $relationship = 'lots';

    protected static ?string $title = 'Lot & Kedaluwarsa';

    private const SOURCE_LABEL = [
        'produksi' => 'Produksi',
        'koreksi' => 'Koreksi stok',
        'stok_awal' => 'Stok awal',
        'rekonsiliasi' => 'Rekonsiliasi',
        'retur' => 'Retur outlet',
    ];

    /** Lot kedaluwarsa yang masih ada sisa untuk stok ini. */
    private static function expiredLots($stock)
    {
        return WarehouseStockLot::where('company_id', $stock->company_id)->where('ingredient_id', $stock->ingredient_id)
            ->where('qty_remaining', '>', 0)->whereNotNull('expiry_date')->where('expiry_date', '<', now()->toDateString());
    }

    /** Konflik cadangan untuk jumlah yang sedang diketik di form Buang (null bila aman). */
    private static function discardConflict($lot, Get $get): ?array
    {
        $qty = $get('qty');

        if (! is_numeric($qty) || (float) $qty <= 0) {
            return null;
        }

        return app(WarehouseStockService::class)->discardConflict($lot, (float) $qty);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        $warn = (int) config('tasks.expiry_warning_days');

        return $table
            ->recordTitleAttribute('lot_no')
            ->columns([
                TextColumn::make('lot_no')->label('Lot / Batch')->searchable()->weight('semibold'),
                TextColumn::make('source')->label('Asal')->badge()->color('gray')
                    ->formatStateUsing(fn (string $state) => self::SOURCE_LABEL[$state] ?? $state),
                TextColumn::make('expiry_date')
                    ->label('Kedaluwarsa')
                    ->date('d M Y')
                    ->placeholder('Tidak kedaluwarsa')
                    ->badge()
                    ->color(fn ($record) => match (true) {
                        $record->expiry_date === null => 'gray',
                        $record->daysToExpiry() < 0 => 'danger',
                        $record->daysToExpiry() <= $warn => 'warning',
                        default => 'success',
                    })
                    ->description(fn ($record) => match (true) {
                        $record->expiry_date === null || (float) $record->qty_remaining <= 0 => null,
                        $record->daysToExpiry() < 0 => 'Sudah lewat '.abs($record->daysToExpiry()).' hari',
                        default => $record->daysToExpiry().' hari lagi',
                    }),
                TextColumn::make('qty_remaining')->label('Sisa')
                    ->formatStateUsing(fn ($state, $record) => WarehouseStocksTable::qty($state).' '.$record->ingredient->unit),
                TextColumn::make('qty_received')->label('Diterima')
                    ->formatStateUsing(fn ($state, $record) => WarehouseStocksTable::qty($state).' '.$record->ingredient->unit)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('received_at')->label('Masuk')->dateTime('d M Y H:i')->toggleable(),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with('ingredient')
                ->reorder()
                ->orderByRaw('qty_remaining <= 0')
                ->orderByRaw('expiry_date is null')
                ->orderBy('expiry_date')
                ->orderBy('received_at'))
            ->filters([
                TernaryFilter::make('ada_sisa')
                    ->label('Sisa stok')
                    ->placeholder('Semua lot')
                    ->trueLabel('Hanya yang masih ada sisa')
                    ->falseLabel('Yang sudah habis')
                    ->queries(
                        true: fn ($query) => $query->where('qty_remaining', '>', 0),
                        false: fn ($query) => $query->where('qty_remaining', '<=', 0),
                        blank: fn ($query) => $query,
                    )
                    ->default(true),
            ])
            ->headerActions([
                Action::make('discardExpired')
                    ->label('Buang semua yang kedaluwarsa')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->visible(fn () => CompanyRoleAccess::check(['spv_produksi']) && self::expiredLots($this->getOwnerRecord())->exists())
                    ->requiresConfirmation()
                    ->modalHeading('Buang semua lot kedaluwarsa?')
                    ->modalDescription(fn () => 'Seluruh sisa lot yang sudah lewat tanggal ('.self::expiredLots($this->getOwnerRecord())->count().' lot) dibuang dan dicatat sebagai susut kedaluwarsa.')
                    ->modalSubmitActionLabel('Ya, Buang')
                    ->action(function () {
                        $n = app(WarehouseStockService::class)->discardExpired($this->getOwnerRecord()->ingredient, Auth::user());
                        Notification::make()->title("{$n} lot kedaluwarsa dibuang.")->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('discard')
                    ->label('Buang')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->visible(fn ($record) => CompanyRoleAccess::check(['spv_produksi']) && (float) $record->qty_remaining > 0)
                    ->modalHeading(fn ($record) => 'Buang lot '.$record->lot_no)
                    ->modalDescription(fn ($record) => 'Sisa lot '.WarehouseStocksTable::qty($record->qty_remaining).' '.$record->ingredient->unit.'. Pembuangan dicatat sebagai susut dan mengurangi stok gudang.')
                    ->modalSubmitActionLabel('Buang')
                    ->modalCancelActionLabel('Batal')
                    ->fillForm(fn ($record) => [
                        'qty' => (float) $record->qty_remaining,
                        'reason' => $record->expiry_date && $record->expiry_date->lt(now()->startOfDay()) ? 'kedaluwarsa' : 'rusak',
                    ])
                    ->schema(fn ($record) => [
                        TextInput::make('qty')->label('Jumlah dibuang')->numeric()->minValue(0.01)->step(0.01)->required()->live(onBlur: true),
                        Text::make(fn (Get $get) => ($c = self::discardConflict($record, $get))
                            ? 'Perhatian: stok layak kemas setelah dibuang ('.WarehouseStocksTable::qty($c['after']).') lebih kecil dari yang dicadangkan untuk batch yang belum dikemas: '
                                .collect($c['batches'])->map(fn ($b) => $b['batch_no'].' ('.WarehouseStocksTable::qty($b['qty']).')')->implode(', ')
                                .'. Batch itu tidak akan bisa dikemas sampai dilepas (menu Batch Produksi → Lepas Batch).'
                            : '')
                            ->color('danger')
                            ->visible(fn (Get $get) => self::discardConflict($record, $get) !== null),
                        Checkbox::make('confirm_reserved')
                            ->label('Saya mengerti dan tetap membuang lot ini')
                            ->accepted(fn (Get $get) => self::discardConflict($record, $get) !== null)
                            ->visible(fn (Get $get) => self::discardConflict($record, $get) !== null),
                        Select::make('reason')->label('Alasan')->options(WarehouseStockService::DISCARD_REASONS)->required()->native(false)->live(),
                        Textarea::make('note')->label('Keterangan')->maxLength(255)->required(fn (Get $get) => $get('reason') === 'lainnya'),
                    ])
                    ->action(function (array $data, $record) {
                        try {
                            app(WarehouseStockService::class)->discardLot($record, (float) $data['qty'], $data['reason'], $data['note'] ?? null, Auth::user(), (bool) ($data['confirm_reserved'] ?? false));
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Lot dibuang, stok gudang diperbarui.')->success()->send();
                    }),
            ])
            ->toolbarActions([])
            ->paginated([10, 25]);
    }
}
