# ERD & Skema Database — Modul Stok Pusat (STK), Supply Chain (SCM), SDM & Penggajian (KBMS)

**Status:** Draft v1 — untuk direview sebelum development dimulai
**Tanggal:** 21 September 2026
**Bagian dari:** Custom ERP Kopi Booth (KBMS) — struktur multi-entity 5 PT
**Terkait:** `ERD_Skema_Database_POS_Kopi_Booth_v1.md` (Dokumen sebelumnya, modul POS — sudah dibangun)

---

## 1. Ringkasan & Prinsip Desain

Dokumen ini merancang skema database untuk tiga modul lanjutan menyusul POS: **STK** (bagian stok pusat — bagian stok outlet sudah ada di modul POS), **SCM** (produksi → packing → pengiriman → retur), dan **SDM & Penggajian** (digabung jadi satu modul, lihat diskusi sebelumnya).

Prinsip yang dipegang:
- **Tidak mengubah tabel POS yang sudah berjalan di produksi** (`ingredient_stocks`, `stock_movements`, `outlets`, `user_outlet_roles`, dll) — modul baru menambah tabel paralel/terhubung, bukan me-refactor yang sudah ada.
- **`companies` diperluas dengan kolom `type`** supaya kode bisa membedakan perilaku per jenis PT, bukan cuma nama.
- **PT Produksi/Packing/Pengiriman tidak punya konsep "outlet"** — mereka beroperasi sebagai satu fasilitas terpusat per PT (sesuai dokumen Rancangan, tidak ada indikasi multi-lokasi di ketiga PT ini), jadi role-nya di-scope ke `company_id` langsung lewat tabel pivot baru `user_company_roles` (paralel `user_outlet_roles`).
- **Purchase Order (`purchase_orders`) adalah titik serah terima STK → SCM** — STK berhenti begitu draft PO dibuat, SCM mulai dari situ.

---

## 2. Perluasan Tabel Inti

### 2.1 `companies` — tambah kolom `type`

| Kolom | Tipe | Keterangan |
|---|---|---|
| type | enum | `holding`, `produksi`, `packing`, `pengiriman`, `penjualan` — **kolom baru** |

Migration: `ALTER TABLE companies ADD COLUMN type ...`, backfill row PT Penjualan yang sudah ada dengan `type = 'penjualan'`. 4 PT lain (Holding, Produksi, Packing, Pengiriman) di-seed baru saat modul ini mulai dibangun.

### 2.2 `user_company_roles` *(tabel baru — paralel `user_outlet_roles`)*

Untuk role yang di-scope ke PT (bukan ke outlet spesifik): SPV Produksi, SPV Packing, SPV Pengiriman, Manajer Holding, Owner.

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| user_id | bigint FK → users | |
| company_id | bigint FK → companies | |
| role | enum | `spv_produksi`, `spv_packing`, `spv_pengiriman`, `manajer_holding`, `owner` |
| is_active | boolean | |

`spv_regional` dan `kasir` **tetap** di `user_outlet_roles` (tidak pindah) — mereka memang scope-nya per outlet, bukan per PT.

---

## 3. Modul STK — Stok Pusat & Auto-Order

### 3.1 `warehouse_stocks` *(stok bahan baku di PT Produksi — analog `ingredient_stocks` level outlet)*

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| company_id | bigint FK → companies | Selalu PT Produksi, tapi tidak di-hardcode — dibiarkan generic kalau nanti ada >1 fasilitas produksi |
| ingredient_id | bigint FK → ingredients | Reuse tabel `ingredients` yang sudah ada dari POS |
| current_stock | decimal | |

### 3.2 `warehouse_stock_movements` *(ledger — analog `stock_movements`)*

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| company_id | bigint FK | |
| ingredient_id | bigint FK | |
| type | enum | `produksi_masuk`, `keluar_ke_packing`, `penyesuaian` |
| qty | decimal | Positif/negatif sesuai arah, pola sama seperti `stock_movements` |
| ref_type | string | `production_batches`, `packing_orders` |
| ref_id | bigint | |
| created_at | timestamp | |

