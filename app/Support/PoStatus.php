<?php

namespace App\Support;

/**
 * Kamus status PO — SATU sumber label & warna untuk semua layar. Status PO adalah ringkasan tonggak dari
 * entitas anak (batch, paket, pengiriman, invoice), bukan pengganti status mereka:
 *
 *   disetujui_spv → diproses_produksi → dikemas (lolos QC) → dikirim → tiba → diterima_outlet → diterima
 *
 * `diterima_outlet` hanya dilalui PO yang butuh tinjauan Pusat (ada selisih / tanpa acuan pengiriman);
 * PO tanpa selisih langsung `diterima`.
 */
class PoStatus
{
    public const LABELS = [
        'draft' => 'Draft',
        'menunggu_approval_spv' => 'Menunggu Approval',
        'disetujui_spv' => 'Disetujui',
        'ditolak_spv' => 'Ditolak',
        'diproses_produksi' => 'Diproses Produksi',
        'dikemas' => 'Lolos QC, siap dikirim',
        'dikirim' => 'Dalam pengiriman',
        'tiba' => 'Tiba di outlet',
        'diterima_outlet' => 'Diterima outlet, menunggu validasi Pusat',
        'diterima' => 'Diterima & divalidasi Pusat',
    ];

    public const COLORS = [
        'draft' => 'gray',
        'menunggu_approval_spv' => 'warning',
        'disetujui_spv' => 'success',
        'ditolak_spv' => 'danger',
        'diproses_produksi' => 'info',
        'dikemas' => 'info',
        'dikirim' => 'info',
        'tiba' => 'warning',
        'diterima_outlet' => 'warning',
        'diterima' => 'success',
    ];

    public static function label(?string $status): string
    {
        return self::LABELS[$status] ?? (string) $status;
    }
}
