# Rekap Progres CBMS — 2 Oktober 2026

Dokumen ini merangkum seluruh pekerjaan pada sesi pengembangan 2 Oktober 2026 (lanjutan dari
Fase POS 1–12 dan migrasi SCM ke Filament 23 September). Tujuannya: siapa pun (atau sesi
berikutnya) bisa melanjutkan tanpa menelusuri ulang. Detail teknis dan perintah ada di `docs/CATATAN-TEKNIS.md`;
riwayat per perubahan di `CHANGELOG.md`.

## 1. Kondisi sistem saat ini

| Hal | Status |
|---|---|
| Stack | Laravel 13, React + Inertia (kasir/POS), Filament 4.13 (panel `/admin`), MySQL 8.4, Livewire 3 |
| Server dev | Apache Laragon, `http://127.0.0.1:8123/` (BUKAN `artisan serve` — lihat docs/CATATAN-TEKNIS.md) |
| Outlet | 3 outlet aktif (Merdeka, Sudirman, Diponegoro), masing-masing device token & kredensial harian sendiri |
| Data dummy | 60 hari (3 Agu–1 Okt 2026), ±9.400 order, alur SCM/kas/gaji/retur lengkap, user `dm.*` |
| Test | 116 test lulus, memakai DB terpisah `erpkopibooth_test` |
| Git | Belum dipakai. Titik pulih manual di `_backups/` |

## 2. Yang dikerjakan sesi ini

### 2.1 Perbaikan bug yang ditemukan lewat audit
1. `invoice_no` POS bentrok antar outlet (unik global, `queue_no` per outlet) → kode outlet ditambahkan ke nomor invoice.
2. Stok gudang PT Produksi menumpuk (tidak pernah berkurang saat packing) → packing mengurangi stok + gerakan `keluar_ke_packing`.
3. Status PO `dikirim` tidak pernah dipakai → di-set saat dispatch.
4. POS selalu memakai outlet pertama → outlet kini ditentukan dari device token (`device_outlet_id`); kasir terkunci ke outlet device-nya.
5. Kas sistem tidak memperhitungkan pengeluaran → konsep kas baru (bagian 3).
6. Zona waktu UTC padahal pengguna WIB (selisih 7 jam; MySQL vs PHP beda basis waktu) → WIB di aplikasi dan sesi MySQL.
7. Login staf/kasir/SPV tanpa pembatasan percobaan → 5 gagal/5 menit per username+IP.
8. Penjadwal kredensial harian hanya outlet 1 → semua outlet aktif.
9. Panel Akun Pengguna error 500 untuk akun dengan peran panel + outlet sekaligus (`Collection::merge` berisi string) — ditemukan lewat uji browser, ada test regresi.
10. Widget dasbor bocor ke semua role (total setoran kas tampil ke SPV) → `canView()` per role.

### 2.2 Fitur umum panel
Sidebar bisa diciutkan (tombol di atas menu), jam & tanggal WIB di header, lonceng tugas
(SLA, terlambat, tandai dibaca), profil + ubah password + wajib ganti password +
keluar dari semua perangkat, log aktivitas (audit trail), pencarian global per role,
Akun Pengguna (Admin Pusat), ekspor Excel/CSV di semua tabel, PDF (slip gaji, invoice
pengiriman, laporan keuangan), dasbor analitik manajemen (filter periode/outlet, KPI,
4 grafik), aksi cepat per role, Beri Masukan + kotak masukan, Panduan, filter/urutan tabel
diingat, batas tidak aktif 60 menit.

### 2.3 Fitur modul
- **Kas & pengeluaran** (konsep disetujui klien): kategori + foto nota wajib, batas Rp100 rb/transaksi & Rp300 rb/shift, setoran = kas fisik − modal awal.
- **SPV Produksi**: dasbor khusus, Target Produksi 7 hari, Stok Gudang vs minimum, menu Stok Gudang (riwayat gerakan + Koreksi Stok/stock opname), Target & Stok Minimum (diedit di tabel).
- **Dasbor per role**: tiap SPV hanya melihat widget tahapnya; data keuangan hanya manajemen.

