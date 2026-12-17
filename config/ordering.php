<?php

return [
    /*
     * Setelah SPV Regional MENOLAK order bahan otomatis, item yang sama di outlet itu tidak dipesan otomatis lagi selama
     * sekian hari (tanpa ini PO yang sama muncul lagi dalam 15 menit selama stok masih di bawah minimum). ASUMSI
     * sementara — klien dapat merevisi. Isi 0 untuk mematikan.
     */
    'reject_cooldown_days' => (int) env('PO_REJECT_COOLDOWN_DAYS', 3),
];
