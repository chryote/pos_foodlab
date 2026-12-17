<?php

namespace App\Filament\Resources\PackingOrders\Pages;

use App\Filament\Resources\PackingOrders\PackingOrderResource;
use Filament\Resources\Pages\ListRecords;

/**
 * Paket dibuat OTOMATIS saat batch produksi selesai (`PackingOrderService::ensureFor`), jadi tidak ada lagi
 * tombol "Mulai Packing" — SPV Packing langsung bekerja dari daftar ini.
 */
class ListPackingOrders extends ListRecords
{
    protected static string $resource = PackingOrderResource::class;
}
