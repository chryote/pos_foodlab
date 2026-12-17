<?php

namespace App\Filament\Resources\ReturnRequests\Pages;

use App\Filament\Resources\ReturnRequests\ReturnRequestResource;
use Filament\Resources\Pages\ListRecords;

/**
 * Tidak ada header action di sini — retur DIAJUKAN & DISETUJUI/DITOLAK di
 * sisi SPV Regional (`Pos\ReturnRequestController`, tidak disentuh migrasi
 * ini). Halaman ini murni menindaklanjuti retur yang statusnya sudah
 * `disetujui_spv` (lihat row action di `ReturnRequestsTable`).
 */
class ListReturnRequests extends ListRecords
{
    protected static string $resource = ReturnRequestResource::class;
}