## 3. Keputusan penting (jangan dibuka ulang tanpa alasan)
- **Konsep kas** disetujui klien 2 Okt 2026: pengeluaran dibayar dari laci tetapi bernota & dibatasi; modal awal tidak disetor. Dokumen: `docs/Konsep_Kas_dan_Pengeluaran_v1.md`.
- Lonceng = **tugas dihitung langsung dari data** (bukan notifikasi tersimpan); "dibaca" ≠ "selesai"; status dibaca disimpan sebagai tanda tangan kondisi tugas.
- Pengingat WhatsApp **sengaja tidak dibuat** (keputusan pengguna).
- Layout header/judul halaman **dibiarkan seperti sekarang** (opsi memindah judul ke topbar ditunda, belum urgent).
- Banner "Mode Review" **dimatikan** (`REVIEW_BANNER=false`); tombol "Beri Masukan" sudah cukup.
- Akun tidak dihapus, hanya dinonaktifkan (jejak audit).
- Data uji dan dummy: pemulihan lewat backup, tidak ada tombol "hapus dummy".

## 4. Hal yang masih terbuka
**Butuh tindakan pengguna/klien**
- Daftar wajah (webcam) untuk kasir outlet 2 & 3 (6 akun) dan `spv1`; login kasir butuh wajah sungguhan.
- Data resep final dari klien (resep sekarang dummy), ikon PWA asli, merek/model printer thermal.
- Pertanyaan klien yang belum dijawab: provider QRIS, kapan kupon diaktifkan, alur reject/revisi invoice.
- Add-on yang ditagih terpisah dan belum dibangun: mode offline, webhook VA BCA, notifikasi WA rekap harian.
- Sebelum go-live: nonaktifkan akun uji (`php artisan review:test-accounts --deactivate`), `REVIEW_DEMO_FACE_BYPASS=false`, `php artisan users:require-password-change --all`, ganti semua password demo, hapus data dummy, isi `.env` produksi (timezone, SMTP bila perlu email).

**Keterbatasan yang diketahui**
- Stok yang dipantau = bahan jadi di gudang PT Produksi; stok bahan baku mentah belum dimodelkan.
- Manajer Holding & Owner tidak punya menu modul SCM (hanya dasbor/laporan/log); belum ada tampilan baca-saja untuk mereka.
- Stok Gudang & koreksi stok hanya untuk SPV Produksi.
- Kas kecil terpisah (imprest) belum dibangun, hanya disiapkan sebagai jalur upgrade.
- Data dummy berakhir 1 Okt; hari berjalan kosong sehingga grafik 30 hari menurun di titik terakhir.
- Beberapa file lampiran uji (`storage/app/public/feedback/`) dan sesi uji tersisa; aman dihapus manual.

## 5. Rencana berikutnya: review per modul
Urutan yang disepakati: SPV Produksi (sedang direview) → SPV Packing → SPV Pengiriman → SPV Regional
→ Admin Pusat (Kas, Invoice, Pegawai, Penggajian) → Manajer/Owner → Kasir POS.
Untuk tiap modul: buka dengan akun demo, uji alur dari awal sampai akhir (PO → produksi → packing → QC →
pengiriman → invoice → retur), catat temuan lewat tombol "Beri Masukan" atau langsung ke sesi pengembangan.

## 6. Titik pulih (backup)
`_backups/` berisi dump DB sebelum setiap perubahan besar dan salinan kode:
`2026-10-02-sebelum-peningkatan-umum/` (kode + DB, terbaru, sebelum fitur umum),
`2026-10-02-sebelum-profil-lonceng-audit/` (kode + DB, sebelum profil/lonceng/log),
serta `db_before_*_20261002.sql` (dummy, konsep kas, backfill SCM, target produksi, koreksi stok, tandai dibaca).

## 7. Cara bekerja yang terbukti efektif
1. Diskusi dulu untuk keputusan desain, lalu implementasi.
2. Backup sebelum perubahan besar.
3. Verifikasi bukan hanya test: uji di browser (Playwright). Bug nyata (error 500 di Akun Pengguna, dropdown lonceng menutup sendiri, bar progres tak tampil karena CSS belum di-build) hanya ketahuan lewat browser.
4. Setiap perbaikan bug diberi test regresi.
5. Data uji dibersihkan setelah dipakai.
