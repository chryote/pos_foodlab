# Rekap Progres CBMS — 3 Oktober 2026 (Modul Produksi: Tahap 1, Tahap 2, Fase 3)

Lanjutan dari `Rekap_Progress_2026-10-02.md`. Dokumen ini ditulis agar sesi pengembangan berikutnya
bisa melanjutkan tanpa menelusuri ulang. Detail teknis & perintah: `docs/CATATAN-TEKNIS.md`; riwayat per perubahan: `CHANGELOG.md`.

## 1. Kondisi sistem saat ini
| Hal | Status |
|---|---|
| Test | 450 test lulus (`php artisan test`, DB terpisah `erpkopibooth_test`; `phpunit.xml` memory_limit 768M karena render PDF) — setelah audit & perbaikan modul Produksi s.d. Admin Pusat (2b-2t) |
| Data dummy | Sudah dibangun ulang bersih (`php artisan dummy:rebuild --force`), lot outlet sudah terisi, tanpa data uji tersisa |
| Cache view | `php artisan view:cache` sudah dijalankan (WAJIB setelah ubah Blade / `optimize:clear`, lihat docs/CATATAN-TEKNIS.md) |
| Backup titik pulih | `_backups/db_before_tahap1_20261003.sql`, `db_before_tahap2_20261003.sql`, `db_before_fase3_20261003.sql`, `db_before_perbaikan_produksi_20261003.sql`, `db_before_perbaikan_packing_20261003.sql`, serta seri backup 4 Okt (lihat 2g) |
| Akun uji | `tes.spv` + kasir Wilayah 2 `w2.*` (password `Demo@2026`, tanpa wajah; akun lama `tes.kasir` sudah dipensiunkan); demo: `spvproduksi`, `owner`, `admin`, `manajerholding` (password `Demo@2026`) |

## 2. Yang selesai (semua sudah direview/diverifikasi kecuali dicatat di bagian 5)
### Tahap 1 — SPV Produksi
Order Masuk (antrean PO disetujui + prioritas), batch dengan rencana vs hasil + pembatalan, stok gudang per lot
(kedaluwarsa + FEFO, `warehouse_stock_lots`), QC gagal → kemas ulang (maks 2×) / musnahkan + produksi ulang,
Laporan Produksi (PDF + Excel), menu dikelompokkan (Produksi / Stok / Laporan), kedaluwarsa tampil di dokumen pengiriman.
### Tahap 2 — Retur
Retur per bahan + foto (POS `ReturForm.jsx`), stok outlet keluar saat Regional approve (rusak) / Pengiriman ambil (kelebihan),
keputusan SPV Produksi (ganti baru → PO `source=retur` / kredit / tolak klaim), pemeriksaan kelebihan stok → lot `RETUR-id`.
### Fase 3 (semua keputusan disetujui user)
- **3A**: lot kedaluwarsa diblokir dari packing + aksi Buang lot (alasan wajib, BA); qty packing ≤ PO; produksi kurang →
  alasan wajib + PO susulan otomatis (`source=susulan`, `parent_po_id`); halaman Bahan Mentah (placeholder "Segera").
- **3B**: Produksi Stok (`kind=stok`, tanpa PO/persetujuan, saran dari target `config/production.php` stock_days=3),
  Penuhi dari Stok (`kind=dari_stok`, stok batch selesai-belum-dikemas dicadangkan), cetak A4 via dompdf (`DocumentPdf`):
  SPP, Label Lot QR (`App\Support\Qr`), Packing List, BA Pemusnahan/Buang, Laporan Produksi, Nota Retur.
- **3C**: harga serah tingkat 1: `ingredients.transfer_price` (default biaya×1,2) di-snapshot ke `unit_price` PO item /
  invoice item / retur item (hook `creating`); nota kredit; nilai susut memakai `cost_per_unit` (biaya produksi estimasi);
  retur ganti baru Rp0; laporan keuangan: HPP pakai harga serah + kolom info "Kirim Internal" (tidak masuk konsolidasi); tanpa utang-piutang antar PT.
- **3D**: stok outlet per lot (`outlet_stock_lots`, hanya item `track_expiry`): lot dibuat saat invoice disetujui
  (`DeliveryInvoiceService::approve`), FEFO penjualan (lot segar dulu, kedaluwarsa dipakai terakhir), Stock Kecil wajib tanggal,
  tab "Kedaluwarsa" di dasbor kasir + Buang, closing stock dibatasi item relevan (`OutletStockScope`), peringatan lonceng
  (`alert_kedaluwarsa_outlet`, Regional per region, manajemen semua), halaman Telusur Lot (`LotTraceService`).
  Perintah: `php artisan scm:rebuild-outlet-lots`.
- **3E**: menu "Pantau SCM" read-only (Admin Pusat/Manajer/Owner): Ringkasan Rantai Pasok (`PantauScm`), Lacak PO (`LacakPo`),
  Laporan Produksi, Telusur Lot, Bahan Mentah.

### 2b. Audit & perbaikan modul Produksi (3 Okt malam) — semua selesai & diverifikasi
Audit ulang (kode, 234 test, data dev, browser) menemukan 6 masalah; semuanya sudah diperbaiki dengan tes regresi (`ProduksiPerbaikanTest`, 25 test):
1. **Produksi Stok tak bisa dipakai** — batch `stok` kini tidak mencadangkan stok (`reservedQty` memfilter jenis batch).
2. **Selesaikan batch ganda menggandakan stok** — `finish/cancel/start` mengunci & memeriksa ulang status dalam transaksi.
3. **Klaim retur barang rusak melebihi invoice** — batas per invoice kini kumulatif (retur ditolak tidak dihitung).
4. **`finish()` menerima bahan di luar PO / jumlah negatif** — divalidasi di service.
5. **Opname/buang lot bisa menghabiskan stok batch selesai-belum-dikemas** — kini perlu konfirmasi (peringatan di form, tercatat di log); jalan keluar baru **Lepas Batch** (PO kembali ke Order Masuk, sisa stok jadi stok bebas).
6. **Lot koreksi tanpa kedaluwarsa** — koreksi yang menambah bahan berkedaluwarsa wajib bertanggal (default masa simpan).
Data: 22 item yang belum berbiaya diisi perkiraan (migrasi + seeder); **`dummy:rebuild` tidak lagi menghapus master item & resep**; data dev dibangun ulang bersih. Semua angka perkiraan ada di `docs/Asumsi_Sementara.md`.

