<?php

namespace App\Policies;

use App\Policies\Concerns\RestrictsToCompanyRoles;

/**
 * Dua tipe retur beda pemilik: kelebihan_stok punya PT Pengiriman,
 * barang_rusak punya PT Produksi (lihat `ReturnRequestService`) — jadi
 * Policy ini butuh KEDUA role, penyaringan baris per-tipe dilakukan di
 * `ReturnRequestResource::getEloquentQuery()`, bukan di sini.
 *
 * `spv_regional` ditambahkan (2026-09-23, panel Filament kedua) — mereka
 * approve/reject tahap AWAL (`diajukan`), sebelum tahap pickup/complete
 * milik spv_produksi/spv_pengiriman di atas. Baris disaring per REGION
 * (bukan per-tipe) di `getEloquentQuery()`.
 */
class ReturnRequestPolicy
{
    use RestrictsToCompanyRoles;

    protected function allowedRoles(): array
    {
        return ['spv_produksi', 'spv_pengiriman', 'admin_pusat', 'manajer_holding'];
    }
}
