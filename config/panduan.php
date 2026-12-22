<?php

/**
 * Isi halaman Panduan (menu Bantuan). Teks singkat per role + fitur umum +
 * "Yang Baru". Diperbarui manual setiap ada fitur yang berubah/bertambah.
 */
return [
    'umum' => [
        ['judul' => 'Menu dan navigasi', 'isi' => 'Menu di sisi kiri menyesuaikan peran Anda. Klik panah ganda di atas menu untuk mengecilkannya jadi deretan ikon (pilihan Anda diingat). Kotak "Cari" di atas mencari PO, batch, invoice, pegawai, akun, dan stok yang boleh Anda lihat.'],
        ['judul' => 'Lonceng tugas', 'isi' => 'Ikon lonceng menampilkan pekerjaan yang menunggu Anda, lengkap dengan umur tugas tertua. Merah berarti sudah melewati batas waktu. Klik centang untuk menandai sudah dibaca — tugas tetap tampil sampai benar-benar dikerjakan; penanda baru kembali muncul bila ada tugas baru.'],
        ['judul' => 'Ekspor dan cetak', 'isi' => 'Setiap tabel punya tombol Ekspor (Excel atau CSV) yang mengikuti kolom, filter, dan urutan yang sedang tampil. Slip gaji, invoice pengiriman, dan laporan keuangan bisa diunduh sebagai PDF.'],
        ['judul' => 'Profil dan keamanan', 'isi' => 'Klik inisial Anda di pojok kanan atas → Profil Saya untuk mengubah nama, nomor HP, email, dan password. Di sana juga ada "Keluar dari semua perangkat lain". Sesi panel berakhir otomatis setelah 60 menit tanpa aktivitas.'],
        ['judul' => 'Beri masukan', 'isi' => 'Tombol "Beri Masukan" di atas mengirim temuan atau ide langsung ke tim. Halaman yang sedang Anda buka dan jenis perangkat tercatat otomatis; Anda boleh melampirkan tangkapan layar.'],
    ],

    'peran' => [
        'admin_pusat' => [
            'judul' => 'Admin Pusat',
            'langkah' => [
                'Akun Pengguna: buat akun, tentukan peran dan PT, reset password, nonaktifkan akun. Password sementara hanya tampil sekali — catat dan berikan ke pengguna; mereka wajib menggantinya saat login pertama.',
                'Invoice Pengiriman (penerimaan barang di outlet): penerimaan yang jumlahnya sama dengan kiriman sah otomatis dan tidak perlu Anda setujui. Anda hanya meninjau pengecualian: selisih KURANG (stok sudah naik sesuai yang ada — klik "Validasi", pilih penanggung: Packing, Pengiriman, atau Outlet; nilai kekurangan DITAGIHKAN ke PT penanggung dan muncul di menu Tagihan Selisih, penanggung Outlet = ditanggung outlet) atau input manual tanpa acuan pengiriman. Selisih LEBIH langsung diterima (stok bertambah) dan hanya dicatat sebagai pemberitahuan. "Minta Cek Ulang" mengembalikan invoice ke kasir dengan catatan. Detail invoice menampilkan selisih per bahan, alasan, foto bukti, dan lini masa PO.',
                'Menu & Resep (Master Data): atur menu yang dijual kasir, harga, dan resep (bahan + takaran per porsi). Biaya bahan dan margin terhitung otomatis; margin merah berarti harga hampir tidak menutup biaya. Menu tidak dihapus, cukup dinonaktifkan. Saat menu terjual, stok bahan outlet berkurang otomatis sesuai resep, dan menu yang bahannya habis tidak bisa dijual di kasir.',
                'Format Nota (Master Data): atur gambar header, gambar QRIS, subjudul, dan teks footer pada struk kasir secara global maupun override per outlet.',
                'Pengeluaran Outlet (Kas & Keuangan): lihat semua pengeluaran dari laci kasir beserta foto nota, foto barang, dan bahan yang dibeli. Pembelian dengan harga per unit yang janggal ditandai "Perlu ditinjau" (filter tersedia). Hanya untuk dilihat.',
                'Kupon: buat kode kupon (jumlah, masa berlaku, outlet opsional, catatan penerima), lalu kirim kodenya ke penerima lewat WhatsApp. Kupon berlaku untuk semua produk dan menggantikan seluruh total satu transaksi; tidak masuk kas maupun pendapatan. Kupon aktif yang belum dipakai bisa dibatalkan.',
                'Setoran Kas: konfirmasi setoran yang sudah masuk ke bank. Isi jumlah yang benar-benar diterima; bila berbeda dari yang diambil SPV, catatan alasan wajib diisi. Foto bukti setor boleh dilampirkan.',
                'Penggajian: buat slip gaji per PT, finalkan periode, lalu unduh slip PDF per pegawai.',
                'Log Aktivitas: telusuri siapa melakukan apa dan kapan. Masukan Pengguna: tinjau dan tandai status temuan. Pembatalan Pesanan (menu Sistem): setujui/tolak pengajuan pembatalan dari kasir atau batalkan pesanan aktif (Diproses/Siap) dengan alasan wajib.',
                'Pantau SCM (hanya melihat, tanpa tombol aksi): Ringkasan Rantai Pasok, Lacak PO, Laporan Produksi, Telusur Lot, dan Bahan Mentah. Tindakan tetap dilakukan SPV tiap tahap.',
            ],
        ],
        'manajer_holding' => [
            'judul' => 'Manajer Holding',
            'langkah' => [
                'Dasbor: bagian "Perlu perhatian" di paling atas menunjukkan yang tertahan atau bermasalah (setoran, penerimaan outlet, tagihan, gaji, PO/retur menunggu SPV Regional, stok kosong, QC gagal, selisih kas, lot kedaluwarsa, outlet tanpa SPV Regional). Yang lewat batas waktu ada di atas; klik baris untuk membuka laporan yang menjelaskannya.',
                'Strip "Keuangan bulan ini": pendapatan, laba bersih konsolidasi, kas terkonfirmasi, dan setoran yang masih tertahan (sampai hari ini). Di bawahnya pilih periode dan outlet untuk melihat omzet, tren, produk terlaris, jam ramai, dan perbandingan outlet; panah ▲▼ membandingkan dengan periode sebelumnya yang sama panjang.',
                'Laporan Keuangan: konsolidasi per PT dan per bulan dengan pembanding bulan lalu; penjualan antar-PT dieliminasi dari total. Label "gaji belum final" berarti gaji bulan itu belum difinalkan. Unduh sebagai PDF atau Excel.',
                'Pantau SCM: Ringkasan Rantai Pasok, Lacak PO, Laporan Produksi, Laporan Packing, Laporan Pengiriman, Laporan Region (semua wilayah, ada filter wilayah), dan Telusur Lot. Semuanya hanya untuk dilihat; tindakan dilakukan SPV tiap tahap dan Admin Pusat.',
                'Log Aktivitas menampilkan jejak tindakan penting. Masukan Pengguna menampilkan temuan dan ide dari pengguna beserta statusnya (hanya Admin Pusat yang mengubah status).',
            ],
        ],
        'owner' => [
            'judul' => 'Owner',
            'langkah' => [
                'Dasbor: "Perlu perhatian" menunjukkan hal yang tertahan atau bermasalah, dan "Keuangan bulan ini" merangkum pendapatan, laba bersih konsolidasi, kas terkonfirmasi, dan setoran tertahan. Ubah periode dan outlet di filter untuk melihat kondisi penjualan.',
                'Laporan Keuangan menampilkan laba rugi konsolidasi dengan pembanding bulan lalu. Nilai pengiriman antar-PT dieliminasi dari pendapatan dan HPP konsolidasi; label "gaji belum final" menandai gaji yang belum difinalkan.',
                'Pantau SCM menampilkan kondisi rantai pasok (antrean, stok dan kedaluwarsa, mutu dan susut), Laporan Packing, Laporan Pengiriman, dan Laporan Region (semua wilayah), serta Lacak PO — hanya untuk dilihat.',
                'Log Aktivitas menampilkan jejak seluruh tindakan penting; Masukan Pengguna menampilkan temuan dari pengguna.',
            ],
        ],
        'spv_regional' => [
            'judul' => 'SPV Regional',
            'langkah' => [
                'Order Bahan: yang menunggu persetujuan ada di atas (terlama dulu; merah bila lewat 24 jam). Klik "Setujui" untuk melihat konteks tiap bahan — stok outlet sekarang, minimum, par, nilai — lalu ubah jumlah bila perlu (alasan WAJIB bila ada yang diubah; semua jumlah 0 tidak bisa disetujui). "Tolak" wajib beralasan; alasan terlihat oleh outlet, dan item PO otomatis yang ditolak tidak dipesan ulang selama 3 hari.',
                'Retur: setujui atau tolak pengajuan retur dari outlet (penolakan wajib beralasan). Dasbor menampilkan daftar "Perlu diputuskan sekarang" dan hitungan setoran yang menunggu di kasir (hanya info).',
                'Laporan Region (menu Laporan): penjualan, pembatalan, selisih kas, setoran tertunda, stok kritis, kedaluwarsa, PO dan retur per outlet di region Anda.',
                'Lonceng juga memberi peringatan lot di outlet region Anda yang sudah lewat atau segera kedaluwarsa (≤ 7 hari); kasir yang membuangnya di tab Kedaluwarsa.',
                'Pengambilan setoran kas dilakukan lewat aplikasi kasir (login SPV di tablet outlet).',
            ],
        ],
        'spv_produksi' => [
            'judul' => 'SPV Produksi',
            'langkah' => [
                'Order Masuk: PO yang sudah disetujui SPV Regional menunggu di sini (PO produksi ulang akibat QC gagal tampil paling atas). Klik "Mulai Produksi" pada barisnya; kebutuhan bahan total ada di bagian atas halaman.',
                'Batch Produksi: "Selesaikan" dengan mengisi hasil per bahan (dibanding rencana PO) — stok gudang bertambah per lot dan tanggal kedaluwarsa terisi otomatis dari masa simpan bahan, boleh diubah. "Batalkan" bila batch salah mulai atau terkendala; PO kembali ke Order Masuk.',
                'Stok Gudang: lihat stok vs minimum, kedaluwarsa terdekat, lot per bahan, dan riwayat gerakan. Pengemasan otomatis mengambil lot yang paling dulu kedaluwarsa (FEFO). "Koreksi Stok" untuk stock opname: isi stok fisik, pilih alasan, selisih tercatat beserta nama Anda. Bila stok bertambah, isi tanggal kedaluwarsanya (terisi otomatis dari masa simpan). Bila stok fisik lebih kecil dari yang sudah dicadangkan untuk batch yang belum dikemas, sistem memperingatkan dan meminta konfirmasi; batch yang hasilnya hilang bisa dilepas lewat Batch Produksi → "Lepas Batch" (PO kembali ke Order Masuk).',
                'Laporan Produksi: capaian vs target dan rencana PO, waktu proses, serta mutu (QC gagal, kemas ulang, dimusnahkan, dibatalkan) untuk periode pilihan; bisa diunduh Excel.',
                'Master Item: kode, satuan, isi kemasan, pelacakan batch/kedaluwarsa, masa simpan, dan penanda item yang boleh dibeli outlet sendiri saat darurat.',
                'Target & Stok Minimum: atur target produksi harian dan batas stok minimum per bahan; dasbor menampilkan realisasi 7 hari dan status stok.',
                'Produksi susulan: bila hasil produksi kurang dari PO, pilih alasan kekurangan saat "Selesaikan" — PO susulan dibuat otomatis (tanpa persetujuan ulang) dan tampil di Order Masuk dengan label Susulan.',
                'Produksi Stok (tombol di Batch Produksi): produksi di luar pesanan untuk persediaan gudang, tanpa persetujuan; jumlah disarankan dari target stok. Di Order Masuk, "Penuhi dari Stok" memenuhi PO langsung dari stok batch selesai yang belum dikemas (stok itu dicadangkan, tidak bisa dipakai PO lain).',
                'Kedaluwarsa di gudang: lot yang sudah lewat tidak ikut dikemas dan tidak dihitung sebagai stok layak. Gunakan aksi "Buang" pada lot (alasan wajib, tercatat sebagai susut) lalu cetak Berita Acara. Jumlah kemas tidak bisa melebihi PO.',
                'Cetak (A4): Surat Perintah Produksi dan Label Lot berkode QR (menu Cetak di Batch Produksi), Packing List dan BA Pemusnahan (Packing & QC), BA Buang (riwayat gerakan stok), Laporan Produksi PDF, serta Nota Retur.',
                'Harga: Master Item punya Harga Serah (harga ke outlet, awalnya biaya produksi + 20% — perkiraan, silakan sesuaikan) dan Biaya Produksi (dasar nilai susut). Harga dikunci di PO, invoice, dan retur saat dibuat. Retur ganti baru ditagih Rp0; retur kredit menghasilkan nota kredit.',
                'Telusur Lot: ketik nomor lot atau tempel isi kode QR label untuk melihat berapa yang diterima, dikemas, dikirim ke outlet mana, sisa di gudang dan outlet, serta yang dibuang — dipakai untuk penarikan produk. Bahan Mentah: menu persiapan, masih "Segera".',
                'Retur: barang rusak yang sudah disetujui Regional — klik "Putuskan" (lihat foto & jumlah): ganti baru (PO prioritas otomatis di Order Masuk), kredit (dicatat susut), atau tolak klaim (alasan wajib). Kelebihan stok yang sudah diambil Pengiriman — klik "Periksa & Terima": bagian layak masuk kembali ke gudang sebagai lot (isi kedaluwarsa), sisanya tidak layak.',
            ],
        ],
        'spv_packing' => [
            'judul' => 'SPV Packing',
            'langkah' => [
                'Packing & QC: paket dibuat OTOMATIS begitu batch produksi selesai — tidak perlu "Mulai Packing". Daftar menampilkan yang perlu tindakan di atas (QC gagal, menunggu QC, menunggu dikemas; yang paling lama dulu), lengkap dengan lama menunggu dan penanda lewat batas. Dasbor punya daftar "Perlu dikerjakan sekarang" dan kartunya bisa diklik; menu menampilkan jumlah paket yang menunggu. Cari dengan no. batch, no. PO, atau nama outlet. Sebelum mengemas, cetak Cetak → "Daftar Ambil" (lot FEFO yang harus diambil fisik dari gudang). Kemas lalu lakukan QC (stok gudang berkurang otomatis, lot terdekat kedaluwarsa dulu); tombol aksi ada di kiri tiap baris. QC lolos wajib mencentang SEMUA poin daftar periksa dan melampirkan foto paket (boleh juga catatan serah terima untuk PT Pengiriman, mis. mudah pecah); QC gagal wajib alasan dan foto. Cetak → "Label Paket" mencetak label kotak luar (satu per dus, berkode QR). Laporan Packing (menu Laporan) merangkum paket dikemas, QC gagal per alasan, kemas kurang, dan kecepatan kerja. Kotak Cari di header mencari no. batch, PO, atau outlet. Halaman detail paket menampilkan isi paket: jumlah dipesan, hasil batch, dikemas, kedaluwarsa, dan lot terpakai, plus lini masa PO ringkas. Jumlah kemas tidak boleh melebihi hasil produksi batch maupun pesanan PO. Bila ada bahan yang dikemas kurang dari hasil produksi (termasuk yang tidak dikemas), pilih alasannya — sisa barang tetap di gudang dan PO susulan dibuat otomatis (bisa dimatikan lewat kotak centang). Paket QC gagal bisa dikemas ulang (maks. 2 kali) atau dimusnahkan lalu diproduksi ulang. Packing List PDF memuat jumlah dipesan vs dikemas.',
                'QC gagal: pilih alasan (kemasan, jumlah, label, produk cacat). Paket masuk karantina dan tampil di lonceng sebagai tugas. Putuskan "Kemas Ulang" (maksimal 2×, stok tidak dipotong lagi) atau "Musnahkan" — PO otomatis kembali ke Order Masuk SPV Produksi sebagai produksi ulang tanpa persetujuan ulang.',
                'QC lolos membuat paket siap diserahkan ke PT Pengiriman.',
            ],
        ],
        'spv_pengiriman' => [
            'judul' => 'SPV Pengiriman',
            'langkah' => [
                'Pengiriman: kotak "Siap diambil dari Packing" menampilkan paket yang lolos QC. Klik "Mulai Pengiriman", centang satu atau beberapa paket (boleh untuk satu ekspedisi sekaligus), pilih ekspedisi, isi no. resi/kendaraan bila ada, dan cocokkan jumlah kardus fisik dengan yang tertulis. Kardus tidak cocok atau kemasan bermasalah? Klik "Tolak Paket" — paket kembali ke antrean QC PT Packing. Cetak Surat Jalan (ikon printer) atau unduh (ikon panah) untuk dibawa kurir; minta tanda tangan penerima.',
                'Setelah paket sampai klik "Konfirmasi Tiba" (boleh isi nama penerima dan foto bukti). Bila kasir outlet sudah menerima barang lebih dulu, pengiriman otomatis ditandai tiba. Ada masalah di jalan (rusak, hilang, tertunda, ditolak outlet)? Klik ikon segitiga "Lapor Kendala" — tercatat permanen dan terlihat Admin Pusat saat memvalidasi (foto wajib untuk paket rusak). Pengiriman yang di jalan lebih dari 48 jam ditandai merah. Laporan Pengiriman (menu Laporan) merangkum waktu tempuh, keterlambatan, kendala, dan kinerja per ekspedisi.',
                'Retur: ambil retur kelebihan stok yang sudah disetujui SPV Regional lalu klik "Tandai Diambil" — stok outlet berkurang saat itu, barang diperiksa SPV Produksi sebelum masuk gudang.',
            ],
        ],
    ],

    'baru' => [
        ['tanggal' => '4 Okt 2026', 'judul' => 'Belanja bahan dan Stok Outlet di kasir', 'isi' => 'Tab Stock Kecil diganti Stok Outlet (daftar semua bahan dengan status aman/menipis/habis). Membeli bahan outlet kini dicatat sebagai Belanja bahan di Pengeluaran: satu nota boleh untuk beberapa bahan, wajib foto nota dan foto barang, dan stok bertambah otomatis. Menu baru Pengeluaran Outlet untuk Admin, Manajer, Owner, dan SPV Regional.'],
        ['tanggal' => '4 Okt 2026', 'judul' => 'Menu & Resep, stok habis di kasir', 'isi' => 'Admin Pusat kini mengatur menu, harga, dan resep di menu Menu & Resep (margin terhitung otomatis). Menu awal sekarang 20 menu dari bahan yang ada. Di kasir, menu yang bahannya tidak cukup ditandai Stok habis dan tidak bisa dijual; label Sisa N muncul saat tinggal sedikit.'],
        ['tanggal' => '4 Okt 2026', 'judul' => 'Kasir: kupon, struk, scan invoice, antrian', 'isi' => 'Pembayaran kupon (kode dibuat Admin Pusat di menu Kupon); cetak struk sungguhan lewat printer Bluetooth/USB atau dialog cetak (Pengaturan Printer di layar kasir); Scan Invoice membaca QR Surat Jalan lewat kamera; popup konfirmasi Tandai Siap/Sudah Diambil; lencana dan banner hijau untuk keputusan pembatalan; tutup shift menunggu pembatalan selesai; kas SPV dibandingkan dengan sistem; kerugian stok closing menjadi peringatan Pusat.'],
        ['tanggal' => '4 Okt 2026', 'judul' => 'Dasbor Manajer & Owner: Perlu perhatian dan Keuangan bulan ini', 'isi' => 'Manajer Holding dan Owner kini punya daftar "Perlu perhatian" (hal yang tertahan atau bermasalah, dengan tautan ke laporan), strip "Keuangan bulan ini", aksi cepat baru, dan pembanding bulan lalu di Laporan Keuangan. Semua hanya untuk dilihat.'],
        ['tanggal' => '4 Okt 2026', 'judul' => 'SPV Regional: alasan keputusan, konteks stok, Laporan Region', 'isi' => 'Tolak order bahan/retur dan ubah jumlah PO kini wajib beralasan (terlihat outlet dan Pusat); modal Setujui menampilkan stok, minimum, par, dan nilai; PO yang ditolak tidak muncul lagi otomatis selama 3 hari; antrean urut prioritas dengan filter cepat dan lencana menu; kartu dasbor bisa diklik; Laporan Region baru; kasir melihat keputusan order bahan terakhir.'],
        ['tanggal' => '4 Okt 2026', 'judul' => 'Pengiriman: banyak paket, tolak paket, kendala, surat jalan', 'isi' => 'Mulai pengiriman beberapa paket sekaligus dengan ekspedisi dan no. resi; Tolak Paket mengembalikan paket ke Packing; Lapor Kendala (rusak/hilang/tertunda/ditolak outlet) dengan foto; Konfirmasi Tiba dengan catatan dan foto; kasir outlet boleh mengonfirmasi penerimaan walau pengiriman masih di jalan; Surat Jalan PDF; Laporan Pengiriman; dasbor dengan daftar kerja.'],
        ['tanggal' => '4 Okt 2026', 'judul' => 'QC dengan bukti, daftar ambil, label paket', 'isi' => 'QC lolos kini wajib daftar periksa lengkap + foto paket, QC gagal wajib foto; bukti tampil di detail paket, Packing List, dan Berita Acara Pemusnahan, dan menjadi dasar Pusat menetapkan penanggung selisih penerimaan. Daftar Ambil menunjukkan lot FEFO sebelum mengemas, Label Paket untuk kotak luar, Catatan Serah Terima dilihat PT Pengiriman, plus Laporan Packing dan pencarian di header.'],
        ['tanggal' => '4 Okt 2026', 'judul' => 'Paket packing dibuat otomatis', 'isi' => 'Begitu batch produksi (pesanan atau dipenuhi dari stok) selesai, paketnya langsung muncul di Packing & QC dengan status "Menunggu dikemas". Pengemas dicatat saat hasil kemas disimpan. Antrean diurutkan menurut prioritas dan menampilkan lama menunggu.'],
        ['tanggal' => '3 Okt 2026', 'judul' => 'Penerimaan barang: persetujuan berdasarkan pengecualian', 'isi' => 'Kasir mengonfirmasi jumlah yang diterima di tab "Penerimaan Barang". Jumlah sesuai kiriman → langsung sah dan stok outlet bertambah. Ada selisih → kasir memilih alasan dan melampirkan foto; yang kurang maupun yang lebih sama-sama langsung masuk stok sesuai yang ada. Hanya yang KURANG menunggu Admin Pusat, yang menetapkan penanggung selisih — nilai kekurangan ditagihkan ke PT penanggung (menu Tagihan Selisih, ditandai diselesaikan saat dibayar/dipotong). Kelebihan hanya dicatat dan tampil di Ringkasan Rantai Pasok dan Laporan Produksi. Status PO: Dalam pengiriman → Tiba di outlet → Diterima outlet (menunggu validasi Pusat) → Diterima & divalidasi Pusat.'],
        ['tanggal' => '3 Okt 2026', 'judul' => 'Lini masa PO di semua peran', 'isi' => 'Detail Packing, Pengiriman, Invoice, dan PO menampilkan lini masa: tahap selesai, sedang berjalan, dan belum, lengkap dengan waktu dan pelaku. Label status diseragamkan di semua layar.'],
        ['tanggal' => '3 Okt 2026', 'judul' => 'Menu Pantau SCM (hanya melihat)', 'isi' => 'Admin Pusat, Manajer, dan Owner kini punya Ringkasan Rantai Pasok, Lacak PO (linimasa dan durasi tiap tahap), Laporan Produksi, Telusur Lot, dan Bahan Mentah — tanpa tombol aksi.'],
        ['tanggal' => '3 Okt 2026', 'judul' => 'Kedaluwarsa di outlet per lot', 'isi' => 'Item berkedaluwarsa dicatat per lot di outlet. Penjualan memakai lot segar lebih dulu, kasir melihat tab Kedaluwarsa di dasbor kasir dan membuang lot yang lewat, Stock Kecil wajib mengisi tanggal kedaluwarsa, dan lonceng memberi peringatan.'],
        ['tanggal' => '3 Okt 2026', 'judul' => 'Harga serah ke outlet', 'isi' => 'Setiap item punya harga serah. Nilai tampil di PO, invoice pengiriman, dan nota kredit retur; laporan produksi menampilkan nilai susut, nilai kredit, dan nilai pengiriman. Nilai antar-PT tidak masuk pendapatan konsolidasi.'],
        ['tanggal' => '3 Okt 2026', 'judul' => 'Produksi stok, susulan, dan cetak A4', 'isi' => 'SPV Produksi bisa memproduksi stok di luar pesanan, memenuhi PO dari stok, mendapat PO susulan otomatis bila produksi kurang, membuang lot kedaluwarsa, dan mencetak SPP, label lot QR, packing list, BA, laporan, serta nota retur.'],
        ['tanggal' => '3 Okt 2026', 'judul' => 'Retur per bahan dengan foto', 'isi' => 'Kasir memilih bahan, jumlah, alasan, dan melampirkan foto bukti (wajib untuk barang rusak). Regional menyetujui, PT Produksi memutuskan ganti baru / kredit / tolak klaim; kelebihan stok diperiksa sebelum masuk gudang. Stok outlet ikut berkurang.'],
        ['tanggal' => '3 Okt 2026', 'judul' => 'Order Masuk & menu produksi', 'isi' => 'SPV Produksi punya antrean Order Masuk, batch dengan hasil vs rencana dan pembatalan, serta menu dikelompokkan: Produksi, Stok, Laporan.'],
        ['tanggal' => '3 Okt 2026', 'judul' => 'Kedaluwarsa per lot (FEFO)', 'isi' => 'Stok gudang dicatat per lot dengan tanggal kedaluwarsa, pengemasan mengambil yang terdekat dulu, peringatan 30 hari, dan tanggal tampil di dokumen pengiriman.'],
        ['tanggal' => '3 Okt 2026', 'judul' => 'QC gagal: kemas ulang atau musnahkan', 'isi' => 'Alasan QC wajib, kemas ulang maksimal 2×, atau musnahkan lalu produksi ulang; statistik mutu ada di Laporan Produksi.'],
        ['tanggal' => '3 Okt 2026', 'judul' => 'Master Item bisnis kopi', 'isi' => '42 item bahan, kemasan, dan operasional dengan satuan beli/stok; outlet hanya boleh membeli item yang ditandai untuk keadaan darurat.'],
        ['tanggal' => '2 Okt 2026', 'judul' => 'Dasbor analitik', 'isi' => 'Filter periode dan outlet, KPI dengan pertumbuhan, tren penjualan, produk terlaris, jam ramai, perbandingan outlet (manajemen).'],
        ['tanggal' => '2 Okt 2026', 'judul' => 'Akun Pengguna', 'isi' => 'Admin Pusat dapat membuat akun, mengubah peran, mereset password, dan menonaktifkan akun.'],
        ['tanggal' => '2 Okt 2026', 'judul' => 'Ekspor dan PDF', 'isi' => 'Ekspor Excel/CSV di semua tabel; PDF untuk slip gaji, invoice pengiriman, dan laporan keuangan.'],
        ['tanggal' => '2 Okt 2026', 'judul' => 'Beri Masukan', 'isi' => 'Tombol di header untuk mengirim temuan dan ide beserta konteks halaman.'],
        ['tanggal' => '2 Okt 2026', 'judul' => 'Keamanan akun', 'isi' => 'Pembatasan percobaan login, sesi panel berakhir otomatis setelah 60 menit tidak aktif, dan keluar dari semua perangkat lain.'],
        ['tanggal' => '2 Okt 2026', 'judul' => 'Jam WIB di header', 'isi' => 'Seluruh waktu kini mengikuti WIB (sebelumnya selisih 7 jam).'],
        ['tanggal' => '2 Okt 2026', 'judul' => 'Lonceng tugas dan log aktivitas', 'isi' => 'Tugas per peran dengan batas waktu, penanda sudah dibaca, serta jejak audit tindakan penting.'],
    ],
];