### 3.3 `stock_thresholds` *(batas minimum & target stok per outlet — trigger auto-order)*

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| outlet_id | bigint FK → outlets | |
| ingredient_id | bigint FK → ingredients | |
| min_qty | decimal | Kalau `ingredient_stocks.current_stock` < ini, trigger draft PO |
| par_qty | decimal | Target level pengisian ulang — **kolom baru**, lihat aturan `qty_diminta` di bawah |

Dicek via Laravel Task Scheduler (job berkala, bukan real-time) — bandingkan `ingredient_stocks.current_stock` per outlet terhadap `stock_thresholds.min_qty`, buat `purchase_orders` berstatus `draft` kalau belum ada PO aktif untuk kombinasi outlet+ingredient yang sama (hindari duplikat draft).

**Aturan `qty_diminta` (asumsi kerja default, belum dikonfirmasi klien — direview ulang nanti):** pakai pola *par level*, bukan jumlah tetap. `qty_diminta = par_qty - current_stock` (hanya dibuat kalau hasilnya positif). Alasan pilih ini dibanding jumlah tetap per ingredient: jumlah tetap tidak realistis karena seberapa habis stok saat trigger bisa beda-beda tiap kejadian (kadang baru sedikit di bawah `min_qty`, kadang sudah jauh lebih rendah) — par level otomatis menyesuaikan sesuai kondisi aktual. `min_qty` dan `par_qty` diisi manual per ingredient per outlet oleh Pusat/Admin saat setup (tidak dihitung otomatis dari histori penjualan di MVP ini — itu penyempurnaan yang bisa menyusul di Fase 2).

### 3.4 `purchase_orders` — titik serah terima ke SCM

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| outlet_id | bigint FK → outlets | Outlet peminta |
| po_no | string unique | mis. `PO-20260921-0003` |
| status | enum | `draft`, `menunggu_approval_spv`, `disetujui_spv`, `ditolak_spv`, `diproses_produksi`, `dikemas`, `dikirim`, `diterima` |
| source | enum | `auto` (dari trigger stok menipis), `manual` (diajukan SPV Regional langsung) |
| approved_by | bigint FK nullable → users | SPV Regional |
| approved_at | timestamp nullable | |
| created_at | timestamp | |

### 3.5 `purchase_order_items`

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| purchase_order_id | bigint FK | |
| ingredient_id | bigint FK | |
| qty_diminta | decimal | Dihitung sistem (auto) atau diinput manual |
| qty_disetujui | decimal nullable | SPV bisa revisi jumlah saat approve |

---

## 4. Modul SCM — Produksi → Packing → Pengiriman → Retur

### 4.1 `production_batches` *(PT Produksi)*

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| purchase_order_id | bigint FK nullable → purchase_orders | Nullable karena produksi rutin tidak selalu dipicu PO spesifik |
| batch_no | string unique | |
| status | enum | `diproses`, `selesai` |
| produced_by | bigint FK → users | SPV Produksi |
| started_at | timestamp | |
| finished_at | timestamp nullable | |

### 4.2 `production_batch_items`

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| production_batch_id | bigint FK | |
| ingredient_id | bigint FK | |
| qty_dihasilkan | decimal | |

### 4.3 `packing_orders` *(PT Packing)*

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| production_batch_id | bigint FK | |
| status | enum | `menunggu`, `dikemas`, `qc_lolos`, `qc_gagal`, `handover_pengiriman` |
| packed_by | bigint FK → users | SPV Packing |
| qc_by | bigint FK nullable → users | |
| qc_note | string nullable | |
| packed_at | timestamp nullable | |

### 4.4 `packing_order_items`

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| packing_order_id | bigint FK | |
| ingredient_id | bigint FK | |
| qty_dikemas | decimal | |

