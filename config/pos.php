<?php

return [
    /*
     * Perilaku kasir saat stok bahan sebuah menu tidak cukup untuk satu porsi (2026-10-04):
     *  - 'block' : menu ditandai "Stok habis" dan tidak bisa dijual; server juga menolak pesanan yang melebihi stok.
     *  - 'warn'  : menu tetap bisa dijual, hanya ditandai "Stok kurang" (stok sistem bisa menjadi minus).
     * Mulai dengan 'warn' bila stok sistem belum rapi di awal operasional, lalu pindah ke 'block' (cukup ubah env ini).
     */
    'out_of_stock_mode' => env('POS_OUT_OF_STOCK_MODE', 'block'),

    /*
     * Cara cetak struk bagi perangkat yang BELUM memilih printer di Pengaturan Printer (2026-10-05):
     *  - 'preview'   : TANPA printer (bawaan masa review): struk tampil di layar persis seperti hasil thermal dan
     *                  "Transaksi Baru" langsung aktif.
     *  - 'bluetooth' | 'usb' | 'browser' : cara cetak sungguhan; "Transaksi Baru" terkunci sampai struk dicetak/dilewati.
     * Saat printer asli sudah ada (go-live), set POS_PRINTER_DEFAULT=bluetooth (atau usb). Perangkat yang sudah memilih
     * sendiri di Pengaturan Printer tidak terpengaruh.
     */
    'printer_default' => env('POS_PRINTER_DEFAULT', 'preview'),

    /*
     * Batas detik tanpa heartbeat dari perangkat kasir yang sedang membuka shift sebelum outlet ditandai
     * "Terdeteksi Offline" di dasbor /admin (Transaksi.jsx melakukan polling setiap 10 detik saat online).
     */
    'offline_heartbeat_stale_seconds' => (int) env('POS_OFFLINE_STALE_SECONDS', 45),
];
