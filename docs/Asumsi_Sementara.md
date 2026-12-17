# Asumsi Sementara CBMS — angka perkiraan yang menunggu konfirmasi klien

Dibuat 3 Oktober 2026. Semua angka di sini adalah **perkiraan kami**, dipakai agar sistem bisa didemokan dan direview
sebelum klien memberi angka asli. Saat klien memberi angka, revisi di tempat yang tertulis pada kolom "Cara merevisi" —
tidak perlu mengubah logika sistem.

> Prinsip: koreksi lewat menu **Master Item** (atau `.env` untuk ambang/SLA) bersifat tetap. `php artisan dummy:rebuild`
> TIDAK menimpa master item dan resep (sejak 3 Okt 2026), jadi koreksi tidak hilang saat data dummy dibangun ulang.

## 1. Biaya produksi & harga serah per item

- **Harga serah** (harga PT Produksi ke outlet) = **biaya produksi estimasi × 1,2** (biaya + 20%). Biaya produksi dipakai
  juga untuk menghitung nilai susut. Retur "ganti baru" ditagih Rp0.
- **Cara merevisi**: menu Master Item → kolom Biaya Produksi / Harga Serah (item yang sudah diubah admin tidak pernah
  ditimpa seeder). Untuk instalasi baru: `ItemMasterSeeder::COST`.
- Setelah revisi harga, PO / invoice / retur BARU memakai harga baru; dokumen lama tetap memakai harga saat dibuat (snapshot).

| Kode | Item | Satuan | Biaya (Rp) | Harga serah (Rp) | Status |
|---|---|---|---|---|---|
| RM-COF-002 | NESCAFÉ Classic 120 g | g | 450 | 540 | placeholder awal |
| RM-COF-003 | NESCAFÉ Selezione | g | 360 | 432 | placeholder awal |
| RM-DAI-001 | Susu UHT full cream | ml | 18 | 21,6 | placeholder awal |
| RM-DAI-002 | Susu evaporasi | ml | 38 | 45,6 | placeholder awal |
| RM-SUG-001 | Gula pasir | g | 17 | 20,4 | placeholder awal |
| RM-SUG-003 | Gula aren cair | ml | 40 | 48 | placeholder awal |
| RM-TEA-001 | NESTEA / bubuk teh | g | 85 | 102 | placeholder awal |
| RM-CHO-001 | Bubuk cokelat | g | 120 | 144 | placeholder awal |
| RM-FLV-001 | Bubuk matcha | g | 400 | 480 | placeholder awal |
| RM-WAT-001 | Air produksi | ml | 0,5 | 0,6 | placeholder awal |
| RM-ICE-001 | Es batu | g | 3 | 3,6 | placeholder awal |
| PK-CUP-008 / 012 / 016 | Cup 8 / 12 / 16 oz | pcs | 450 / 600 / 800 | 540 / 720 / 960 | placeholder awal |
| PK-LID-008 / 012 / 016 | Tutup cup 8 / 12 / 16 oz | pcs | 200 / 250 / 300 | 240 / 300 / 360 | placeholder awal |
| PK-STR-001 | Sedotan | pcs | 100 | 120 | placeholder awal |
| PK-NAP-001 | Tisu | pcs | 50 | 60 | placeholder awal |
| PK-SEAL-001 | Seal cup | pcs | 250 | 300 | placeholder awal |
| PK-BAG-001 | Kantong takeaway | pcs | 300 | 360 | **perkiraan 3 Okt** |
| RM-CHO-002 | MILO bubuk | g | 125 | 150 | **perkiraan 3 Okt** |
| RM-COF-001 | NESCAFÉ Classic Sachet 2 g | sachet | 900 | 1.080 | **perkiraan 3 Okt** |
| RM-CRM-001 | Coffee-mate / krimer nabati | g | 80 | 96 | **perkiraan 3 Okt** |
| RM-CRM-002 | Krimer kental manis | g | 35 | 42 | **perkiraan 3 Okt** |
| RM-DAI-003 | Oat milk | ml | 45 | 54 | **perkiraan 3 Okt** |
| RM-MIX-001 | NESCAFÉ Latte Premix | g | 150 | 180 | **perkiraan 3 Okt** |
| RM-MIX-002 | NESCAFÉ Vanilla Latte Premix | g | 160 | 192 | **perkiraan 3 Okt** |
| RM-MIX-003 | NESCAFÉ Cappuccino Caramel Premix | g | 160 | 192 | **perkiraan 3 Okt** |
| RM-SUG-002 | Gula aren padat | g | 30 | 36 | **perkiraan 3 Okt** |
| RM-SYR-001 / 002 / 003 | Sirup karamel / vanila / hazelnut | ml | 150 | 180 | **perkiraan 3 Okt** |
| RM-SYR-004 | Perisa kelapa | ml | 130 | 156 | **perkiraan 3 Okt** |
| RM-TOP-001 | Whipped cream | g | 150 | 180 | **perkiraan 3 Okt** |
| RM-TOP-002 | Foam susu (produk antara) | ml | 25 | 30 | **perkiraan 3 Okt** |
| RM-TOP-003 | Saus karamel | ml | 95 | 114 | **perkiraan 3 Okt** |
| RM-TOP-010 | Kelapa parut | g | 40 | 48 | **perkiraan 3 Okt** |
| RM-TOP-011 | Bubuk kelapa | g | 110 | 132 | **perkiraan 3 Okt** |
| RM-TOP-012 | Biskuit / remukan | g | 80 | 96 | **perkiraan 3 Okt** |
| RM-TOP-013 | Jelly / boba | g | 35 | 42 | **perkiraan 3 Okt** |
| RM-TOP-014 | Cokelat serut | g | 120 | 144 | **perkiraan 3 Okt** |