### 4.5 `shipments` *(PT Pengiriman)*

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| packing_order_id | bigint FK | |
| outlet_id | bigint FK → outlets | Tujuan |
| vendor_logistik | string nullable | |
| status | enum | `menunggu_pickup`, `dalam_perjalanan`, `terkirim` |
| shipped_by | bigint FK → users | SPV Pengiriman |
| shipped_at | timestamp nullable | |
| delivered_at | timestamp nullable | |

**Sambungan ke POS yang sudah ada:** tabel `delivery_invoices` (outlet, sudah ada sejak modul POS) mendapat kolom baru `shipment_id` (nullable FK → shipments) — begitu `shipments.status = 'terkirim'`, outlet membuat `delivery_invoices` seperti alur sekarang, tapi kini tertaut ke shipment aslinya alih-alih invoice manual berdiri sendiri. Ini **perluasan**, bukan perubahan struktur `delivery_invoices` yang sudah ada.

### 4.6 `return_requests` *(retur/komplain)*

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| outlet_id | bigint FK | |
| delivery_invoice_id | bigint FK nullable | Kalau retur karena barang rusak saat terima |
| type | enum | `barang_rusak`, `kelebihan_stok` |
| status | enum | `diajukan`, `disetujui_spv`, `diambil_pengiriman`, `selesai` |
| requested_by | bigint FK → users | |
| approved_by | bigint FK nullable → users | SPV Regional |
| created_at | timestamp | |

---

## 5. Modul SDM & Penggajian *(digabung — lihat justifikasi di diskusi sebelumnya)*

### 5.1 `employees` *(profil pegawai — extend `users`, bukan duplikat)*

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| user_id | bigint FK → users | |
| company_id | bigint FK → companies | PT tempat pegawai bernaung |
| employment_type | enum | `tetap`, `paruh_waktu` |
| base_salary | decimal | Basis perhitungan payroll |
| joined_at | date | |
| status | enum | `aktif`, `nonaktif` |

### 5.2 `payroll_periods`

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| company_id | bigint FK | |
| period_month | date | Tanggal 1 bulan berjalan |
| status | enum | `draft`, `final` |
| generated_at | timestamp | |

### 5.3 `payslips`

| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| payroll_period_id | bigint FK | |
| employee_id | bigint FK → employees | |
| total_shift_hadir | integer | Dihitung dari `shifts`/`attendance_logs` yang sudah ada |
| gaji_pokok | decimal | |
| total_gaji | decimal | |
| generated_at | timestamp | |

**Sambungan ke POS yang sudah ada:** perhitungan `total_shift_hadir` langsung query ke `attendance_logs` dan `shifts` (kasir) — tidak perlu tabel absensi baru untuk kasir, hanya perlu versi absensi setara untuk SPV Produksi/Packing/Pengiriman (belum ada — akan mengikuti pola `attendance_logs` yang sudah ada, ditambah kolom untuk membedakan verifikasi lewat outlet vs lewat company).

---

## 6. Diagram Relasi (ringkas — hanya tabel baru & titik sambung ke POS)

```mermaid
erDiagram
    OUTLETS ||--o{ STOCK_THRESHOLDS : has
    OUTLETS ||--o{ PURCHASE_ORDERS : requests
    INGREDIENT_STOCKS ||--o{ STOCK_THRESHOLDS : monitored_by

    COMPANIES ||--o{ USER_COMPANY_ROLES : has
    COMPANIES ||--o{ WAREHOUSE_STOCKS : has
    COMPANIES ||--o{ EMPLOYEES : employs

    PURCHASE_ORDERS ||--o{ PURCHASE_ORDER_ITEMS : contains
    PURCHASE_ORDERS ||--o| PRODUCTION_BATCHES : fulfilled_by

    PRODUCTION_BATCHES ||--o{ PRODUCTION_BATCH_ITEMS : produces
    PRODUCTION_BATCHES ||--o| PACKING_ORDERS : handed_to

    PACKING_ORDERS ||--o{ PACKING_ORDER_ITEMS : contains
    PACKING_ORDERS ||--o| SHIPMENTS : handed_to

    SHIPMENTS ||--o| DELIVERY_INVOICES : confirmed_by
    SHIPMENTS }o--|| OUTLETS : destined_to

    DELIVERY_INVOICES ||--o{ RETURN_REQUESTS : may_trigger

    EMPLOYEES ||--o{ PAYSLIPS : receives
    PAYROLL_PERIODS ||--o{ PAYSLIPS : contains
```

