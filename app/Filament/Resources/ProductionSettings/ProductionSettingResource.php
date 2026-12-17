<?php

namespace App\Filament\Resources\ProductionSettings;

use App\Filament\Resources\ProductionSettings\Pages\ListProductionSettings;
use App\Filament\Resources\ProductionSettings\Tables\ProductionSettingsTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\ProductionSetting;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Target produksi harian & stok minimum gudang per bahan — fitur usulan untuk
 * SPV Produksi (belum ada brief klien, disiapkan untuk direview). Diedit
 * langsung di tabel (tanpa halaman Create/Edit); baris untuk setiap bahan
 * dibuat otomatis saat halaman dibuka.
 */
class ProductionSettingResource extends Resource
{
    protected static ?string $model = ProductionSetting::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static ?string $navigationLabel = 'Target & Stok Minimum';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return 'Stok';
    }

    protected static ?string $modelLabel = 'Pengaturan Produksi';

    protected static ?string $pluralModelLabel = 'Target & Stok Minimum';

    public static function shouldRegisterNavigation(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']);
    }

    public static function canViewAny(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return ProductionSettingsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProductionSettings::route('/'),
        ];
    }
}