Dasar perkiraan: harga pasar kasar per satuan stok (mis. premix 1 kg ≈ Rp150–160 rb, sirup 750 ml ≈ Rp110 rb). Bukan harga
beli klien. Migrasi `2026_10_03_600001_fill_estimated_item_costs` mengisi item yang masih Rp0 di database yang sudah ada.

## 2. Masa simpan per item (hari)

Lot baru dari produksi / koreksi stok bertanggal kedaluwarsa = hari itu + masa simpan (boleh diubah petugas saat input).
**Cara merevisi**: Master Item → Masa Simpan. Instalasi baru: `ItemMasterSeeder::SHELF_LIFE`. Item tanpa kedaluwarsa
(kemasan, es batu, air) kosong.

| Masa simpan | Item |
|---|---|
| 730 | Gula pasir |
| 540 | NESCAFÉ Classic Sachet, NESCAFÉ Classic 120 g |
| 365 | Premix (3), Susu evaporasi, krimer (2), gula aren padat, sirup (4), bubuk cokelat, MILO, NESTEA, matcha, saus karamel, bubuk kelapa, cokelat serut |
| 270 | Susu UHT full cream, Oat milk |
| 180 | NESCAFÉ Selezione, gula aren cair, whipped cream, biskuit/remukan |
| 7 | Jelly / boba |
| 3 | Kelapa parut |
| 2 | Foam susu (produk antara) |

## 3. Ambang kedaluwarsa

| Ambang | Nilai | Cara merevisi |
|---|---|---|
| Peringatan lot gudang PT Produksi (hari ke depan) | 30 | `.env` `TASKS_EXPIRY_WARNING_DAYS` (default di `config/tasks.php`) |
| Peringatan lot outlet (hari ke depan) | 7 | `.env` `TASKS_OUTLET_EXPIRY_WARNING_DAYS` |

## 4. SLA Pantau SCM (Ringkasan Rantai Pasok) — batas hari sebelum ditandai terlambat

Lokasi: `PantauScm::getPipeline()` (`app/Filament/Pages/PantauScm.php`).

| Tahap | SLA (hari) |
|---|---|
| PO menunggu persetujuan SPV Regional | 1 |
| PO disetujui, belum diproduksi | 1 |
| Sedang diproduksi | 2 |
| Menunggu / sedang dikemas | 1 |
| QC gagal (menunggu keputusan) | 1 |
| Menunggu pickup kurir | 1 |
| Dalam perjalanan | 4 |
| Retur belum selesai | 3 |

## 5. SLA lonceng tugas (jam) — `config/tasks.php` → `sla_hours`

