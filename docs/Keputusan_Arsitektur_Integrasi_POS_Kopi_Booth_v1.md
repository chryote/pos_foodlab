# Keputusan Arsitektur & Integrasi Pihak Ketiga — Modul POS Kopi Booth (KBMS)

**Status:** Draft v1 — untuk direview sebelum development dimulai
**Tanggal:** 12 September 2026
**Bagian dari:** Custom ERP Kopi Booth (KBMS) — struktur multi-entity 5 PT
**Terkait:** Dokumen 1 — Spesifikasi Fungsional (`Spesifikasi_Fungsional_POS_Kopi_Booth_v1.md`)

---

## 1. Ringkasan

Dokumen ini merinci keputusan arsitektur dan integrasi pihak ketiga yang menjadi dasar teknis pembangunan modul POS — hal-hal yang perlu dikunci di awal karena mempengaruhi struktur kode dan database sejak baris pertama, bukan sesuatu yang bisa "ditambahkan belakangan" tanpa refactor besar.

---

## 2. Arsitektur Aplikasi

| Aspek | Keputusan | Catatan |
|---|---|---|
| Struktur aplikasi | Satu aplikasi Laravel, multi-outlet | Semua outlet dilayani satu instance, dipisah lewat kolom `outlet_id` di tabel-tabel transaksional. Tidak ada subdomain/instance terpisah per outlet. |
| Database | Menyatu dengan database KBMS pusat | POS jadi salah satu modul dalam skema ERP yang sama, bukan database terpisah yang perlu disinkronkan. |
| Basis kode | Dibangun di atas repo KBMS yang sudah ada | Bukan repo baru — mengikuti konvensi & struktur folder yang sudah berjalan di project KBMS (Laravel 13 + React + Inertia.js). |
| Mode koneksi | Online-only (tidak offline-first) | Sesuai keputusan di Dokumen 1 — POS mengasumsikan koneksi internet selalu tersedia di outlet. Ini menyederhanakan arsitektur front-end (tidak perlu service worker dengan queue sinkronisasi offline). |
| Instalasi ke device | PWA (Progressive Web App) | Tetap perlu manifest + service worker dasar supaya bisa di-*install* ke homescreen tablet dan terasa seperti aplikasi native — tapi service worker-nya cukup untuk caching aset statis & installability, tidak untuk antrian transaksi offline. |
| Real-time / sinkronisasi | Polling berkala (bukan WebSocket) untuk Fase 1 | Untuk pilot 1 outlet, polling ringan (misal setiap 5–10 detik) via Inertia/Axios sudah cukup untuk update status Antrian, notifikasi approval SPV, dan tampilan layar TV. WebSocket (Laravel Reverb) bisa dipertimbangkan di fase rollout multi-outlet kalau kebutuhan near-real-time meningkat. |

---

## 3. Integrasi Pihak Ketiga

### 3.1 WhatsApp Gateway — Kupon (Fase 1.1)

- **Provider:** kirim.dev (sudah dipilih)
- **Yang perlu disiapkan sebelum development modul ini dimulai:**
  - Akun & API key kirim.dev untuk environment development dan production (biasanya terpisah)
  - Dokumentasi API resmi kirim.dev — format request untuk kirim pesan, dan mekanisme callback/webhook untuk status terkirim & dibaca
  - Nomor WhatsApp bisnis yang akan dipakai untuk mengirim kode kupon ke pelanggan
  - Format template pesan kupon yang akan dikirim (perlu didiskusikan dengan klien — apakah perlu approval template dari WhatsApp Business API kalau kirim.dev memakai jalur resmi Meta, atau bisa langsung tanpa template kalau memakai jalur non-official)
- **Status:** Siap dikerjakan begitu API key & dokumentasi tersedia. Tidak memblokir development modul lain.

### 3.2 Payment Gateway QRIS (Fase 2 — belum diputuskan)

Belum ada keputusan provider. Tiga opsi umum yang bisa dipertimbangkan saat sudah waktunya:

| Opsi | Karakteristik |
|---|---|
| Midtrans | Populer di Indonesia, dokumentasi lengkap, mendukung QRIS dinamis, biaya per transaksi standar industri |
| Xendit | Alternatif dengan API yang juga banyak dipakai startup lokal, onboarding relatif cepat |
| Kerja sama bank langsung | Bisa lebih murah untuk volume besar, tapi proses onboarding & integrasi biasanya lebih lambat dan butuh perjanjian formal dengan bank |

**Rekomendasi:** tunda keputusan ini sampai mendekati Fase 2, supaya tidak mengunci arsitektur pembayaran terlalu dini. Untuk Fase 1, tombol QRIS di UI cukup disembunyikan/dinonaktifkan.

### 3.3 Face Recognition (absensi kasir & SPV)

Diputuskan diproses **on-device** (lokal), bukan API cloud, karena data biometrik karyawan sensitif dan sebaiknya tidak dikirim ke pihak ketiga tanpa keperluan mendesak.

**Pendekatan teknis yang direkomendasikan:**
- Library open-source berbasis browser (contoh: face-api.js atau TensorFlow.js dengan model face landmark/embedding) yang berjalan di tablet via kamera depan, tanpa mengirim gambar ke server.
- **Alur enrollment:** saat karyawan pertama kali didaftarkan (oleh admin/IT), sistem merekam beberapa sampel wajah dan menyimpan *embedding* (representasi angka wajah) — bukan foto mentah — untuk dibandingkan saat absensi. Ini perlu diputuskan: embedding disimpan di server (agar karyawan bisa absen dari device manapun yang terdaftar) atau hanya di device tempat dia terdaftar.
- **Perlu didiskusikan dengan klien:** persetujuan/consent karyawan atas perekaman data wajah untuk keperluan absensi, dan kebijakan retensi data tersebut.

