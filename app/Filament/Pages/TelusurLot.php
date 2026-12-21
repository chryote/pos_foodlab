<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use App\Services\Dsh\LotTraceService;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * Telusur Lot — dari nomor lot/batch (atau hasil pindai QR label) ke seluruh perjalanan barangnya:
 * produksi, dikemas, outlet tujuan, sisa di outlet, dan yang dibuang. Read-only.
 */
class TelusurLot extends Page
{
    protected string $view = 'filament.pages.telusur-lot';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;

    protected static ?string $navigationLabel = 'Telusur Lot';

    protected static ?string $title = 'Telusur Lot';

    protected static ?string $slug = 'telusur-lot';

    protected static ?int $navigationSort = 5;

    public string $search = '';

    public static function getNavigationGroup(): ?string
    {
        return CompanyRoleAccess::check(['spv_produksi']) ? 'Stok' : 'Pantau SCM';
    }

    public static function canAccess(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']) || CompanyRoleAccess::management();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']);
    }

    public function getResults(): array
    {
        return app(LotTraceService::class)->search($this->search);
    }
}
