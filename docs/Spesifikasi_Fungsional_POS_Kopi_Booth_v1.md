# Spesifikasi Fungsional — Modul POS Kopi Booth (KBMS)

**Status:** Draft v1 — untuk direview sebelum development dimulai
**Tanggal:** 12 September 2026
**Bagian dari:** Custom ERP Kopi Booth (KBMS) — struktur multi-entity 5 PT
**Klien:** Agung Kurniawan
**Stack:** Laravel 13 + React + Inertia.js (menyatu dengan basis project KBMS yang sudah berjalan)
**Sumber penyusunan:** catatan hasil meeting klien (`catatan aplikasi POS.txt`), wireframe hasil revisi (`pos-wireframe-standalone_7.html`), dan sesi konfirmasi keputusan teknis/bisnis dengan Hajar (12 September 2026)

---

## 1. Ringkasan

Dokumen ini menerjemahkan hasil wireframe dan catatan meeting menjadi spesifikasi fungsional yang siap dipakai sebagai dasar development — termasuk aturan bisnis yang tidak terlihat langsung di layar (distribusi kredensial, provisioning device, alur approval ke Pusat, dan sebagainya). Dokumen ini akan ditaruh di folder `docs/` pada repo KBMS supaya tersedia sebagai konteks saat development dimulai.

Dokumen ini **bukan** dokumen final — bagian 7 mencantumkan hal-hal yang masih perlu dikonfirmasi ke klien sebelum sebagian modul bisa dianggap final.

---

## 2. Ruang Lingkup & Pembagian Fase

Peluncuran akan dimulai dengan **pilot di 1 outlet** sebelum rollout ke outlet lain.

### Fase 1 (MVP — pilot 1 outlet)
- Login kasir + absensi face recognition + checklist buka booth
- Buka Shift & modal kas awal
- Transaksi (POS) — **metode bayar aktif: Tunai**
- Dashboard Kasir (Pengeluaran, Stock Kecil, Invoice Pengiriman)
- Antrian (termasuk tampilan layar TV & pembatalan via approval SPV)
- Input Cuaca
- Closing Stock harian
- Tutup Shift
- Login SPV Regional

### Fase 1.1 (menyusul, secara desain sudah siap)
- **Pembayaran Kupon via WhatsApp gateway** — provider sudah dipilih (**kirim.dev**), tinggal dikonfirmasi jadwal aktivasinya. Alur UI & data model sudah termasuk di Fase 1, hanya switch aktivasi yang ditunda.

### Fase 2 (menunggu keputusan)
- **Pembayaran QRIS sungguhan** — payment gateway belum ditentukan (opsi: Midtrans, Xendit, atau kerja sama bank langsung). Untuk sementara, tombol QRIS di UI bisa disembunyikan/dinonaktifkan sampai gateway dipilih.
- Rollout ke outlet ke-2 dan seterusnya.

---

## 3. Aktor / Role

| Role | Deskripsi | Akses utama |
|---|---|---|
| **Kasir** | Staf outlet yang bertugas per shift (perkiraan 3 kasir per outlet, bisa switch user) | Transaksi, Dashboard Kasir, Antrian, Input Cuaca, Closing Stock, Tutup Shift |
| **SPV Regional** | Supervisor yang mengawasi beberapa outlet dari jarak jauh | Approve/reject pembatalan transaksi, oversight tutup shift (lihat rekap, lock modal), ambil setoran kas tanpa approval tambahan |
| **Pusat/Admin** | Tim di kantor pusat (di luar UI POS outlet, berinteraksi lewat sistem Pusat/dashboard KBMS) | Approve stock real dari invoice pengiriman, terima notifikasi kerugian closing stock, kelola kredensial harian, kelola master menu & harga |

Tidak ada role tambahan di luar ketiga ini untuk Fase 1.

---

## 4. Keputusan Teknis & Bisnis (Sudah Dikunci)

Keputusan berikut sudah disepakati dan menjadi acuan development. Ditandai mana yang murni teknis (keputusan internal Hajar) dan mana yang berdampak ke operasional klien (sebaiknya dikomunikasikan ke klien meski sudah diputuskan).

**Teknis/internal — tidak perlu approval klien:**
- Database modul POS menyatu dengan database KBMS pusat (satu skema ERP, bukan terpisah)
- Hosting: satu aplikasi Laravel multi-outlet (dipisah via `outlet_id`), bukan subdomain/instance terpisah per outlet
- Development lokal memakai Laragon
- Modul ini dibangun di atas basis project KBMS yang sudah ada, bukan repo baru
- Face recognition diproses on-device (lokal), bukan API cloud pihak ketiga — pertimbangan privasi data biometrik karyawan
- Printer struk: mendukung dua koneksi sekaligus, USB dan Bluetooth

