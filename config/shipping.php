<?php

return [
    /*
     * Pilihan ekspedisi di "Mulai Pengiriman" (ASUMSI sementara — klien dapat merevisi daftarnya). "Lainnya" membuka
     * isian teks bebas. Disimpan sebagai teks di `shipments.vendor_logistik`, jadi mengubah daftar ini aman.
     */
    'vendors' => ['Kurir Internal', 'JNE Trucking', 'SiCepat Cargo', 'Lalamove'],

    // Batas jam pengiriman di jalan sebelum ditandai terlambat (sama dengan SLA lonceng `ship_deliver`).
    'transit_sla_hours' => (int) env('SHIPPING_TRANSIT_SLA_HOURS', 48),
];
