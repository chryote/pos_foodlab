<?php

namespace App\Support;

/**
 * Kamus status PAKET (packing order) — satu sumber label & warna untuk tabel, detail, dan dasbor. Kata "Dikemas"
 * dulu ambigu (di paket = menunggu QC, di PO = lolos QC), jadi label dibuat menjelaskan tahapnya.
 *
 *   menunggu → dikemas → qc_lolos → handover_pengiriman      (qc_gagal → kemas ulang | dimusnahkan)
 */
class PackingStatus
{
    public const LABELS = [
        'menunggu' => 'Menunggu dikemas',
        'dikemas' => 'Dikemas, menunggu QC',
        'qc_lolos' => 'Lolos QC, siap diserahkan',
        'qc_gagal' => 'QC gagal (karantina)',
        'handover_pengiriman' => 'Diserahkan ke Pengiriman',
        'dimusnahkan' => 'Dimusnahkan',
    ];

    public const COLORS = [
        'menunggu' => 'gray',
        'dikemas' => 'warning',
        'qc_lolos' => 'success',
        'qc_gagal' => 'danger',
        'handover_pengiriman' => 'success',
        'dimusnahkan' => 'gray',
    ];

    /** Status yang menunggu tindakan SPV Packing (urut prioritas: keputusan QC gagal, QC, kemas). */
    public const ACTIONABLE = ['qc_gagal', 'dikemas', 'menunggu'];

    public static function label(?string $status): string
    {
        return self::LABELS[$status] ?? (string) $status;
    }
}