**Berdampak ke operasional klien — sebaiknya tetap dikonfirmasi ulang ke klien saat UAT:**
- Kredensial harian (username/password yang diacak per outlet) di-generate otomatis dan tampil di dashboard Pusat setiap pagi
- Provisioning device (embed token) dilakukan oleh tim IT sebelum tablet dikirim ke outlet — bukan aktivasi mandiri oleh kasir
- Mode offline **tidak** diimplementasikan — sistem POS mengasumsikan koneksi internet selalu tersedia di outlet. *(Catatan risiko: kalau internet outlet drop, kasir tidak bisa bertransaksi sampai koneksi kembali — worth dikonfirmasi ulang ke klien mengingat ini booth kopi yang bisa saja punya koneksi tidak stabil.)*
- Kupon (saat aktif) bernilai penuh menggantikan total transaksi, bukan potongan sebagian
- Selisih stok closing stock — **berapa pun nilainya (>0)** langsung dianggap kerugian dan memicu notifikasi otomatis ke Pusat (tidak ada ambang batas toleransi)
- WA gateway resmi untuk kupon: **kirim.dev**

---

## 5. Spesifikasi Alur per Modul

### 5.1 Login & Absensi

1. **Pilih Kasir** — daftar kasir per outlet (perkiraan 3 orang), bisa switch user.
2. **Autentikasi** — di wireframe direpresentasikan sebagai PIN 4 digit; di implementasi nyata, ini adalah kredensial (username/password) yang di-generate & diacak harian oleh Pusat, ditampilkan di dashboard Pusat setiap pagi. Sesi yang sudah login **tidak auto-logout**, supaya tidak menyulitkan kasir dalam shift panjang.
3. **Verifikasi wajah (face recognition)** — dilakukan setelah autentikasi berhasil, untuk mencatat absensi masuk. Diproses on-device.
4. **Checklist buka booth** — daftar tugas (bersihkan meja, nyalakan TV antrian, panaskan mesin kopi, cek alat kasir) harus dicentang semua sebelum tombol "Semua Siap" aktif. Setelah diklik, muncul pesan motivasi + emoji sebelum masuk ke layar Transaksi.

**Aturan keamanan tambahan (di luar UI kasir, level infrastruktur):**
- Device diprovisioning dengan token/config khusus oleh tim IT pusat sebelum tablet dibagikan ke outlet.
- Akses ke domain aplikasi lewat browser biasa (tanpa PWA terinstal / tanpa token device) diblokir di level proxy, menampilkan halaman 404 generic — bukan halaman login.

### 5.2 Buka Shift

- Kasir memasukkan nominal modal kas awal (opsi cepat Rp300.000/Rp500.000, atau input manual).
- Setelah dikonfirmasi, sistem menampilkan notifikasi berhasil dan modal awal tersimpan sebagai baseline perhitungan kas di Tutup Shift.

### 5.3 Transaksi (Order)

- Varian minuman (level gula, suhu) **tidak dipilih manual** — setiap varian sudah jadi produk tersendiri di menu (contoh: "Kopi Susu Gula Aren" sebagai satu item, bukan "Kopi" + pilihan gula aren), karena kondimen penyusunnya (kopi, susu, gula aren) akan mengurangi stok bahan baku terkait secara otomatis saat produk itu terjual — lihat kebutuhan data resep di Bagian 6.
- Menambahkan item ke keranjang memunculkan **dialog konfirmasi** ("apakah benar mau menambah?") sebagai pengaman sebelum item benar-benar masuk keranjang.
- **Metode pembayaran Fase 1: Tunai.** Kupon (WA gateway kirim.dev) dan QRIS disiapkan di desain tapi non-aktif sampai keputusan aktivasi/gateway final (lihat Bagian 2).
- Setelah pembayaran berhasil, kasir **wajib mencetak struk** sebelum bisa memulai transaksi baru — tombol "Transaksi Baru" terkunci sampai struk dicetak.
- Setiap transaksi mencatat: nomor invoice, nomor antrian, tanggal, jam detail, dan nama kasir yang menangani — semuanya tampil di struk.

### 5.4 Dashboard Kasir

- **Pengeluaran** — kasir mencatat pengeluaran operasional (nominal + keterangan) dan melampirkan foto bukti nota.
- **Stock Kecil** — saat bahan baku datang ke outlet, kasir mencatat penambahan stok kecil (misal kopi bubuk +100 gram, susu +100 ml).
- **Invoice Pengiriman** — kasir input atau scan invoice/surat jalan dari pengiriman, lalu memasukkan jumlah stok real yang diterima. Status invoice "Menunggu Approval" sampai Pusat menyetujui data stok real tersebut.