PO persetujuan 24 · PO produksi 24 · PO produksi ulang / ganti retur / susulan 12 · batch selesai 48 · retur disetujui
(rusak) 48 · pemeriksaan retur 48 · pengemasan 24 · QC 24 · QC gagal 24 · siap kirim 24 · pengantaran 48 · pengambilan
retur 48 · persetujuan invoice 24 · konfirmasi setoran 48 · finalisasi gaji 24 · masukan baru 48.

## 6. Asumsi lain

| Hal | Nilai sementara | Cara merevisi |
|---|---|---|
| Isi kemasan item "sesuai label" (29 item) | Kemasan standar pasar (mis. susu karton 12 × 1 L, sirup 750 ml) | Master Item → isi kemasan; instalasi baru `ItemMasterSeeder::STANDARD_PACK` |
| Saran Produksi Stok | target harian × 3 hari − stok layak kemas | `.env` `PRODUCTION_STOCK_DAYS` |
| Target produksi harian & stok minimum | Dari konsumsi dummy (20 item) | Menu Target & Stok Minimum |
| Kemas ulang paket QC gagal | Maks. 2 kali, lalu wajib dimusnahkan | `PackingOrderService::MAX_REPACK` |
| Resep menu | Takaran dummy (9 menu kopi/non-kopi) | Resep final menunggu sesi pemetaan dengan klien (`RecipeDummySeeder`) |
| Barang yang boleh dibeli outlet sendiri (darurat) | Es batu, air, gula pasir, tisu, sedotan | Master Item → boleh dibeli outlet |

## 7. Aturan penerimaan barang di outlet (3 Okt 2026, disetujui klien "ikuti saran kita dulu")

| Hal | Nilai sementara | Cara merevisi |
|---|---|---|
| Toleransi selisih penerimaan | 0 (satu satuan pun berbeda = selisih) | `.env` `RECEIVING_TOLERANCE` (`config/penerimaan.php`) |
| Penerimaan tanpa selisih | Sah otomatis, tanpa langkah Pusat | `DeliveryInvoiceService::resolveAfterSubmit` |
| Selisih kurang | Stok naik sesuai yang ada; alasan + foto wajib; Pusat memilih penanggung (Packing / Pengiriman / Outlet); **nilai kekurangan (jumlah kurang × harga serah) DITAGIHKAN** ke PT penanggung (menu Tagihan Selisih; penanggung Outlet = ditanggung sendiri) — keputusan 2026-10-03; baru pencatatan, belum jurnal piutang/utang | `DeliveryInvoiceService::RESPONSIBLE`, `createClaim` |
| Selisih lebih | **Langsung diterima** (stok naik penuh), alasan + foto wajib, hanya dicatat/diberi penanda (keputusan 2026-10-03); belum ada batas persentase | `targetPosted()`, `needsReview()` |
| Input manual tanpa pengiriman | Seluruhnya menunggu Pusat (tak ada acuan jumlah kirim) | — |
| Cek ulang | Invoice kembali ke kasir; koreksi hanya menyesuaikan stok sebesar selisihnya | — |
| Maks. foto bukti selisih | 3 | `config/penerimaan.php` |
| SLA Ringkasan Rantai Pasok untuk tahap baru | Tiba menunggu kasir 1 hari; menunggu validasi 1 hari; cek ulang 1 hari; tagihan selisih terbuka 7 hari | `PantauScm::getPipeline()` |
| SLA lonceng Admin untuk tagihan selisih terbuka | 168 jam (7 hari) | `config/tasks.php` → `claim_open` |

Pertanyaan terbuka untuk klien: (1) apakah tagihan selisih perlu masuk jurnal piutang/utang antar-PT atau dipotong otomatis dari tagihan berikutnya (sekarang hanya dicatat & ditandai diselesaikan manual); (2) apakah kelebihan di atas batas tertentu (mis. 10%) tetap perlu persetujuan Pusat (sekarang tidak ada batas).

## 8. QC paket Packing (4 Okt 2026)

