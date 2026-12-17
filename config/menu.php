<?php

/**
 * Menu & Resep (2026-10-04). Margin = (harga jual - biaya bahan) / harga jual, biaya bahan dihitung dari resep x harga serah
 * (jatuh ke biaya produksi bila harga serah kosong).
 */
return [
    // Di bawah angka ini (persen) menu ditandai merah di layar Menu & Resep: harga hampir tidak menutup biaya.
    'min_margin' => (int) env('MENU_MIN_MARGIN', 40),

    // Di bawah angka ini menu ditandai kuning (perlu diperhatikan).
    'warn_margin' => (int) env('MENU_WARN_MARGIN', 45),
];