### 2c. Audit & perbaikan modul Packing (3 Okt malam) — semua selesai & diverifikasi di browser
Audit menemukan 6 masalah kode + masalah tampilan; semuanya diperbaiki dengan tes regresi (`PackingPerbaikanTest`, 17 test):
1. **Kemas ganda memotong stok dua kali** — `pack/qc/repack/destroy/start` mengunci paket & memeriksa ulang status dalam transaksi; satu batch = satu paket (indeks unik `packing_orders.production_batch_id`).
2. **Jumlah negatif menambah stok** & 3. **kemas melebihi hasil batch** (memakai stok bebas) — jumlah divalidasi: ≥ 0, hanya bahan hasil batch, ≤ hasil batch dan ≤ pesanan PO, minimal satu bahan > 0.
4. **Kemas kurang tanpa jejak** — keputusan user: opsi A. Bahan dikemas kurang dari hasil batch (termasuk yang tidak dikemas) → alasan wajib + PO susulan otomatis (bisa dimatikan); sisa barang jadi stok bebas; alasan tampil di tabel/detail/Packing List.
5. **QC bisa ditimpa dari halaman basi** — dikunci (lihat 1).
6. **Batch stok dihitung "menunggu dikemas"** (dasbor 10 → 3, lonceng, pilihan Mulai Packing) — scope `ProductionBatch::awaitingPacking()`.
Tampilan: aksi di kiri tabel (dulu di luar layar 1440 px), detail paket "Yang harus dikemas", Packing List memuat Dipesan + bahan tidak dikemas, `packed_by` = pengemas yang mencatat. Data dev dibangun ulang bersih.

### 2d. Alur penerimaan barang di outlet (3 Okt malam) — selesai, diuji end-to-end di browser
Keputusan: status PO dibedakan (`tiba` → `diterima_outlet` → `diterima`) dan persetujuan Pusat berdasarkan PENGECUALIAN (klien: "ikuti saran kita dulu"). Sah otomatis bila jumlah sesuai kiriman; kurang → stok naik sesuai yang ada + alasan/foto + Pusat tetapkan penanggung; lebih → langsung diterima & dicatat (keputusan akhir: tidak ditahan); manual → menunggu Pusat; cek ulang → kasir koreksi. Nilai kekurangan DITAGIHKAN ke PT penanggung (menu Tagihan Selisih, `receiving_claims`); Laporan Produksi memuat ringkasan per penanggung dan kelebihan. Temuan penting: sebelumnya `qty_kirim` disamakan dengan input kasir sehingga selisih tak pernah terdeteksi. Lini masa PO di semua peran, label status seragam (`PoStatus`), kolom waktu QC lolos. Tes `PenerimaanBarangTest` (22). Detail: `docs/CATATAN-TEKNIS.md` bagian "Penerimaan barang di outlet", angka asumsi: `docs/Asumsi_Sementara.md` bagian 7.

### 2e. Audit ulang SPV Packing (4 Okt) — UI/UX diperbaiki, diuji di browser
Audit ulang fitur + UI/UX menemukan 1 bug (alasan tampil kode mentah di lini masa) dan 9 masalah UX; semua diperbaiki: **paket dibuat otomatis** saat batch selesai (tanpa "Mulai Packing"), antrean berurutan prioritas + lama menunggu + lewat batas, pencarian mencakup outlet, label status seragam (`PackingStatus`), dasbor dengan daftar "Perlu dikerjakan sekarang" + kartu bisa diklik + lencana menu, tabel muat di tablet, detail paket dirapikan (tabel tunggal berformat, lini masa ringkas, pengemas kosong sampai dikemas). Ditunda (tunggu klien): foto bukti / daftar periksa QC. Detail: `docs/CATATAN-TEKNIS.md` bagian "Packing: paket otomatis & antrean kerja".

### 2f. Packing: bukti QC & fitur lanjutan (4 Okt) — selesai, diuji di browser
Keputusan user: foto bukti WAJIB. QC lolos = daftar periksa lengkap + foto; QC gagal = alasan + foto; catatan serah terima untuk Pengiriman; daftar ambil FEFO sebelum mengemas; label paket kotak luar (QR); Laporan Packing; pencarian header (Packing, Pengiriman, Retur, Tagihan Selisih). Alasan utama: nilai kekurangan penerimaan kini ditagihkan ke PT penanggung, jadi Pusat butuh bukti kondisi paket saat diserahkan. Detail: `docs/CATATAN-TEKNIS.md` bagian "Packing: bukti QC, daftar ambil, label, laporan"; asumsi daftar periksa: `docs/Asumsi_Sementara.md` bagian 8.

