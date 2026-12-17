<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/** Panduan singkat per peran + fitur umum + "Yang Baru" (isi di config/panduan.php). */
class Panduan extends Page
{
    protected string $view = 'filament.pages.panduan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQuestionMarkCircle;

    protected static ?string $navigationLabel = 'Panduan';

    protected static ?string $title = 'Panduan';

    protected static ?string $slug = 'panduan';

    protected static string|\UnitEnum|null $navigationGroup = 'Bantuan';

    protected static ?int $navigationSort = 100;

    public static function canAccess(): bool
    {
        return CompanyRoleAccess::check(['admin_pusat', 'manajer_holding', 'owner', 'spv_regional', 'spv_produksi', 'spv_packing', 'spv_pengiriman']);
    }

    public function getGuide(): array
    {
        $roles = Auth::user()->companyRoles()->where('is_active', true)->pluck('role')->all();
        $all = config('panduan.peran');

        return [
            'umum' => config('panduan.umum'),
            'peran' => collect($roles)->map(fn ($r) => $all[$r] ?? null)->filter()->values()->all(),
            'baru' => config('panduan.baru'),
        ];
    }
}