---

## 7. Catatan & Hal yang Perlu Dikonfirmasi

- ✅ **Multi-lokasi PT Produksi/Packing/Pengiriman — terkonfirmasi 21 September 2026: 1 fasilitas saja untuk masing-masing PT.** Tidak perlu tabel `facilities` terpisah — `warehouse_stocks`/`user_company_roles` tetap di-scope langsung ke `company_id` sesuai draft, satu row `companies` = satu lokasi fisik untuk Produksi/Packing/Pengiriman. Beda dengan PT Penjualan yang eksplisit multi-outlet, sehingga tetap butuh tabel `outlets` sendiri.
- ✅ **Absensi staf non-kasir — terkonfirmasi 21 September 2026: akan dibuatkan web app/link absensi khusus, terpisah dari POS, dan staf-nya ditempatkan (assigned) ke PT tertentu.** Ini konsisten dengan pola provisioning-per-lokasi yang sudah ada di POS (device token per outlet) — kemungkinan besar tiap PT Produksi/Packing/Pengiriman/Holding dapat link/token provisioning sendiri, analog tapi terpisah dari punya outlet. Implikasi skema: `attendance_logs` (`outlet_id` wajib sekarang) perlu diperluas — `outlet_id` jadi nullable, tambah kolom `company_id` nullable, dengan constraint "harus isi salah satu" (kasir → `outlet_id`, staf PT lain → `company_id`). Ini satu-satunya penyesuaian ke tabel POS yang sudah berjalan di produksi, jadi perlu hati-hati saat migration (tambah kolom + constraint, tidak mengubah data lama).
- **Retur "kelebihan stok" (`return_requests.type = kelebihan_stok`) — asumsi kerja default, belum dikonfirmasi klien, direview ulang nanti:** tidak dibuat tabel penjemputan terpisah untuk MVP. Alurnya cukup: outlet ajukan (`diajukan`) → SPV Regional setuju (`disetujui_spv`) → SPV Pengiriman tandai `selesai` secara manual setelah barang fisik benar-benar diambil dari outlet — tanpa tracking status bertahap seperti `shipments` (tidak ada `dalam_perjalanan`, dll). Alasan: dokumen sumber tidak merinci sampai level itu, dan volume retur untuk pilot 1 outlet kemungkinan kecil sehingga tracking sederhana ini cukup — bisa diperluas ke pola seperti `shipments` kalau nanti volumenya ternyata signifikan.
- **`qty_diminta` di `purchase_order_items` saat auto-trigger — asumsi kerja default, belum dikonfirmasi klien, direview ulang nanti:** dipindah jadi keputusan (bukan open question lagi) — lihat aturan par-level di Bagian 3.3.

---

## 8. Referensi

- `ERD_Skema_Database_POS_Kopi_Booth_v1.md` — skema POS yang sudah dibangun (outlets, ingredient_stocks, stock_movements, delivery_invoices, dll)
- `Keputusan_Arsitektur_Integrasi_POS_Kopi_Booth_v1.md` — keputusan arsitektur dasar (single app, database menyatu)
- Dokumen Rancangan (28 Juni 2026) — struktur PT & alur supply chain/order bahan/setoran kas

---

## 9. Riwayat Revisi

| Versi | Tanggal | Catatan |
|---|---|---|
| v1 | 21 September 2026 | Draft awal, hasil diskusi metodologi (schema-first-in-repo, gabung SDM+Penggajian, pisah STK/SCM) |