### 2g. Packing: audit akhir & penutup modul (4 Okt) — SELESAI, diuji di browser, 355 test lulus
Modul Packing dinyatakan **selesai & siap review klien**. Keputusan user: setuju semua temuan, foto privat + kompres dikerjakan sekalian. Isi:
- **Foto QC privat + dikompres**: disk `local` (`storage/app/private/qc`), `App\Support\QcPhotos` (kompres JPEG maks 1600px, tautan bertanda tangan 20 menit, fallback foto lama di disk publik); `/storage/qc/...` tanpa tanda tangan = 403. **Backup wajib mencakup `storage/app/private`.**
- **Bukti Packing terlihat Admin** (detail invoice, modal Validasi, detail tagihan) dan **SPV Produksi** (catatan + foto QC gagal di detail batch).
- **Tarik ke QC** (`PackingOrderService::recall`) untuk paket lolos QC yang belum diambil Pengiriman; keputusan lolos yang dibatalkan disimpan di `qc_history` (foto tidak tertimpa).
- **Tambah Bukti** (`addEvidence`, hanya menambah, kolom `qc_addenda`) dan **Jumlah kardus** (`box_count`, wajib saat QC lolos, default jumlah dus di Label, tampil di Packing List/detail/bukti Admin).
- **Tagihan selisih terlihat PT penanggung** (SPV Packing/Pengiriman, hanya baca, "Lihat Bukti", lonceng `claim_pt_*`).
- **Dasbor**: filter cepat (Menunggu diambil / Sudah diambil / Diserahkan 7 hari), info "diambil kapan oleh siapa", kartu "Menunggu Diambil Pengiriman" + "Sudah Diserahkan (7 hari)"; **bug 9 widget dasbor tidak menyegar otomatis diperbaiki** (`$pollingInterval` hanya bekerja di widget bawaan Filament; widget ber-view kustom wajib `wire:poll`).
- **Cetak vs Unduh untuk SEMUA dokumen PDF**: Cetak = tab baru (inline, rute bertanda tangan di dalam panel + cek hak akses ulang), Unduh = file; satu pintu `App\Support\Documents` + `DocumentActions`.
- N+1 daftar Packing dibereskan (154 query/25 baris -> eager load).
- Backup titik pulih: `_backups/db_before_final_packing_20261004.sql`, `db_before_kardus_koreksi_20261004.sql`, `db_before_dokumen_cetak_20261004.sql`, `storage_public_20261004/`, `storage_private_20261004/`. Tes: `PackingAuditAkhirTest` (19), `PrintDocumentsTest`. Detail teknis: `docs/CATATAN-TEKNIS.md` bagian "Packing: audit akhir" dan "Dokumen PDF: Cetak vs Unduh".
- **Sengaja ditunda / pertanyaan klien**: sanggahan PT atas tagihan selisih; Pengiriman menolak paket saat serah terima (dirancang di audit Pengiriman); kolom "kardus diterima" di invoice outlet; pindai QR/barcode (QR di Label Paket belum dibaca siapa pun; manfaat utama untuk kurir & kasir, bukan staf Packing; label lot gudang perlu bila mau cek FEFO); biaya/upah packing (keputusan klien + akuntan: tagihan antar-PT vs pusat biaya); notifikasi WhatsApp; belum diuji dengan ribuan paket.

### 2h. SPV Pengiriman: audit & perbaikan (4 Okt) — SELESAI, diuji di browser (termasuk POS kasir), 365 test lulus
Keputusan user: setuju semua saran (kasir boleh menerima saat masih di jalan; Tolak Paket + Lapor Kendala; Surat Jalan; sanggahan PT ditunda; sisanya dikerjakan semua). Isi:
- **Kasir tidak lagi terkunci**: boleh mengonfirmasi penerimaan walau pengiriman `dalam_perjalanan` → otomatis `terkirim` (sumber `outlet`, `delivered_by` = kasir); POS menampilkan "— masih di jalan".
- **Mulai Pengiriman banyak paket** (`dispatchMany`), ekspedisi dari `config/shipping.php` + "Lainnya", `tracking_no`, kardus dicocokkan fisik (`boxes_picked`); kotak "Siap diambil dari Packing" (widget header).
- **Tolak Paket** (kembali ke antrean QC Packing lewat `recall`, alasan `ditolak_pengiriman`), **Lapor Kendala** (`shipment_incidents`, foto wajib untuk rusak, hanya menambah), **Konfirmasi Tiba** dengan catatan/foto/pelaku; semuanya terlihat di bukti Admin (invoice, modal Validasi, detail tagihan).
- **Surat Jalan** PDF (Cetak/Unduh, 3 tanda tangan), **Laporan Pengiriman** (`ShippingReportService`), dasbor (kartu bisa diklik + daftar kerja), tabel (aksi di kiri, urut di-jalan-terlama, filter cepat, tanda lewat 48 jam, N+1 dibereskan), lencana menu.
- Backup: `_backups/db_before_pengiriman_20261004.sql`, `storage_private_pengiriman_20261004/`. Tes: `PengirimanAuditTest` (10) + `PenerimaanBarangTest` disesuaikan. Detail: `docs/CATATAN-TEKNIS.md` "Pengiriman: audit", asumsi `docs/Asumsi_Sementara.md` bagian 9.
- **Ditunda / pertanyaan klien**: sanggahan PT atas tagihan selisih (tunggu keputusan cara penagihan antar-PT); surat jalan gabungan per kendaraan; ETA/pelacakan resi otomatis; ongkos kirim; alur retur ambil (tombol "Tandai Diambil") belum diaudit mendalam; kolom "kardus diterima" di invoice outlet; pindai QR.

### 2i. SPV Regional: audit & perbaikan (4 Okt) — SELESAI, diuji di browser (panel + overlay kasir), 374 test lulus
Keputusan user: setuju semua (cooldown 3 hari, alasan wajib, konteks stok, info kasir, hitungan info pembatalan/setoran, Laporan Region). Isi:
- **Bug**: PO otomatis yang ditolak SPV muncul lagi dalam 15 menit → `AutoOrderGenerator` menahan item+outlet 3 hari (`config/ordering.php`).
- **Alasan wajib**: tolak PO, tolak retur, ubah jumlah PO (`decision_note`); PO semua jumlah 0 ditolak; galat di overlay kasir kini tampil (dulu diam-diam).
- **Konteks**: `PurchaseOrderContext` (stok, min, par, nilai) di modal Setujui, detail PO, dan kartu approval kasir; kasir melihat keputusan order bahan terakhir + alasan (tab Penerimaan Barang).
- **UI**: antrean urut prioritas, filter cepat, aksi di kiri, lencana, `RegionWorkListWidget`, kartu bisa diklik + hitungan info pembatalan/setoran; **Laporan Region** baru. `tes.spv` kini melewati wajah di overlay SPV (review saja).
- Backup: `_backups/db_before_regional_20261004.sql`. Tes: `RegionalAuditTest` (9); tes lama disesuaikan (ReturnsTest, ProduksiPerbaikanTest, ActivityLogTest). Detail: `docs/CATATAN-TEKNIS.md` "SPV Regional: audit", asumsi `docs/Asumsi_Sementara.md` bagian 10.
- - Halaman Ringkasan Modul `/` kini menampilkan kartu **Akun Uji Kasir/SPV Regional (tanpa wajah)** untuk klien (kasir Wilayah 2, `tes.spv` / `Demo@2026`), otomatis hilang bila `REVIEW_DEMO_FACE_BYPASS` dimatikan.
- **Ditunda / pertanyaan klien**: pembatalan transaksi & ambil setoran tetap di kasir (butuh kehadiran fisik); notifikasi ke outlet di luar aplikasi; PO manual dari SPV; batas nilai PO yang butuh persetujuan lebih tinggi.

