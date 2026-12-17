<?php

return [
    /*
     * Daftar periksa QC paket (semua poin wajib dicentang agar paket dinyatakan lolos). ASUMSI sementara — klien dapat
     * merevisi poinnya; kunci dipakai sebagai nilai tersimpan, jadi ubah LABEL saja bila ingin mengganti teks.
     */
    'checklist' => [
        'jumlah_sesuai' => 'Jumlah dan jenis barang sesuai Packing List',
        'kemasan_utuh' => 'Kemasan utuh, tidak bocor, segel rapat',
        'label_benar' => 'Label dan tanggal kedaluwarsa benar dan terbaca',
        'kondisi_baik' => 'Kondisi produk baik (tidak rusak, tidak basi)',
    ],

    // Foto bukti keputusan QC: wajib minimal 1, maksimal ini.
    'max_photos' => 3,

    // Total foto satu paket (QC + tambahan koreksi setelah lolos).
    'max_total_photos' => 8,
];
