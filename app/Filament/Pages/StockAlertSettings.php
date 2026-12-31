<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class StockAlertSettings extends Page
{
    protected string $view = 'filament.pages.stock-alert-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;

    protected static ?string $navigationLabel = 'Notifikasi Stok';

    protected static ?string $title = 'Pengaturan Notifikasi Stok';

    protected static ?string $slug = 'pengaturan-notifikasi-stok';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 5;

    public static function canAccess(): bool
    {
        return CompanyRoleAccess::management();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canAccess();
    }
}