| Hal | Nilai sementara | Cara merevisi |
|---|---|---|
| Daftar periksa QC lolos (semua wajib dicentang) | 4 poin: jumlah & jenis sesuai Packing List; kemasan utuh/tidak bocor/segel rapat; label & tanggal kedaluwarsa benar & terbaca; kondisi produk baik | `config/qc.php` → `checklist` (kunci = nilai tersimpan; ubah LABEL bila ingin mengganti teks) |
| Foto bukti QC | WAJIB minimal 1, maksimal 3, untuk QC lolos maupun gagal | `config/qc.php` → `max_photos` |
| Catatan serah terima ke Pengiriman | Opsional, diisi saat QC lolos | — |
| Label paket kotak luar | Satu label per dus (1–30), QR memuat id paket, batch, PO | `DocumentPdf::packageLabels` |
| Daftar ambil | Jumlah = terkecil dari hasil batch dan pesanan PO; lot menurut FEFO (kedaluwarsa dilewati) | `PackingOrderService::pickList` |

## 9. Pengiriman (4 Okt 2026)

| Hal | Nilai sementara | Cara merevisi |
|---|---|---|
| Daftar ekspedisi di "Mulai Pengiriman" | Kurir Internal, JNE Trucking, SiCepat Cargo, Lalamove (+ "Lainnya" teks bebas) | `config/shipping.php` → `vendors` |
| Batas waktu di jalan sebelum "terlambat" | 48 jam (sama dengan SLA lonceng `ship_deliver`) | `config/shipping.php` → `transit_sla_hours` / env `SHIPPING_TRANSIT_SLA_HOURS`; SLA lonceng di `config/tasks.php` |
| Kasir outlet boleh mengonfirmasi penerimaan saat pengiriman masih "Dalam Perjalanan" | Ya; pengiriman otomatis ditandai tiba (sumber: outlet) | `DeliveryInvoiceService::submit` |
| Kardus diambil kurir | Dicocokkan fisik oleh SPV (centang), disalin dari jumlah kardus Packing | `ShipmentService::dispatch` |
| Jenis kendala / alasan tolak paket | rusak (foto wajib), hilang, ditunda, ditolak outlet, lainnya / kemasan rusak, label salah, kardus tidak sesuai, isi tidak sesuai, lainnya | `ShipmentService::INCIDENT_TYPES` / `REJECT_REASONS` |
| Surat Jalan | Satu per pengiriman (belum digabung per kendaraan), tiga tanda tangan | `resources/views/pdf/delivery-note.blade.php` |

## 10. SPV Regional (4 Okt 2026)

| Hal | Nilai sementara | Cara merevisi |
|---|---|---|
| Masa tahan PO otomatis setelah ditolak SPV (item + outlet yang sama) | 3 hari | `config/ordering.php` → `reject_cooldown_days` / env `PO_REJECT_COOLDOWN_DAYS` (0 = mati) |
| Alasan wajib | Tolak PO, tolak retur, dan ubah jumlah PO | `PurchaseOrderService` / `ReturnRequestService` |
| PO dengan semua jumlah 0 | Ditolak (gunakan Tolak) | `PurchaseOrderService::approve` |
| Pembatalan transaksi & ambil setoran kas | Tetap hanya di kasir (butuh kehadiran fisik); dasbor panel hanya menampilkan hitungan | `ScmInsightsService::regionApproval` |
| Isi Laporan Region | Penjualan, pembatalan, selisih kas, setoran tertunda, stok kritis, kedaluwarsa, PO, retur per outlet | `RegionReportService` |

## 11. Outlet demo & wilayah (4 Okt 2026)

| Hal | Nilai sementara | Cara merevisi |
|---|---|---|
| Nama & alamat outlet | Kotabaru, Terban, Demangan (Gondokusuman) dan Caturtunggal, Condongcatur, Maguwoharjo (Depok); alamat hanya sampai kelurahan/kecamatan | `config/demo_outlets.php` lalu `php artisan review:test-accounts` (mengganti nama), atau ubah di data Outlet |
| Wilayah | 1 wilayah = 1 kecamatan; spv1 → Wilayah 1, tes.spv → Wilayah 2 | `config/demo_outlets.php` (`region`, `regions`) |
| Riwayat data outlet Wilayah 2 | 14 hari terakhir | `config/demo_outlets.php` (`days`) |
| Mode tanpa wajah | Hanya Wilayah 2 (akun `tes.*` dan `w2.*`), hanya selama `REVIEW_DEMO_FACE_BYPASS` menyala | `config/review.php` |