### 2j. 6 outlet demo dalam 2 wilayah (4 Okt) — SELESAI, diuji di browser, 379 test lulus
Permintaan user: klien bingung karena akun dengan dan tanpa wajah bercampur di outlet yang sama → dibuat 6 outlet / 2 wilayah, nama kelurahan/desa Yogyakarta, satu wilayah = satu kecamatan, username kredensial harian memakai nama outlet. Isi: Wilayah 1 (Kec. Gondokusuman: Kotabaru, Terban, Demangan; `spv1`; wajib wajah) dan Wilayah 2 (Kec. Depok, Sleman: Caturtunggal, Condongcatur, Maguwoharjo; `tes.spv`; kasir `tes.kasir` / `w2.*`; TANPA wajah; riwayat 14 hari). SPV tiap wilayah hanya melihat outlet wilayahnya (diuji: tes.spv hanya melihat 3 outlet Depok; spv1 tetap kena langkah wajah; kasir Caturtunggal masuk tanpa wajah). Halaman Ringkasan Modul dibagi per wilayah. Detail: `docs/CATATAN-TEKNIS.md` "6 outlet demo dalam 2 wilayah", asumsi `docs/Asumsi_Sementara.md` bagian 11. Backup: `_backups/db_before_6outlet_20261004.sql` (ukuran kecil karena diambil setelah `dummy:rebuild` gagal sebagian — pakai `db_before_regional_20261004.sql` sebagai titik pulih penuh).
- **Temuan penting**: `dummy:rebuild` sempat gagal di tengah jalan sejak alasan tolak/revisi jadi wajib (seeder belum menyertakan alasan) dan data dev tinggal sebagian; kini diperbaiki dan dibangun ulang penuh (11.673 order, 6 outlet).
- Kekurangan: kredensial kasir wilayah 1 lama (`rangga`, `dewi`, `yusuf`, `dm.kasir*`) belum punya wajah terdaftar kecuali satu; klien mendaftarkan wajahnya sendiri.

### 2k. Login terbuka masa review (4 Okt) — SELESAI, diuji di browser (peramban baru tanpa cookie), 389 test lulus
Masalah: klien harus kembali ke Ringkasan Modul tiap pindah peran/outlet karena gerbang token (cookie hanya mengingat satu token terakhir; tanpa token = 404). Solusi (disetujui user): flag `REVIEW_OPEN_LOGIN` — halaman login staf & kasir/SPV bisa dibuka langsung, PT ditentukan dari akun, outlet dari username kredensial harian (memuat nama outlet) atau wilayah SPV; cookie token dipasang otomatis. Diuji: admin langsung login; `spvproduksi` dengan cookie token Holding berpindah ke PT Produksi; `tes.spv` masuk; kredensial `caturtunggal-1004` dan `kotabaru-1004` mendeteksi outlet masing-masing dari cookie outlet lain; `/pos`, `/pos/dashboard`, `/pos/spv` tetap 404 tanpa token. Temuan sampingan diperbaiki: login kasir sebelumnya melewatkan wajah untuk SEMUA SPV Regional bila flag demo menyala (kini hanya akun uji, `spv1` wajib wajah). Kotak "Login langsung" di Ringkasan Modul sudah dihapus atas permintaan user; susunan kartu: Holding (Manajer/Owner, Admin Pusat), Perusahaan Afiliasi (SPV Produksi/Packing/Pengiriman), Wilayah 1, Wilayah 2. Detail: `docs/CATATAN-TEKNIS.md` "Login terbuka masa review", asumsi bagian 12. Backup: `_backups/db_before_login_terbuka_20261004.sql`. **Sebelum go-live: hapus `REVIEW_OPEN_LOGIN`.**
- Catatan proses: perubahan ini sempat diblokir pemeriksaan izin otomatis Claude Code; skrip perubahan dijalankan sendiri oleh user di terminal.

### 2l. Admin Pusat: audit & perbaikan (4 Okt) — SELESAI, diuji di browser, 399 test lulus
Backup: `_backups/db_before_admin_pusat_20261004.sql`. Disetujui user (kecuali status "Dibayar" Penggajian yang ditunda jadi pertanyaan klien).
- **Setoran Kas**: modal Konfirmasi Lunas berisi jumlah diterima (default = diambil), selisih, catatan wajib bila beda (> Rp0,5), foto bukti setor opsional (disk privat, dikompres). Kolom baru `received_amount`, `variance_note`, `proof_path`. Detail menampilkan rincian per shift. Menu diganti nama "Setoran Kas" + lencana jumlah menunggu; urut terlama menunggu dulu; filter "Perlu tindakan".
- **Dasbor Admin**: widget "Perlu diputuskan sekarang" (invoice menunggu, setoran, tagihan terbuka, gaji draft, masukan baru), urut lewat-batas dulu, tautan terfilter, polling 15 detik.
- **Antrean/menu**: Penggajian draft di atas + filter "Perlu tindakan"; aksi tabel di kiri (Pegawai, Akun, Master Item, Setoran, Penggajian); "Bahan Mentah (Segera)" disembunyikan dari menu selama review; Master Item masuk grup "Master Data".
- **Laporan Region** kini bisa dibuka Admin dan manajemen (grup Pantau SCM, filter Wilayah, semua outlet); SPV Regional tetap hanya wilayahnya.
- Tes baru: `AdminPusatAuditTest` (8). Tiga hal yang semula belum diaudit (Laporan Keuangan, penugasan SPV Regional, Masukan Pengguna) sudah dikerjakan di 2m.