**Status:** perlu riset teknis singkat (spike) di awal development untuk memastikan library yang dipilih cukup akurat & ringan untuk device tablet yang akan dipakai outlet, sebelum diimplementasikan penuh.

### 3.4 Printer Thermal (USB & Bluetooth)

Ini titik yang perlu perhatian khusus secara teknis, karena aplikasi berjalan sebagai PWA di browser — browser tidak otomatis punya akses ke printer USB/Bluetooth seperti aplikasi native.

**Opsi pendekatan:**

| Opsi | Cara kerja | Kelebihan | Kekurangan |
|---|---|---|---|
| WebUSB / WebBluetooth API | Browser (Chrome di Android) mengakses printer langsung lewat API WebUSB/WebBluetooth, dengan izin pengguna | Tidak perlu aplikasi tambahan, murni web | Dukungan printer bervariasi, butuh printer yang expose raw USB/BT tanpa driver khusus, ada prompt izin yang harus diklik user |
| Companion print-bridge (aplikasi kecil lokal di tablet) | Aplikasi native/ringan berjalan di tablet, menerima perintah cetak dari web app lewat `localhost`, lalu mengirim ke printer via driver resmi | Lebih stabil & kompatibel luas, tidak tergantung dukungan browser | Perlu instal aplikasi tambahan di tablet saat provisioning (menambah satu langkah ke proses IT) |

**Rekomendasi:** coba WebUSB/WebBluetooth dulu karena lebih sederhana (sejalan dengan pendekatan PWA murni), dengan companion print-bridge sebagai *fallback* kalau saat uji coba printer yang dipakai klien ternyata tidak kompatibel. Perlu tahu merek/tipe printer USB & Bluetooth yang akan dipakai klien untuk memastikan kompatibilitas sebelum development modul cetak struk dimulai.

---

## 4. Device Provisioning & Keamanan Akses

### 4.1 Provisioning token device

- Dilakukan oleh tim IT sebelum tablet dikirim ke outlet (sesuai Dokumen 1).
- Secara teknis: setiap tablet diberi token/config unik (bisa disimpan sebagai file config yang di-embed ke PWA saat instalasi, atau lewat parameter aktivasi satu kali yang disimpan di local storage device setelah proses provisioning).
- Token ini yang nantinya dicek di level proxy (lihat 4.2) untuk membedakan akses sah dari akses publik biasa.

### 4.2 Blokir akses publik di level proxy

- Siapa pun yang membuka domain aplikasi lewat browser biasa (tanpa PWA terinstal / tanpa token device yang sah) akan mendapat halaman 404 generic, bukan halaman login.
- **Pendekatan implementasi:** konfigurasi di reverse proxy (Nginx) yang memeriksa header/cookie token khusus sebelum meneruskan request ke aplikasi Laravel; kalau tidak ada atau tidak valid, proxy langsung mengembalikan 404 tanpa menyentuh aplikasi sama sekali.
- **Perlu dikonfirmasi:** infrastruktur hosting saat ini sudah pakai Nginx/reverse proxy apa, supaya konfigurasi ini bisa disesuaikan dengan setup yang ada (bukan infrastruktur baru dari nol).

---

## 5. Ringkasan Status Keputusan

| Item | Status |
|---|---|
| Struktur aplikasi (single app, multi-outlet) | ✅ Terkunci |
| Database menyatu dengan KBMS pusat | ✅ Terkunci |
| Mode online-only (bukan offline-first) | ✅ Terkunci |
| Strategi real-time (polling untuk Fase 1) | ✅ Terkunci |
| WA Gateway kupon (kirim.dev) | ✅ Provider terkunci — menunggu API key & dokumentasi untuk mulai integrasi |
| Payment gateway QRIS | ⏳ Belum diputuskan — dijadwalkan Fase 2 |
| Face recognition (library & alur enrollment) | ⏳ Perlu spike teknis singkat sebelum implementasi penuh |
| Printer thermal (WebUSB/WebBluetooth vs companion app) | ⏳ Perlu tahu merek/tipe printer klien untuk uji kompatibilitas |
| Proxy blocking non-PWA access | ⏳ Perlu info infrastruktur hosting/reverse proxy yang sedang dipakai |

---

## 6. Risiko & Catatan Teknis

- **Risiko koneksi outlet:** karena sistem online-only, gangguan internet di outlet akan langsung menghentikan kemampuan bertransaksi. Ini sudah dicatat sebagai hal yang perlu dikonfirmasi ulang ke klien di Dokumen 1.
- **Risiko kompatibilitas printer:** WebUSB/WebBluetooth tidak seuniversal aplikasi native — perlu uji coba langsung dengan unit printer yang akan dipakai klien sebelum development modul cetak struk final, supaya tidak ada kejutan di akhir.
- **Risiko akurasi face recognition:** kondisi pencahayaan booth outdoor/semi-outdoor bisa mempengaruhi akurasi — perlu diuji di kondisi nyata, bukan hanya di lingkungan development.

---

## 7. Referensi

- Dokumen 1 — Spesifikasi Fungsional: `Spesifikasi_Fungsional_POS_Kopi_Booth_v1.md`
- Wireframe final: `wireframe/pos/pos-wireframe-standalone_7.html`

---

## 8. Riwayat Revisi

| Versi | Tanggal | Catatan |
|---|---|---|
| v1 | 12 September 2026 | Draft awal, disusun dari hasil konfirmasi keputusan teknis/bisnis dengan Hajar |
