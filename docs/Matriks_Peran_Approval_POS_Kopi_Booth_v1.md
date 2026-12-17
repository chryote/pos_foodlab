# Matriks Peran & Approval — Modul POS Kopi Booth (KBMS)

**Status:** Draft v1 — untuk direview sebelum development dimulai
**Tanggal:** 12 September 2026
**Bagian dari:** Custom ERP Kopi Booth (KBMS) — struktur multi-entity 5 PT
**Terkait:** Dokumen 1 (Spesifikasi Fungsional), Dokumen 3 (ERD & Skema Database)

---

## 1. Ringkasan

Dokumen ini merangkum siapa boleh melakukan apa di modul POS, dan alur mana yang butuh approval dari pihak lain sebelum bisa lanjut. Ini jadi acuan tunggal untuk implementasi hak akses (*authorization*) di kode — supaya tidak ada aksi yang "bocor" bisa dilakukan role yang seharusnya tidak berwenang.

Legenda tabel:
- ✅ = bisa melakukan langsung
- 👁️ = hanya bisa melihat (read-only), tidak bisa mengubah
- 🔒 = butuh approval dari pihak lain sebelum efektif
- — = tidak punya akses ke aksi ini

---

## 2. Daftar Role

| Role | Deskripsi |
|---|---|
| **Kasir** | Staf outlet yang bertugas per shift (±3 orang per outlet, bisa switch user) |
| **SPV Regional** | Supervisor yang mengawasi beberapa outlet dari jarak jauh |
| **Pusat/Admin** | Tim kantor pusat — beroperasi lewat sistem KBMS pusat, bukan lewat UI POS outlet |

Tim IT yang melakukan provisioning device **bukan role login di sistem POS** — mereka bekerja di luar aplikasi (menyiapkan tablet secara fisik sebelum dikirim ke outlet), jadi tidak muncul di matriks sebagai baris terpisah, tapi dicatat di bagian catatan khusus (Bagian 5).

---

## 3. Matriks Peran & Aksi

| Aksi | Kasir | SPV Regional | Pusat/Admin |
|---|:---:|:---:|:---:|
| Login & absensi (kredensial harian + face recognition) | ✅ | ✅ *(login terpisah)* | — |
| Generate & distribusi kredensial harian outlet | — | — | ✅ *(otomatis via dashboard)* |
| Checklist buka booth | ✅ | — | — |
| Buka shift & input modal kas awal | ✅ | 👁️ | — |
| Transaksi: pilih produk, konfirmasi tambah item, bayar, cetak struk | ✅ | — | — |
| Catat pengeluaran (nominal + foto bukti nota) | ✅ | — | — |
| Input stock kecil (barang datang) | ✅ | — | — |
| Input invoice pengiriman (scan/manual + stok real diterima) | ✅ | — | 🔒 *(approve stok real)* |
| Approve stok real dari invoice pengiriman | — | — | ✅ |
| Tandai pesanan "Siap" / "Sudah Diambil" | ✅ | — | — |
| Ajukan pembatalan transaksi yang sudah dibayar | ✅ | — | — |
| Approve/reject pembatalan transaksi | — | ✅ | — |
| Input kondisi cuaca (toggle Hujan) | ✅ | — | — |
| Lihat riwayat lengkap perubahan cuaca | — | — | ✅ *(tidak tampil di outlet)* |
| Closing stock (input stok real harian) | ✅ | — | 👁️ *(terima notifikasi kerugian otomatis)* |
| Tutup shift | ✅ | 👁️ *(oversight rekap)* | — |
| Lock nominal modal awal | — *(otomatis terkunci)* | ✅ *(terkunci selama sesi SPV aktif)* | — |
| Ambil total setoran kas dari outlet | — | ✅ *(tanpa approval tambahan)* | — |
| Kelola master menu, harga, dan resep/komposisi bahan baku | — | — | ✅ *(lihat catatan Bagian 6)* |

---

## 4. Alur Approval — Rincian

### 4.1 Pembatalan Transaksi

1. Kasir mengajukan pembatalan atas transaksi yang sudah dibayar → status berubah jadi `menunggu`.
2. Transaksi lain di outlet **tetap bisa berjalan normal** selama menunggu — pembatalan tidak memblokir operasional.
3. SPV Regional menerima permintaan (lewat polling/notifikasi di aplikasi, sesuai Dokumen 2 Bagian 2) dan memilih **setuju** atau **tolak**.
4. Jika disetujui → status jadi `dibatalkan`, notifikasi sukses (indikator hijau) muncul di outlet.
5. Jika ditolak → status kembali ke status sebelumnya (`diproses`/`siap`), kasir melanjutkan seperti biasa.

### 4.2 Invoice Pengiriman & Stok Real

1. Kasir/staf outlet input atau scan invoice/surat jalan, lalu memasukkan jumlah stok real yang diterima → status `menunggu_approval`.
2. Pusat/Admin meninjau dan **menyetujui** → stok outlet (`ingredient_stocks`) diperbarui sesuai angka yang disetujui.
3. **Belum ada alur reject/revisi** untuk invoice ini di wireframe saat ini — hanya jalur approve yang tersimulasi. *(Lihat Bagian 6 — perlu dikonfirmasi ke klien apakah Pusat butuh opsi menolak atau meminta staf outlet merevisi input sebelum data stok dianggap final.)*

### 4.3 Closing Stock & Notifikasi Kerugian

1. Kasir input stok real harian → **tidak perlu approval** untuk tersimpan (sesuai Dokumen 1).
2. Kalau ada item dengan stok real lebih kecil dari stok sistem (selisih berapa pun), sistem otomatis mengirim notifikasi ke Pusat/Admin — ini notifikasi sepihak, bukan permintaan approval, jadi tidak memblokir proses Tutup Shift kasir.

---

## 5. Catatan Khusus

- **Lock nominal modal** bukan aksi yang dipicu manual oleh SPV — begitu SPV login ke suatu outlet, modal awal shift outlet itu otomatis tampil terkunci (read-only) di UI, sebagai indikator bahwa sesi oversight sedang berlangsung.
- **Provisioning device** dilakukan oleh tim IT secara fisik sebelum tablet dikirim ke outlet (lihat Dokumen 1 & 2) — ini proses satu kali di luar aplikasi, bukan aksi berulang yang perlu role/login tersendiri di sistem.

---

## 6. Hal yang Masih Perlu Dikonfirmasi ke Klien

1. **Reject/revisi invoice pengiriman** — apakah Pusat perlu opsi menolak atau meminta staf outlet merevisi input stok real, atau approve-only sudah cukup sesuai wireframe saat ini.
2. **Kelola master menu, harga, dan resep bahan baku** — dokumen ini mengasumsikan itu tanggung jawab Pusat/Admin lewat modul KBMS yang lebih luas (bukan lewat UI POS outlet), tapi ini belum eksplisit dibahas di catatan meeting maupun wireframe — perlu dikonfirmasi ke klien di mana persisnya master data ini dikelola.

---

## 7. Referensi

- Dokumen 1 — Spesifikasi Fungsional: `Spesifikasi_Fungsional_POS_Kopi_Booth_v1.md`
- Dokumen 3 — ERD & Skema Database: `ERD_Skema_Database_POS_Kopi_Booth_v1.md`

---

## 8. Riwayat Revisi

| Versi | Tanggal | Catatan |
|---|---|---|
| v1 | 12 September 2026 | Draft awal, disusun dari Dokumen 1 & wireframe final |