### 2m. Admin Pusat lanjutan: Laporan Keuangan, SPV Regional, Masukan, gaji "Dibayar" (4 Okt) — SELESAI, diuji di browser, 405 test lulus
Backup: `_backups/db_before_admin_lanjutan_20261004.sql`.
- **Laporan Keuangan** (temuan audit): (1) gaji PT Holding tidak ikut konsolidasi -> kini ikut (Holding tampil pertama, beban payroll naik); (2) gaji periode draft ikut dihitung tanpa tanda -> kini ada label "gaji belum final" + peringatan; (3) "Kas terkonfirmasi" memakai jumlah diambil -> kini jumlah diterima. TIDAK diubah (pertanyaan klien): HPP konsolidasi memakai harga serah sehingga laba grup belum mengeliminasi margin internal PT Produksi, dan biaya riil PT Produksi (bahan baku) belum dilacak.
- **Penugasan SPV Regional**: peran panel dan peran outlet wajib berpasangan (menolak akun setengah jadi); dasbor Admin memperingatkan outlet tanpa SPV Regional aktif. Dua SPV di satu outlet tetap diizinkan (pertanyaan klien).
- **Masukan Pengguna**: tangkapan layar kini privat + dikompres (foto lama tetap terbaca); semua pengguna panel punya "Masukan Saya" (hanya miliknya, lengkap dengan catatan Admin); daftar Admin urut baru -> diproses, prioritas tinggi dulu; filter bawaan "baru & diproses"; aksi di kiri.
- **Penggajian "Dibayar"**: status baru setelah Final lewat tombol "Tandai dibayar" (tanggal transfer + catatan, terkunci, tercatat di log); tugas dasbor "Gaji final belum ditandai dibayar" (SLA 72 jam). Komponen gaji lanjutan (lembur/potongan/bonus) tetap pertanyaan klien.

### 2n. Tiga pertanyaan klien diimplementasikan sementara (4 Okt) — SELESAI, diuji di browser, 409 test lulus
Keputusan user: implementasikan dulu dengan aturan sementara supaya ERP terlihat berjalan penuh, sesuaikan setelah klien menjawab. Backup: `_backups/db_before_konsolidasi_20261004.sql`.
- **Konsolidasi**: PT Produksi kini punya pendapatan (pengiriman diterima x harga serah) dan HPP (x biaya produksi bahan); total konsolidasi mengeliminasi penjualan internal dari pendapatan DAN HPP (baris eliminasi tampil; laba tidak berubah oleh eliminasi). Asumsi: selisih waktu kirim vs pakai di outlet belum diperhitungkan; PT Packing/Pengiriman tanpa tarif jasa antar-PT.
- **Satu outlet = satu SPV Regional aktif**: penugasan (buat/ubah akun) dan pengaktifan kembali ditolak bila outlet sudah dipegang SPV aktif lain (pesan menyebut namanya); SPV nonaktif tidak memegang outlet.
- **Komponen gaji**: tabel `payslip_components` (tambahan/potongan, nama, nominal); aksi "Tambahan / potongan" per slip (Admin Pusat, hanya periode draft); total = pokok + tambahan - potongan, tidak boleh negatif; generate ulang tidak menghapus komponen; muncul di slip PDF dan laporan keuangan. Tanpa hitung otomatis (lembur dari absensi dsb.) — itu aturan klien.

### 2o. Manajer Holding & Owner: audit & perbaikan (4 Okt) — SELESAI, diuji di browser (kedua akun), 416 test lulus
Backup: `_backups/db_before_manajer_owner_20261004.sql`. Audit: semua 11 halaman menu terbuka tanpa error dan tanpa tombol pengubah data; 16 halaman kerja (Akun, Setoran, Gaji, Master Item, PO, Retur, Packing, Pengiriman, dsb.) ditolak 403 untuk keduanya.
- **Dasbor**: widget "Perlu perhatian" (`ManagementAttentionWidget`) — peringatan (stok kosong, QC gagal, selisih kas, kedaluwarsa) + antrean tertahan (setoran + nilai Rp, penerimaan, tagihan, gaji draft/final belum dibayar, PO/retur menunggu SPV Regional, outlet tanpa SPV Regional), lewat batas di atas, tautan ke LAPORAN (bukan halaman aksi). Strip "Keuangan bulan ini" (`FinanceSnapshotWidget`): pendapatan, laba bersih konsolidasi, kas terkonfirmasi, setoran tertahan. Aksi cepat: + Ringkasan Rantai Pasok, Laporan Region.
- **Laporan Keuangan**: pembanding bulan lalu (persen; laba = selisih rupiah). Bulan berjalan hanya menampilkan angka bulan lalu penuh (persen akan menyesatkan). Panduan Manajer & Owner diperbarui.
- **Performa (temuan sampingan)**: HPP dihitung dengan memuat ribuan `order_items` lewat Eloquent (3,7 dtk/bulan, dua kali setelah pembanding) -> diganti satu query agregat (0,27 dtk, angka identik).
- Manajer dan Owner masih identik (menu/akses/dasbor) — pertanyaan klien. Tes baru: `ManagerOwnerAuditTest` (7).