## 12. Login terbuka masa review (4 Okt 2026)

| Hal | Nilai sementara | Cara merevisi |
|---|---|---|
| Login tanpa token perangkat di URL | Aktif selama review (`REVIEW_OPEN_LOGIN=true`), nonaktif otomatis di production | `.env` / `config/review.php` → `open_login` |
| Penentuan PT / outlet | PT dari peran aktif akun staf; outlet dari username kredensial harian atau outlet wilayah SPV | `Staff\AuthController::openLoginCompany`, `Pos\AuthController::openLoginOutlet` |
| Pembatas percobaan login | Tetap 5 kali gagal per username | `ThrottlesLogins` |

## 13. Admin Pusat (4 Okt 2026)

| Hal | Nilai sementara | Cara merevisi |
|---|---|---|
| Foto bukti setor | Opsional (tidak wajib) | `CashHandoversTable::confirmAction` → `FileUpload->required()` |
| Ambang selisih setoran yang butuh catatan | > Rp0,5 | `CashHandoverService::confirmLunas` |
| "Bahan Mentah (Segera)" | Disembunyikan dari menu selama review | `BahanMentah::shouldRegisterNavigation` |
| Master Item untuk Admin | Grup "Master Data" | `IngredientResource::getNavigationGroup` |
| Status "Dibayar" Penggajian & komponen gaji lanjutan | Belum ada — pertanyaan klien | — |

## 14. Admin Pusat lanjutan (4 Okt 2026)

| Hal | Nilai sementara | Cara merevisi |
|---|---|---|
| Laba konsolidasi | (DIIMPLEMENTASI sementara 4 Okt) PT Produksi: pendapatan = pengiriman diterima x harga serah, HPP = x biaya produksi bahan; konsolidasi mengeliminasi penjualan internal; selisih waktu kirim vs pakai belum dihitung | `KeuReportService::buildForCompany` (blok produksi) + `buildConsolidated` |
| Beban gaji bulan berjalan | Periode draft tetap dihitung, ditandai "belum final" | `KeuReportService::buildForCompany` |
| Dua SPV Regional di satu outlet | DITOLAK (satu outlet = satu SPV aktif) | `UserAdministrationService::assertOutletsNotHeldByOtherRegional` |
| Status "Dibayar" gaji | Tanggal transfer + catatan, tidak bisa dibatalkan dari aplikasi | `PayrollService::markPaid` |
| Komponen gaji lanjutan | Input manual tambahan/potongan per slip selama draft; tanpa hitung otomatis (lembur/keterlambatan/proration) | `PayrollService::setComponents`, tabel `payslip_components` |
| Pengirim masukan tahu tanggapan | Lewat menu "Masukan Saya" (tanpa notifikasi aktif) | `FeedbackResource` |

## 15. Manajer Holding & Owner (4 Okt 2026)

| Hal | Nilai sementara | Cara merevisi |
|---|---|---|
| Hak Manajer vs Owner | Identik: hanya melihat (dasbor, Pantau SCM, laporan, Laporan Keuangan, Log Aktivitas, Masukan) | `CompanyRoleAccess::management()`, `QuickActionsWidget`; tanyakan klien apakah Owner perlu tampilan/hak berbeda |
| "Perlu perhatian" | Antrean admin + PO/retur menunggu + peringatan lonceng; tautan ke laporan | `ManagementAttentionWidget`, `TaskInboxService::managementQueues` |
| Pembanding Laporan Keuangan | Bulan penuh sebelumnya; bulan berjalan tidak dibandingkan | `laporan-keuangan.blade.php` ($delta) |
| "Keuangan bulan ini" di dasbor | Bulan berjalan sampai hari ini, kas = jumlah diterima | `FinanceSnapshotWidget` |

## 16. Kasir POS (4 Okt 2026)

