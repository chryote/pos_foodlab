<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * Menu "Bahan Mentah" — BELUM AKTIF. Halaman catatan agar modul ini tidak terlewat:
 * cakupan yang direncanakan dan data yang dibutuhkan dari klien. Tidak ada fungsi di sini.
 */
class BahanMentah extends Page
{
    protected string $view = 'filament.pages.bahan-mentah';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static ?string $navigationLabel = 'Bahan Mentah';

    protected static ?string $title = 'Bahan Mentah';

    protected static ?string $slug = 'bahan-mentah';

    protected static ?int $navigationSort = 9;

    public static function getNavigationGroup(): ?string
    {
        return CompanyRoleAccess::check(['spv_produksi']) ? 'Stok' : 'Pantau SCM';
    }

    public static function getNavigationBadge(): ?string
    {
        return 'Segera';
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'gray';
    }

    public static function canAccess(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi', 'admin_pusat', 'manajer_holding', 'owner']);
    }

    /** Belum dibangun: tidak ditampilkan di menu agar klien tidak melihat halaman kosong saat review (tetap bisa dibuka lewat alamat). Kembalikan ke `self::canAccess()` bila fiturnya sudah ada. */
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }
}