### 2p. Kasir POS: audit terhadap catatan klien & perbaikan (4 Okt) — SELESAI, diuji di browser, 428 test lulus
Dasar: `Downloads\Custom ERP\wireframe\pos\catatan aplikasi POS.txt` dicocokkan baris demi baris dengan kode. Backup: `_backups/db_before_pos_perbaikan_20261004.sql`. Data uji alur browser dibersihkan dengan memulihkan DB.
- **Kupon (BARU)**: tabel `coupons`, `CouponService`, menu Admin "Kupon" (Kas & Keuangan; Admin membuat/membatalkan, manajemen melihat). Kode sekali pakai `KPN-XXXX-XXXX`, berlaku semua produk (keputusan user), menggantikan penuh total, masa berlaku default 30 hari, outlet opsional. Pembayaran kupon di kasir (tab Tunai/Kupon); kupon tidak masuk kas, total penjualan, pendapatan keuangan/analitik/Laporan Region (HPP tetap dihitung); jumlah transaksinya tampil. Siapa yang berhak diinformasikan lewat WhatsApp (di luar sistem); pengiriman otomatis lewat kirim.dev BELUM dibuat (butuh template WhatsApp baru yang disetujui Meta).
- **Scan Invoice**: tombol palsu yang mengarang nomor acak dihapus; diganti pindai kamera sungguhan (jsQR) membaca QR Surat Jalan (`CBMS|KIRIM|id|batch|po`) dan langsung memilih pengiriman masuk yang cocok (QR lain ditolak/diisikan dengan peringatan).
- **Cetak struk**: struk sungguhan. Mode Bluetooth (ESC/POS lewat Web Bluetooth, default bila didukung), USB (WebUSB), atau dialog cetak peramban (cadangan); pengaturan per perangkat (tombol roda gigi di kasir: mode, lebar 58/80 mm, hubungkan, uji cetak). "Transaksi Baru" tetap terkunci sampai struk tercetak; bila printer bermasalah ada "lanjut tanpa struk" yang tercatat di log. BELUM diuji dengan printer fisik (hanya isi ESC/POS dan jalur dialog cetak yang diuji).
- **Antrian**: popup konfirmasi untuk Tandai Siap dan Sudah Diambil; lencana di tombol Antrian (kuning menunggu / hijau disetujui / abu-abu ditolak) dan banner hijau "Pembatalan disetujui" (abu-abu bila ditolak) sampai kasir menekan Mengerti. Perbaikan keamanan: aksi antrian/pembatalan kini terkunci ke outlet perangkat (sebelumnya id outlet lain bisa dipanggil).
- **Tutup shift** diblokir selama ada pembatalan menunggu keputusan SPV (agar total tunai tidak berubah sesudah kas diserahkan).
- **Kas SPV**: server mencatat jumlah menurut sistem (kas fisik - modal per shift); bila yang diambil berbeda, catatan wajib; Admin melihat "menurut sistem", diambil, dan catatan saat konfirmasi.
- **Kerugian stok** (closing stock): nilai rupiah dihitung (selisih kurang x biaya produksi), peringatan di lonceng Admin/Manajer/Owner dan SPV Regional (wilayahnya), kolom di Laporan Region; pesan di kasir kini jujur.
- Konfirmasi tambah item tetap hanya untuk item yang sama (keputusan user). Tes baru: `PosAuditTest` (12).
- Belum/menunggu: printer fisik (Bluetooth/USB) perlu diuji di tablet klien dan domain produksi wajib HTTPS (syarat kamera & Bluetooth); template WhatsApp kupon; Web Bluetooth tidak ada di Safari/iOS.

### 2q. Menu & Resep + pengaman stok kasir (4 Okt) — SELESAI, diuji di browser, 439 test lulus
Permintaan user: menu disesuaikan dengan bahan yang stoknya ada di database (menu lama "general"), pengurangan stok per menu. Backup: `_backups/db_before_menu_resep_20261004.sql`.
- **Temuan awal**: 9 menu hanya memakai 17 dari 42 bahan; **Kopi Susu Gula Aren rugi** (biaya serah Rp13.476 > harga Rp13.000), Cappuccino 18% dan Americano 21%; tidak ada layar mengelola menu (hanya seeder); stok bisa minus.
- **Menu awal (asumsi, `RecipeDummySeeder`)**: 20 menu (11 baru: Latte, Vanilla Latte, Cappuccino Caramel, Caramel Latte, Hazelnut Latte, Kopi Kelapa, Teh Susu Boba, Milo, Coklat Cookies, Matcha Oat, Es Kelapa Susu) memakai 35 dari 42 bahan. Takaran per cup dibuat realistis (mis. Selezione 6 g, sebelumnya 18 g); harga = max(harga lama, biaya serah / 0,55 dibulatkan ribuan) -> semua margin >= 45%. Harga naik: Gula Aren 13->16rb, Coklat Susu 13->17rb, Matcha Latte 16->17rb. Bahan belum terpakai: sachet Classic, gula aren padat, krimer (2), foam susu, kantong takeaway. Stok awal bahan baru di 6 outlet dev diisi 80 porsi.
- **Layar Admin "Menu & Resep"** (grup Master Data): tabel menu dengan biaya bahan + margin berwarna (merah < 40%, kuning < 45%), filter margin rendah; form menu + resep (minimal 1 bahan, takaran, biaya & margin langsung terhitung). Admin Pusat mengatur, Manajer/Owner melihat; menu tidak dihapus, hanya dinonaktifkan; perubahan tercatat di log (`menu.created/updated`).
- **Pengaman stok kasir** (`config/pos.php`, `POS_OUT_OF_STOCK_MODE` = `block` (bawaan, keputusan user) atau `warn`): menu yang bahannya tidak cukup berlabel "Stok habis" dan tak bisa ditambah; label "Sisa N" bila <= 5 porsi; tombol + keranjang dibatasi sisa porsi; server menolak pesanan yang melebihi stok (jumlah bahan dijumlahkan lintas menu, baris stok dikunci, cek + pengurangan stok dalam satu transaksi). Menu nonaktif tak bisa dijual walau permintaan dipalsukan.
- Resep lama berubah, jadi HPP di laporan keuangan data dummy lama ikut berubah. Tes baru: `MenuResepTest` (10).
- Penyesuaian tampilan (setelah review user): kartu menu lebih ringkas (grid `auto-fill` min 9,5rem: 5 kolom di 1280, 4 kolom di 1024) dan header kasir bisa membungkus. Untuk peragaan, stok **Oat milk** dikosongkan di keenam outlet dev (Matcha Oat berlabel "Stok habis"); pulihkan lewat Penerimaan Barang / Stock Kecil / Closing Stock atau isi ulang stoknya.
- Belum: resep/harga final dari klien (ubah lewat layar Menu & Resep); foto menu; bahan "tidak terpakai" di atas.