| Hal | Nilai sementara | Cara merevisi |
|---|---|---|
| Kupon: siapa berhak | Diinformasikan lewat WhatsApp (di luar sistem); Admin Pusat membuat kodenya | `CouponResource` / `CouponService::generate` |
| Kupon: nilai & produk | Menggantikan penuh total satu transaksi, semua produk | `OrderController::store`, `CouponService` |
| Kupon: masa berlaku / outlet | 30 hari; semua outlet (bisa dibatasi per outlet saat membuat) | `CouponService::DEFAULT_VALID_DAYS` |
| Kupon di laporan | Bukan pendapatan dan bukan kas; transaksi tetap dihitung; HPP tetap | `KeuReportService`, `SalesAnalyticsService`, `RegionReportService`, `ComputesShiftSummary` |
| Kirim kupon otomatis lewat kirim.dev | Belum — butuh template WhatsApp baru disetujui Meta; sementara kode dikirim manual | (belum ada) |
| Printer struk | Bluetooth (default bila didukung), USB, atau dialog cetak; 58/80 mm; belum diuji perangkat fisik | `resources/js/lib/printer.js`, `PrinterSettings.jsx` |
| Printer bermasalah | Kasir boleh lanjut tanpa struk, tercatat di log (`pos.print_skipped`) | `OrderController::printSkipped` |
| Konfirmasi tambah item | Hanya bila item yang sama sudah ada di keranjang | `Transaksi.jsx` (handleProductClick) |
| Tutup shift vs pembatalan | Ditolak selama ada pembatalan menunggu | `TutupShiftController::store` |
| Kas SPV | Jumlah diambil dibandingkan dengan sistem; beda > Rp0,5 wajib catatan | `CashHandoverService::take` |
| Kerugian stok | Selisih kurang x biaya produksi; peringatan 7 hari terakhir | `ClosingStockController`, `config/tasks.php closing_loss_days` |
| Pembatalan tidak mengembalikan stok | Stok bahan tidak dikembalikan saat pesanan dibatalkan (minuman sudah dibuat) | `QueueController::approveCancellation` — tanyakan klien |

## 17. Menu & Resep (4 Okt 2026)

| Hal | Nilai sementara | Cara merevisi |
|---|---|---|
| Daftar menu, takaran per cup, harga | ASUMSI (klien belum punya daftar menu resmi): 20 menu dari master item; harga = biaya serah / 0,55 dibulatkan (menu lama tidak diturunkan) | Layar Admin "Menu & Resep" (jangan lewat seeder); `RecipeDummySeeder` hanya untuk data dummy |
| Batas margin | Merah < 40%, kuning < 45% | `config/menu.php` (`MENU_MIN_MARGIN`, `MENU_WARN_MARGIN`) |
| Stok tidak cukup di kasir | Diblokir ("Stok habis"); "Sisa N" bila <= 5 porsi | `POS_OUT_OF_STOCK_MODE` (`block` / `warn`) di `.env` / `config/pos.php` |
| Stok menurut sistem | Dipakai sebagai batas penjualan (jadi Penerimaan Barang, Stock Kecil, dan Closing Stock harus rutin diisi) | — |
| Menu dihapus | Tidak bisa dihapus (riwayat penjualan), hanya dinonaktifkan | `ProductResource::canDelete` |

## 18. Belanja bahan & Stok Outlet (4 Okt 2026)

| Hal | Nilai sementara | Cara merevisi |
|---|---|---|
| Bahan yang boleh dibeli outlet | 5 bahan: air produksi, gula pasir, es batu, sedotan, tisu | Master Item (kolom "boleh dibeli outlet") |
| Satu nota | Boleh untuk banyak bahan, cukup total nota (tanpa harga per bahan); 1 foto nota + 1 foto barang | `ExpenseService::recordPurchase`, `ExpenseController::storePurchase` |
| Batas belanja | Rp100.000 per transaksi, Rp300.000 per shift (bersama pengeluaran lain) | `config/kas.php` (`KAS_EXPENSE_LIMIT_*`) |
| Penanda "Perlu ditinjau" | Hanya belanja 1 bahan dengan harga per unit > 1,5x harga master | `config/kas.php` `purchase_price_flag_ratio` |
| Koreksi pembelian salah | Kasir tidak bisa hapus/ubah; selisih diperbaiki lewat Closing Stock | — (belum ada layar koreksi Admin) |
| Pengeluaran lain | Hanya gas, kebersihan, transport, lain-lain | `config/kas.php` `expense_categories_manual` |
| Stok Outlet | Hanya dilihat; status menipis = di bawah batas minimum, habis = 0 | `DashboardController` (stockList) |
