<?php

return [
    /*
     * Toleransi selisih penerimaan barang di outlet (satuan stok per bahan). Jumlah diterima yang berbeda
     * dari jumlah dikirim lebih dari ini = SELISIH (kasir wajib beri alasan + foto, Pusat meninjau).
     * 0 = satu satuan pun berbeda dianggap selisih. ASUMSI sementara — lihat docs/Asumsi_Sementara.md.
     */
    'tolerance' => (float) env('RECEIVING_TOLERANCE', 0),

    // Foto bukti selisih (wajib minimal 1 bila ada selisih).
    'max_photos' => 3,
];