### 2r. Kasir: audit tampilan menyeluruh + "Sentuh & Hierarki" (4 Okt) — SELESAI, diuji di browser (tablet 1024), 439 test lulus
Audit memakai tangkapan layar semua layar kasir + pengukuran. Temuan utama: hampir semua kontrol 32 px (target sentuh tablet 44-48 px), banyak teks 12 px, header dengan 8 tombol sama berat, dialog pembayaran tanpa angka dominan, antrian satu kolom, layar TV kecil. Backup: `_backups/db_before_sentuh_hierarki_20261004.sql` (+ salinan JS `_backups/js_before_sentuh/`).
- Diperbaiki: ukuran kontrol (komponen `button`/`input` bersama: default 48 px, sm 44 px), huruf minimal 13 px, header (Lainnya), dialog pembayaran, keranjang (subtotal, sorot), lencana stok solid, toast tiap tambah dihapus, antrian 2 kolom, layar TV besar, kartu menu seragam 112 px (5/4/2 kolom di 1280/1024/potret).
- Hasil ukur ulang di tablet: 0 kontrol di bawah 44 px di semua layar kasir.
- Lanjutan (selesai): Closing Stock dan Penerimaan Barang dikelompokkan per jenis bahan (`IngredientGroups`) dengan progres "x/35 terisi", pencarian, filter "Belum diisi", dan bar simpan menempel. Hasil browser: 8 kelompok, progres/filter/pencarian berfungsi, 0 kontrol < 44 px.
- Belum (prioritas rendah): identitas visual bertema kopi.

### 2s. Dashboard kasir lebar, Stok Outlet, Belanja Bahan terintegrasi Pengeluaran (4 Okt) — SELESAI, diuji di browser, 447 test lulus
Hasil diskusi dengan user (keputusan: satu nota boleh banyak bahan, cukup total nota, cukup satu foto barang, nama tab "Stok Outlet", bahan yang boleh dibeli tetap 5). Backup: `_backups/db_before_belanja_bahan_20261004.sql` (+ salinan JS `_backups/js_before_belanja/`).
- **Tata letak lebar**: Dashboard Kasir tidak lagi dikunci 670 px di tengah; dua kolom per tab (formulir | daftar/riwayat), grid kartu untuk Stok Outlet dan Kedaluwarsa; Closing Stock dua kolom di layar lebar.
- **Stok Outlet** (menggantikan "Stock Kecil"): semua bahan outlet per kelompok dengan stok sistem, status aman/menipis/habis (batas min/par), kedaluwarsa terdekat, pencarian + filter, lencana jumlah yang menipis/habis. Hanya dilihat.
- **Belanja Bahan** (di tab Pengeluaran, pilihan "Belanja bahan" | "Pengeluaran lain"): satu nota untuk banyak bahan, satu total nota, foto nota + foto barang WAJIB, kedaluwarsa wajib untuk bahan berlot. Satu transaksi database: `Expense` (kategori `belanja_bahan`) + `expense_items` + stok/lot bertambah + `stock_movements` bertaut (`ref_type=expenses`). Batas Rp100rb per transaksi / Rp300rb per shift (`ExpenseService`, baris shift dikunci). Gagal = tidak ada yang tercatat dan foto dibuang. Belanja SATU bahan dengan harga per unit > 1,5x harga master ditandai "Perlu ditinjau" (tidak diblokir; `kas.purchase_price_flag_ratio`). Foto kini di disk privat + dikompres. Kategori "Es batu"/"Kemasan" dipindah ke belanja bahan (data lama tetap tampil); "Pengeluaran lain" hanya gas, kebersihan, transport, lain-lain.
- **Layar Admin "Pengeluaran Outlet"** (Kas & Keuangan): semua pengeluaran + bahan dibeli + foto nota/barang; manajemen semua outlet, SPV Regional hanya wilayahnya; filter "Perlu ditinjau" (lencana menu = jumlah 7 hari terakhir), outlet, jenis, tanggal. Hanya dilihat.
- **Bug ditemukan tes**: Dashboard Kasir 500 bila ada bahan tanpa batas minimum (akses koleksi `keyBy` pada kunci yang tidak ada) — diperbaiki sebelum dipakai.
- Endpoint lama `dashboard/stock-kecil` DIHAPUS (diganti `dashboard/purchases`); tes lama disesuaikan. Tes baru: `BelanjaBahanTest` (8).
- Belum: peninjauan/penandaan koreksi pembelian oleh Admin (kasir tidak bisa menghapus; koreksi lewat Closing Stock); bahan yang boleh dibeli outlet masih 5 (air, gula, es batu, sedotan, tisu) — ubah lewat Master Item.

### 2t. Layar TV antrian: data tidak ter-update + perbaikan UI/UX (4 Okt) — SELESAI, diuji di browser, 450 test lulus
Akar masalah: `/pos/tv-board` publik di luar gerbang perangkat; tanpa `?outlet=` ia jatuh ke OUTLET PERTAMA (Kotabaru), padahal kasir bekerja di outlet lain, sehingga antrian tampak tidak ter-update (dan tombol di Antrian tidak membawa id outlet). Diperbaiki: outlet dari `?outlet=` -> cookie perangkat -> halaman pilih outlet. UI/UX: poll 4 dtk, jam + durasi tunggu bergerak tiap detik, sorot nomor baru siap, peringatan koneksi terputus, 2 kolom bila banyak. Tes: `TvBoardTest` (3). Catatan: simpan alamat TV dengan `?outlet=ID` agar tetap di outlet yang benar.
- Gaya & isi (setelah review user): tema "bar espresso" (cokelat sangrai, krim, karamel, hijau), nama menu (ringkasan item) ikut tampil di kartu (tanpa harga/invoice), kepadatan otomatis lg/md/sm sehingga selalu muat satu layar 1920x1080 (diuji sampai 22 pesanan), maks 10 per kolom + "+N pesanan lagi".

