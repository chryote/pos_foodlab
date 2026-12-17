# Starter Project & Repo Setup — Modul POS Kopi Booth (KBMS)

**Status:** Draft v1 — untuk direview sebelum sesi coding dimulai
**Tanggal:** 12 September 2026
**Bagian dari:** Custom ERP Kopi Booth (KBMS) — struktur multi-entity 5 PT
**Terkait:** Dokumen 1 (Spesifikasi Fungsional), Dokumen 2 (Arsitektur & Integrasi), Dokumen 3 (ERD & Skema Database)

---

## 1. Ringkasan

Dokumen ini merinci persiapan teknis proyek supaya begitu sesi Claude Code dimulai, ia bisa langsung bekerja di struktur yang benar — tanpa perlu menebak konvensi, tanpa membangun ulang apa yang sudah ada di repo KBMS, dan dengan konteks penuh dari Dokumen 1–3 yang sudah direview.

Modul POS ini **ditambahkan ke repo KBMS yang sudah berjalan** (Laravel 13 + React + Inertia.js), bukan dibuat sebagai repo terpisah.

---

## 2. Prasyarat Sebelum Sesi Coding Dimulai (Checklist)

Ini yang perlu disiapkan/dipastikan sebelum membuka sesi Claude Code pertama kali:

- [ ] Repo KBMS yang sudah ada bisa diakses di komputer development (sudah di-clone, atau siap di-clone)
- [ ] Konvensi struktur folder & penamaan yang dipakai repo KBMS saat ini sudah diperiksa sekilas — supaya modul POS mengikuti pola yang sama, bukan pola baru yang tidak konsisten. *(Aku belum punya akses langsung ke repo ini, jadi rekomendasi struktur di Bagian 3 adalah best-practice standar Laravel+Inertia — sesuaikan kalau ternyata repo KBMS sudah punya konvensi berbeda, misalnya kalau sudah memakai package modular seperti `nwidart/laravel-modules`.)*
- [ ] Struktur tabel `companies`/PT dan `users` yang sudah ada di KBMS inti sudah dicek — untuk memastikan asumsi relasi di Dokumen 3 Bagian 5 cocok dengan yang sebenarnya
- [ ] Environment lokal (Laragon) sudah terpasang dan project KBMS existing sudah bisa dijalankan (`php artisan serve` / lewat Laragon, `npm run dev`) sebelum menambahkan modul baru
- [ ] Dokumen 1, 2, 3 (dan wireframe + catatan meeting) sudah ditaruh di folder `docs/` pada repo (lihat Bagian 9)
- [ ] Kredensial/API key kirim.dev untuk environment development (kalau modul Kupon ikut digarap di tahap ini — lihat Dokumen 2 Bagian 3.1)

---

## 3. Struktur Folder Modul POS (dalam Repo KBMS)

Rekomendasi struktur — mengikuti pola Laravel + Inertia standar, dikelompokkan per fitur supaya mudah ditemukan dan tidak bercampur dengan modul KBMS lain:

```
app/
  Http/
    Controllers/
      Pos/
        AuthController.php
        ShiftController.php
        OrderController.php
        QueueController.php
        DashboardKasirController.php
        ClosingStockController.php
        WeatherController.php
        SpvController.php
  Models/
    Pos/
      Outlet.php
      Shift.php
      Product.php
      Ingredient.php
      Order.php
      OrderItem.php
      Payment.php
      DeliveryInvoice.php
      ClosingStock.php
      Expense.php
      WeatherLog.php
      CancellationRequest.php
  Services/
    Pos/
      StockDeductionService.php     # logika pengurangan stok otomatis dari resep
      KuponWaService.php            # integrasi kirim.dev
      FaceRecognitionService.php    # verifikasi wajah on-device (sisi server hanya simpan hasil)

database/
  migrations/
    (mengikuti urutan tabel di Dokumen 3, prefix tanggal seperti biasa)
  seeders/
    Pos/
      ProductSeeder.php
      IngredientSeeder.php
      (data resep menyusul setelah sesi pemetaan dengan klien)

resources/
  js/
    Pages/
      Pos/
        Login.jsx
        Transaksi.jsx
        DashboardKasir.jsx
        Antrian.jsx
        Cuaca.jsx
        ClosingStock.jsx
        TutupShift.jsx
        SpvPanel.jsx
    Components/
      Pos/
        (komponen yang dipakai ulang lintas layar, mis. Toast, ChecklistItem, ProductCard)

routes/
  pos.php   # di-include dari routes/web.php, supaya rute POS tidak bercampur dengan rute KBMS lain

public/
  pos/
    manifest.json
    service-worker.js
    icons/
```

Catatan: penamaan di atas mengikuti PascalCase/kebab-case standar Laravel — sesuaikan kalau repo KBMS sudah punya aturan penamaan sendiri.

---

## 4. Environment Development Lokal

- **Tool:** Laragon (Windows)
- Pastikan versi PHP & Node yang dipakai Laragon sesuai requirement Laravel 13 (PHP 8.2+) dan versi Node yang dipakai project KBMS saat ini.
- Jalankan project KBMS existing dulu tanpa perubahan apa pun, pastikan bisa migrate & berjalan normal — baru mulai menambahkan migration/kode modul POS di atasnya, supaya kalau ada error jelas berasal dari kode baru.

---

## 5. Dependency & Package Tambahan yang Kemungkinan Dibutuhkan

