<?php

namespace App\Filament\Resources\PurchaseOrders\Pages;

use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use Filament\Resources\Pages\ListRecords;

/**
 * Tidak ada header action — PO dibuat otomatis oleh sistem (stok menipis)
 * atau manual dari sisi outlet, bukan dari panel SPV Regional ini. Halaman
 * ini murni menindaklanjuti PO berstatus `menunggu_approval_spv` (row
 * action di `PurchaseOrdersTable`).
 */
class ListPurchaseOrders extends ListRecords
{
    protected static string $resource = PurchaseOrderResource::class;
}