### 2u. Header kasir: hari-tanggal-jam, Closing Stock, Login SPV dihapus (4 Okt) — SELESAI, diuji di browser (1366/1280/1024/820 px), 450 test lulus
- Blok hari-tanggal-jam (WIB, waktu server) di sebelah Normal/Hujan; Closing Stock jadi tombol amber di header; tombol/overlay Login SPV dihapus (`SpvOverlay.jsx` dihapus). SPV login lewat halaman login (dari perangkat lain) dan memakai dasbor SPV (persetujuan + ambil kas). Konsekuensi yang diterima user: SPV tidak bisa lagi menyetujui dari tablet kasir yang sedang aktif tanpa mengeluarkan kasir.
- Header satu baris dari 1024 px; di tablet tegak (<~900 px) boleh dua baris. Backup: `_backups/db_before_header_kasir_20261004.sql`.

### 2v. Header kasir tahap 2 (4 Okt) — SELESAI, diuji di browser (1366/1280/1024/820 px), 453 test lulus
- Inisial outlet + nama kasir berlencana di kiri; Tutup Shift jadi tombol rose di kanan Closing Stock; "Lainnya" tombol ikon (Printer, Keluar); modal awal dipindah dari header ke kartu ringkasan shift di Dashboard Kasir (opsi B). Daftar transaksi hari ini BELUM ada (belum diminta; usulan tab "Transaksi" di Dashboard Kasir bila diperlukan). Backup: `_backups/db_before_header_kasir2_20261004.sql`.
- Catatan: inisial dihitung otomatis; bila nanti ada outlet baru dengan inisial kembar, perlu kolom inisial manual di data outlet.

## 3. Aturan teknis yang harus dijaga
- Stok gudang HANYA lewat `WarehouseLotService` / `WarehouseStockService` (invarian `warehouse_stocks.current_stock` = Σ `qty_remaining` lot).
- Stok outlet item berkedaluwarsa HANYA lewat `OutletLotService` (invarian `ingredient_stocks` = Σ `outlet_stock_lots`); `rebuildAll()` membangun ulang dari riwayat.
- Stok batch pesanan/dari-stok yang selesai & belum dikemas dicadangkan (`reservedQty`); batch `stok` TIDAK mencadangkan; packing batch itu sendiri dikecualikan (`forBatchId`). Koreksi stok / buang lot di bawah cadangan butuh konfirmasi; batch yang stoknya hilang dilepas lewat `ProductionBatchService::release`.
- Halaman Pantau SCM tidak boleh memuat aksi mutasi.
- Windows: `php artisan view:cache` setelah `optimize:clear`/ubah Blade; Playwright dari Git Bash pakai `MSYS_NO_PATHCONV=1`; Write tool: Read dulu; heredoc Bash menggandakan backslash (pakai Write untuk skrip).
- Login kasir Playwright: `pos:generate-daily-credential 1` → /pos/login?device_token=<token outlet 1> → username/password → klik nama kasir Wilayah 2 (mis. "Ayu Lestari") → klik TEKS tiap 4 item checklist → "Semua Siap" → tombol "Rp300.000" → "Mulai Shift" → "Dashboard Kasir".

## 4. Asumsi yang masih perlu konfirmasi klien (daftar lengkap & cara merevisi: `docs/Asumsi_Sementara.md`)
- Harga serah = biaya produksi + 20% (placeholder), masa simpan per item, isi kemasan 29 item "sesuai label".
- Ambang peringatan: gudang 30 hari (`config/tasks.php expiry_warning_days`), outlet 7 hari (`outlet_expiry_warning_days`).
- SLA pipeline di Ringkasan Rantai Pasok (1/1/2/1/1/1/4/3 hari) adalah angka awal di `PantauScm::getPipeline()`.

## 5. Belum terverifikasi / belum dibuat
- Lonceng peringatan kedaluwarsa outlet belum dibuka di browser (hanya tes otomatis `Fase3OutletLotTest`).
- Pantau SCM belum punya layar monitoring stok gudang & retur yang lengkap (hanya ringkasan angka); halaman aksi SPV sengaja tidak dibuka untuk manajemen.
- Bahan Mentah masih placeholder ("Segera") — stok bahan mentah belum dimodelkan; halamannya disembunyikan dari menu selama review.
- SEMUA modul sudah direview (Produksi, Packing, Pengiriman, Regional, Admin Pusat, Manajer/Owner, Kasir POS). Sisa: pengujian printer fisik, template WhatsApp kupon, pertanyaan klien (lihat Asumsi_Sementara).
- Item terbuka lama (lihat rekap 2 Okt): pendaftaran wajah kasir outlet 2/3 + spv1, resep final, ikon PWA, printer, QRIS/kupon.

## 6. Sebelum go-live
Matikan `REVIEW_DEMO_FACE_BYPASS` dan hapus `REVIEW_OPEN_LOGIN`, `php artisan review:test-accounts --deactivate`, hapus data dummy, `php artisan users:require-password-change --all`,
konfirmasi harga serah & masa simpan dengan klien.

## 7. Langkah berikutnya yang disarankan
1. Modul Produksi sudah diaudit & diperbaiki (bagian 2b) — siap dilanjutkan.
2. Modul Packing SELESAI penuh (2c, 2e, 2f, 2g) — siap review klien.
3. User mereview Fase 3 (khusus menu Pantau SCM dan tab Kedaluwarsa POS) dan memberi masukan.
4. Alur penerimaan sudah dikerjakan (2d). SPV Pengiriman (2h) dan SPV Regional (2i) SELESAI. Admin Pusat (2l-2n), Manajer/Owner (2o), dan Kasir POS (2p) SELESAI — seluruh urutan review modul tuntas. Berikutnya: uji printer di tablet klien, template WhatsApp kupon, jawaban klien atas asumsi sementara. Sebelumnya: SPV Packing (gaya kerja: diskusi dulu bila diminta, backup sebelum perubahan besar, verifikasi di browser, tes regresi, bersihkan data uji).