| Kebutuhan | Kandidat Package | Catatan |
|---|---|---|
| PWA (manifest + service worker) | `vite-plugin-pwa` | Laravel 13 pakai Vite secara default, plugin ini paling praktis untuk generate manifest & service worker otomatis |
| Face recognition (on-device) | `face-api.js` atau `@tensorflow-models/blazeface` + `face-landmarks-detection` | Perlu spike teknis dulu sesuai Dokumen 2 Bagian 3.3 sebelum dikunci |
| WhatsApp Gateway (kirim.dev) | HTTP client biasa (Laravel `Http::` facade) ke API kirim.dev | Tidak perlu SDK khusus kalau kirim.dev menyediakan REST API sederhana |
| Printer thermal (WebUSB/WebBluetooth) | Native browser API (tidak perlu package tambahan) untuk percobaan awal; kalau perlu companion app, dievaluasi terpisah | Lihat Dokumen 2 Bagian 3.4 |
| QR code generator (tampilan QRIS simulasi/asli) | `simple-qrcode` (PHP) atau generate di sisi frontend | Menyusul Fase 2 |

---

## 6. Environment Variables (.env) Baru yang Perlu Ditambahkan

```
# WhatsApp Gateway (kirim.dev) — Fase 1.1
KIRIMDEV_API_KEY=
KIRIMDEV_API_URL=
KIRIMDEV_SENDER_NUMBER=

# Device provisioning
POS_DEVICE_TOKEN_SECRET=   # dipakai untuk generate/validasi token provisioning device

# (Payment gateway QRIS — menyusul Fase 2, belum perlu diisi sekarang)
```

---

## 7. Rencana Migration & Seeder

- Migration dibuat mengikuti urutan tabel di Dokumen 3 (tabel yang direferensikan tabel lain dibuat lebih dulu — mis. `outlets` sebelum `shifts`, `ingredients` sebelum `product_ingredients`).
- Seeder awal yang bisa langsung dibuat dengan data dummy (tidak menunggu klien): `product_categories`, `products`, `ingredients` (nama & satuan bahan, tanpa resep).
- Seeder yang **menunggu data klien**: `product_ingredients` (resep) — sampai sesi pemetaan bahan baku selesai, development bisa jalan dulu pakai angka dummy supaya fitur pengurangan stok otomatis tetap bisa ditest secara logika.

---

## 8. Konvensi Kode & Git Workflow

- **Branch:** buat branch baru dari branch utama repo KBMS, misalnya `feature/pos-outlet-module`, bukan langsung commit ke branch utama.
- **Commit:** ikuti gaya commit message yang sudah dipakai di histori repo KBMS (cek beberapa commit terakhir sebelum mulai, supaya konsisten).
- **Coding style:** ikuti konvensi PHP (PSR-12) dan React/JSX yang sudah dipakai di file-file KBMS existing — kalau ada `.editorconfig`, `pint.json`, atau `eslint` config di repo, pakai itu sebagai acuan, jangan pasang linter baru yang berbeda aturan.

---

## 9. Dokumentasi yang Perlu Ditaruh di Repo (`docs/`)

Supaya sesi Claude Code punya konteks penuh tanpa perlu dijelaskan ulang dari nol, taruh file-file berikut di folder `docs/pos/` pada repo:

- `Spesifikasi_Fungsional_POS_Kopi_Booth_v1.md` (Dokumen 1)
- `Keputusan_Arsitektur_Integrasi_POS_Kopi_Booth_v1.md` (Dokumen 2)
- `ERD_Skema_Database_POS_Kopi_Booth_v1.md` (Dokumen 3)
- `Starter_Project_Repo_Setup_POS_Kopi_Booth_v1.md` (dokumen ini)
- `pos-wireframe-standalone_7.html` (wireframe final)
- `catatan aplikasi POS.txt` (catatan asli hasil meeting)

---

## 10. Checklist Onboarding Sesi Claude Code (Langkah Pertama)

Urutan yang disarankan saat pertama kali membuka sesi Claude Code untuk modul ini:

1. Minta Claude Code membaca seluruh isi `docs/pos/` lebih dulu sebelum menulis kode apa pun.
2. Minta Claude Code memeriksa struktur repo KBMS yang sudah ada (routing, model, konvensi penamaan) sebelum membuat file baru, supaya modul POS konsisten dengan yang sudah ada — bukan mengikuti rekomendasi di Bagian 3 secara buta kalau ternyata repo sudah punya pola berbeda.
3. Mulai dari migration & model (Dokumen 3) lebih dulu, baru controller, baru halaman React/Inertia — supaya fondasi data benar sebelum UI dibangun.
4. Bangun modul demi modul mengikuti urutan di Dokumen 1 Bagian 5 (Login → Buka Shift → Transaksi → dst.), bukan sekaligus semua, supaya setiap bagian bisa direview sebelum lanjut ke bagian berikutnya.

---

## 11. Referensi

- Dokumen 1 — Spesifikasi Fungsional: `Spesifikasi_Fungsional_POS_Kopi_Booth_v1.md`
- Dokumen 2 — Keputusan Arsitektur & Integrasi: `Keputusan_Arsitektur_Integrasi_POS_Kopi_Booth_v1.md`
- Dokumen 3 — ERD & Skema Database: `ERD_Skema_Database_POS_Kopi_Booth_v1.md`

---

## 12. Riwayat Revisi

| Versi | Tanggal | Catatan |
|---|---|---|
| v1 | 12 September 2026 | Draft awal, disusun dari Dokumen 1–3 dan keputusan environment (Laragon, basis repo KBMS existing) |
