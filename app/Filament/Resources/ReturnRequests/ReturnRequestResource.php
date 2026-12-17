<?php

namespace App\Filament\Resources\ReturnRequests;

use App\Filament\Resources\ReturnRequests\Pages\ListReturnRequests;
use App\Filament\Resources\ReturnRequests\Pages\ViewReturnRequest;
use App\Filament\Resources\ReturnRequests\Schemas\ReturnRequestInfolist;
use App\Filament\Resources\ReturnRequests\Tables\ReturnRequestsTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\ReturnRequest;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Migrasi SCM ke Filament (2026-09-23) — 2 tipe retur beda pemilik: PT
 * Pengiriman menyelesaikan `kelebihan_stok` (lewat tahap "diambil"), PT
 * Produksi menyelesaikan `barang_rusak` (langsung selesai, tanpa tahap
 * pengambilan) — lihat `ReturnRequestService`. Baris tabel disaring per
 * TIPE sesuai role yang login lewat `getEloquentQuery()` (BUKAN cuma
 * Policy — Policy cuma jaga viewAny/view resource-nya, penyaringan baris
 * beda urusan). Menggantikan `Scm/Dev/ReturnRequest.jsx` (Inertia).
 *
 * Catatan penyimpangan kecil dari versi Inertia lama: versi lama sengaja
 * menampilkan riwayat "selesai/ditolak" LINTAS role (kedua SPV lihat semua
 * riwayat, bukan cuma tipe miliknya) — di sini disederhanakan jadi
 * konsisten per-tipe SEMUA baris (termasuk riwayat), sejalan dengan pola
 * Policy per-role yang dipakai di seluruh resource lain di app ini.
 *
 * `spv_regional` ditambahkan (2026-09-23, sore, panel Filament kedua) —
 * mereka approve/reject tahap AWAL (`diajukan`), SEBELUM tahap pickup/
 * complete di atas yang tetap milik spv_produksi/spv_pengiriman. Beda dari
 * kedua role itu, spv_regional disaring per REGION (outlet-outlet yang
 * SPV ini punya baris aktif di `user_outlet_roles`, lihat
 * `User::regionOutletIds()`), BUKAN per tipe — mereka lihat KEDUA tipe
 * retur selama masih di region-nya.
 */
class ReturnRequestResource extends Resource
{
    protected static ?string $model = ReturnRequest::class;

    /** Pencarian di header: nama outlet, catatan, atau nama bahan yang diretur. */
    public static function getGloballySearchableAttributes(): array
    {
        return ['outlet.name', 'note', 'items.ingredient.name'];
    }

    public static function getGlobalSearchResultTitle(\Illuminate\Database\Eloquent\Model $record): string
    {
        return 'Retur #'.str_pad((string) $record->id, 5, '0', STR_PAD_LEFT);
    }

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        return [
            'Outlet' => $record->outlet?->name ?? '—',
            'Jenis' => \App\Services\Scm\ReturnRequestService::TYPE_LABEL[$record->type] ?? $record->type,
            'Status' => str_replace('_', ' ', $record->status),
        ];
    }

    public static function getGlobalSearchEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with('outlet');
    }


    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    protected static ?string $navigationLabel = 'Retur';

    protected static ?int $navigationSort = 3;

    /** SPV Produksi: Retur masuk grup Produksi; role lain (Regional, Pengiriman) tetap menu datar. */
    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\CompanyRoleAccess::check(['spv_produksi']) ? 'Produksi' : null;
    }

    protected static ?string $modelLabel = 'Retur';

    protected static ?string $pluralModelLabel = 'Retur';

    public static function shouldRegisterNavigation(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi', 'spv_pengiriman', 'spv_regional']);
    }

    /** Jumlah retur yang menunggu tindakan peran ini. */
    public static function getNavigationBadge(): ?string
    {
        $waiting = \App\Filament\Resources\ReturnRequests\Tables\ReturnRequestsTable::waitingStatuses();
        $count = $waiting === [] ? 0 : static::getEloquentQuery()->whereIn('status', $waiting)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        if (CompanyRoleAccess::check(['spv_regional'])) {
            return $query->whereIn('outlet_id', Auth::user()->regionOutletIds());
        }

        if (CompanyRoleAccess::check(['spv_pengiriman'])) {
            return $query->where('type', 'kelebihan_stok');
        }

        if (CompanyRoleAccess::check(['spv_produksi'])) {
            // Barang rusak (semua tahap) + kelebihan stok yang sudah diambil Pengiriman (untuk diperiksa).
            return $query->where(fn ($q) => $q->where('type', 'barang_rusak')
                ->orWhere(fn ($k) => $k->where('type', 'kelebihan_stok')->whereIn('status', ['diambil_pengiriman', 'selesai'])));
        }

        return $query->whereRaw('1 = 0');
    }

    public static function infolist(Schema $schema): Schema
    {
        return ReturnRequestInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ReturnRequestsTable::configure($table);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReturnRequests::route('/'),
            'view' => ViewReturnRequest::route('/{record}'),
        ];
    }
}