### 5.5 Antrian

- Status pesanan: Sedang Diproses → Siap Diambil → (Diambil / Dibatalkan), dengan durasi tunggu ditampilkan di tiap kartu pesanan.
- Ada tampilan terpisah yang mensimulasikan **layar TV** untuk pelanggan (nomor antrian + status, tanpa detail item) — di implementasi nyata ini sebaiknya jadi halaman/display terpisah yang bisa ditampilkan di TV outlet.
- Setelah kasir menandai pesanan "Sudah Diambil", muncul notifikasi popup konfirmasi.
- **Pembatalan transaksi yang sudah dibayar** harus melalui permintaan approval ke SPV Regional (jarak jauh) — transaksi lain tetap bisa berjalan normal selama menunggu. Begitu disetujui, status berubah dengan indikator hijau (notifikasi sukses).

### 5.6 Input Cuaca

- Hanya ada satu kondisi yang ditandai: **Hujan** (mulai/berhenti). Saat "Mulai Hujan" ditekan, muncul pesan motivasi untuk kasir.
- Riwayat perubahan cuaca **tidak ditampilkan di outlet** — hanya bisa dilihat di dashboard Pusat.

### 5.7 Closing Stock

- Menampilkan data stok menurut sistem (hasil kalkulasi dari transaksi hari itu), lalu kasir memasukkan hasil hitung stok fisik riil.
- **Tidak perlu approval Pusat** untuk menyimpan closing stock harian.
- Jika ada selisih (stok real < stok sistem), sistem otomatis mengirim notifikasi kerugian ke Pusat — ambang batasnya adalah selisih berapa pun, tanpa toleransi (lihat Bagian 4).
- Closing Stock **wajib diselesaikan lebih dulu** sebelum kasir bisa mengakses Tutup Shift.

### 5.8 Tutup Shift

- Menampilkan rekap: jumlah transaksi, transaksi dibatalkan, total penjualan, dan rincian per metode bayar.
- **Kupon ditampilkan Rp0** di rekap kas fisik (karena bukan kas riil yang diterima kasir).
- Kas fisik dihitung terhadap kas sistem (modal awal + penjualan tunai). Jika ada selisih, shift **tetap bisa ditutup** — selisih otomatis tercatat untuk ditinjau Pusat, tidak memblokir proses tutup shift.

### 5.9 Login SPV Regional

- Autentikasi terpisah: username/password + verifikasi wajah.
- Setelah masuk, SPV bisa melihat rekap tutup shift outlet yang sedang berjalan, dengan modal awal ditampilkan **terkunci** (tidak bisa diubah kasir selama sesi SPV aktif).
- SPV bisa langsung **mengambil total setoran kas** tanpa perlu approval tambahan dari pihak lain.

---

## 6. Data Master yang Dibutuhkan (Belum Tersedia)

- **Resep/komposisi tiap menu** — pemetaan tiap produk ke bahan baku penyusunnya beserta takarannya (contoh: 1 Kopi Susu Gula Aren = X gram kopi bubuk + Y ml susu + Z ml gula aren cair). Data ini **belum tersedia** dan menjadi blocker untuk memfinalisasi skema database stok/bahan baku — perlu sesi pemetaan bersama klien sebelum ERD (Dokumen 3) bisa final.

---

## 7. Hal yang Masih Perlu Dikonfirmasi ke Klien

1. **Payment gateway QRIS** — provider mana yang dipakai, atau dikonfirmasi bahwa Fase 1 memang Tunai-only dan QRIS resmi masuk Fase 2.
2. **Resep/komposisi bahan baku per menu** — perlu sesi khusus dengan klien untuk memetakan ini (lihat Bagian 6).
3. **Toleransi mode offline** — klien perlu tahu bahwa sistem akan mengasumsikan koneksi internet selalu tersedia; kalau ternyata koneksi outlet sering bermasalah, ini perlu didiskusikan ulang sebelum development lanjut karena berdampak ke arsitektur.
4. **Jadwal aktivasi Kupon (kirim.dev)** — apakah ikut Fase 1 atau menyusul di Fase 1.1.

---

## 8. Referensi

- Wireframe final: `wireframe/pos/pos-wireframe-standalone_7.html`
- Catatan hasil meeting klien: `wireframe/pos/catatan aplikasi POS.txt`
- Dokumen KBMS sebelumnya: `KBMS_Rancangan_Sistem_REVISI.docx`

---

## 9. Riwayat Revisi

| Versi | Tanggal | Catatan |
|---|---|---|
| v1 | 12 September 2026 | Draft awal, disusun dari wireframe revisi 1 + catatan meeting + sesi konfirmasi keputusan teknis/bisnis |
