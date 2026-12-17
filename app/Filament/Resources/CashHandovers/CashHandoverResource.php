<?php

namespace App\Filament\Resources\CashHandovers;

use App\Filament\Resources\CashHandovers\Pages\ListCashHandovers;
use App\Filament\Resources\CashHandovers\Pages\ViewCashHandover;
use App\Filament\Resources\CashHandovers\Schemas\CashHandoverInfolist;
use App\Filament\Resources\CashHandovers\Tables\CashHandoversTable;
use App\Filament\Support\AdminPusatAccess;
use App\Models\CashHandover;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Setoran kas dibuat SPV Regional lewat flow Inertia yang sudah ada
 * (SpvController::takeHandover/markDeposited, POS module) — Filament di
 * sini murni tugas Admin Pusat: konfirmasi "Lunas". Tidak ada Create/Edit.
 */
class CashHandoverResource extends Resource
{
    protected static ?string $model = CashHandover::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'Setoran Kas';

    protected static ?string $modelLabel = 'Setoran Kas';

    protected static ?string $pluralModelLabel = 'Setoran Kas';

    protected static string|\UnitEnum|null $navigationGroup = 'Kas & Keuangan';

    public static function shouldRegisterNavigation(): bool
    {
        return AdminPusatAccess::check();
    }

    /** Jumlah setoran yang menunggu konfirmasi lunas Admin Pusat. */
    public static function getNavigationBadge(): ?string
    {
        $count = CashHandover::where('status', 'disetor')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function infolist(Schema $schema): Schema
    {
        return CashHandoverInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CashHandoversTable::configure($table);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCashHandovers::route('/'),
            'view' => ViewCashHandover::route('/{record}'),
        ];
    }
}
