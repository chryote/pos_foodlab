# ERD & Skema Database — Modul POS Kopi Booth (KBMS)

**Status:** Draft v1 — untuk direview sebelum development dimulai
**Tanggal:** 12 September 2026
**Bagian dari:** Custom ERP Kopi Booth (KBMS) — struktur multi-entity 5 PT
**Terkait:** Dokumen 1 (Spesifikasi Fungsional), Dokumen 2 (Keputusan Arsitektur)

---

## 1. Ringkasan & Asumsi

Skema di bawah dirancang untuk **menyatu dengan database KBMS pusat** (bukan database terpisah), sesuai keputusan di Dokumen 2. Beberapa asumsi dibuat karena skema inti KBMS (di luar modul POS) belum tercakup di dokumen ini:

- Diasumsikan sudah ada tabel `companies` (atau sejenis) yang merepresentasikan struktur 5 PT di KBMS — tabel `outlets` di bawah merujuk ke sana lewat `company_id`.
- Diasumsikan sudah ada tabel `users` yang dipakai bersama di seluruh KBMS untuk login — modul POS menambahkan tabel pivot `user_outlet_roles` untuk memetakan siapa berperan apa di outlet mana, tanpa mengubah tabel `users` inti.
- **Resep/komposisi produk (`product_ingredients`) belum bisa diisi** — ini blocker yang sudah dicatat di Dokumen 1 Bagian 6, perlu sesi pemetaan bersama klien sebelum data seed bisa dibuat. Struktur tabelnya tetap dirancang di sini supaya development bisa jalan duluan dengan data dummy, menyusul data asli belakangan.

---

## 2. Diagram Relasi (Entity Relationship)

```mermaid
erDiagram
    OUTLETS ||--o{ SHIFTS : has
    OUTLETS ||--o{ USER_OUTLET_ROLES : has
    OUTLETS ||--o{ DEVICE_PROVISIONINGS : has
    OUTLETS ||--o{ INGREDIENT_STOCKS : has
    OUTLETS ||--o{ DELIVERY_INVOICES : has
    OUTLETS ||--o{ CLOSING_STOCKS : has
    OUTLETS ||--o{ WEATHER_LOGS : has
    OUTLETS ||--o{ ORDERS : has

    USERS ||--o{ USER_OUTLET_ROLES : assigned
    USERS ||--o{ FACE_ENROLLMENTS : enrolls
    USERS ||--o{ ATTENDANCE_LOGS : logs

    SHIFTS ||--o{ ORDERS : contains
    SHIFTS ||--o{ EXPENSES : records
    SHIFTS ||--o{ SHIFT_CHECKLISTS : requires
    SHIFTS }o--|| USERS : opened_by

    PRODUCTS ||--o{ PRODUCT_INGREDIENTS : composed_of
    INGREDIENTS ||--o{ PRODUCT_INGREDIENTS : used_in
    INGREDIENTS ||--o{ INGREDIENT_STOCKS : tracked_per_outlet
    INGREDIENTS ||--o{ STOCK_MOVEMENTS : moves

    ORDERS ||--o{ ORDER_ITEMS : contains
    ORDERS ||--o| PAYMENTS : paid_by
    ORDERS ||--o| CANCELLATION_REQUESTS : may_have
    ORDERS ||--o| COUPON_TRANSACTIONS : may_have
    PRODUCTS ||--o{ ORDER_ITEMS : sold_as

    DELIVERY_INVOICES ||--o{ DELIVERY_INVOICE_ITEMS : contains
    INGREDIENTS ||--o{ DELIVERY_INVOICE_ITEMS : received

    CLOSING_STOCKS ||--o{ CLOSING_STOCK_ITEMS : contains
    INGREDIENTS ||--o{ CLOSING_STOCK_ITEMS : counted
```

*(Diagram ini menampilkan relasi utama secara ringkas — tabel referensi kecil seperti `product_categories` tidak ditampilkan di diagram supaya tetap terbaca, tapi tercantum lengkap di rincian tabel Bagian 3.)*

---

## 3. Rincian Tabel

### 3.1 Outlet, Akses & Absensi

**`outlets`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| company_id | bigint FK | Referensi ke tabel PT/company inti KBMS |
| name | string | Nama outlet (mis. "Jl. Merdeka No. 12") |
| address | string | |
| is_active | boolean | |

**`user_outlet_roles`** *(pivot — user bisa punya role berbeda di outlet berbeda)*
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| user_id | bigint FK → users | |
| outlet_id | bigint FK → outlets | |
| role | enum | `kasir`, `spv_regional`, `admin_pusat` |
| is_active | boolean | |

**`daily_credentials`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| outlet_id | bigint FK | |
| valid_date | date | Tanggal berlaku kredensial ini |
| username | string | |
| password_hash | string | |
| generated_at | timestamp | |

**`device_provisionings`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| outlet_id | bigint FK | |
| device_token | string (unique) | Token yang dicek di level proxy |
| provisioned_by | bigint FK → users | Staf IT yang melakukan provisioning |
| provisioned_at | timestamp | |
| status | enum | `aktif`, `dinonaktifkan` |

**`face_enrollments`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| user_id | bigint FK → users | |
| embedding_data | text/blob | Representasi wajah (bukan foto mentah) — lihat Dokumen 2 Bagian 3.3 |
| enrolled_at | timestamp | |

**`attendance_logs`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| user_id | bigint FK | |
| outlet_id | bigint FK | |
| verified_at | timestamp | |
| method | enum | `face_recognition` |

### 3.2 Shift & Kas

**`shifts`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| outlet_id | bigint FK | |
| kasir_id | bigint FK → users | |
| modal_awal | decimal | |
| opened_at | timestamp | |
| closed_at | timestamp nullable | |
| kas_fisik | decimal nullable | Diisi saat tutup shift |
| selisih | decimal nullable | `kas_fisik - kas_sistem` |
| status | enum | `berjalan`, `ditutup` |

**`shift_checklists`** *(opsional — untuk audit checklist buka booth)*
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| shift_id | bigint FK | |
| item_key | string | mis. `bersihkan_meja`, `nyalakan_tv` |
| checked_at | timestamp | |

### 3.3 Produk & Stok

**`product_categories`**
| Kolom | Tipe |
|---|---|
| id | bigint PK |
| name | string (`Kopi`, `Non-Kopi`, `Snack`) |

**`products`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| category_id | bigint FK | |
| name | string | Varian sudah baked-in di nama produk (mis. "Kopi Susu Gula Aren") |
| price | decimal | |
| is_active | boolean | |

**`ingredients`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| name | string | mis. "Kopi Bubuk", "Susu UHT" |
| unit | string | gram, ml, pcs — **perlu disepakati konsisten per bahan** |

**`product_ingredients`** *(resep — BELUM ADA DATA, lihat Bagian 4)*
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| product_id | bigint FK | |
| ingredient_id | bigint FK | |
| qty_per_unit | decimal | Takaran bahan per 1 unit produk terjual |

**`ingredient_stocks`** *(stok kecil per outlet)*
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| outlet_id | bigint FK | |
| ingredient_id | bigint FK | |
| current_stock | decimal | |

**`stock_movements`** *(ledger semua pergerakan stok — masuk, keluar karena terjual, penyesuaian closing stock)*
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| outlet_id | bigint FK | |
| ingredient_id | bigint FK | |
| type | enum | `masuk_invoice`, `keluar_penjualan`, `penyesuaian_closing` |
| qty | decimal | Positif/negatif sesuai arah |
| ref_type | string | Nama tabel referensi (`orders`, `delivery_invoices`, `closing_stocks`) |
| ref_id | bigint | ID referensi |
| created_at | timestamp | |

**`delivery_invoices`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| outlet_id | bigint FK | |
| invoice_no | string | Input manual atau hasil scan |
| tanggal | date | |
| status | enum | `menunggu_approval`, `disetujui` |
| approved_by | bigint FK nullable → users (Pusat) | |
| approved_at | timestamp nullable | |

**`delivery_invoice_items`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| delivery_invoice_id | bigint FK | |
| ingredient_id | bigint FK | |
| qty_kirim | decimal | Jumlah menurut surat jalan |
| qty_real | decimal | Jumlah yang benar-benar diterima & dihitung staf |

**`closing_stocks`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| outlet_id | bigint FK | |
| shift_id | bigint FK | |
| tanggal | date | |
| has_kerugian | boolean | Terisi otomatis kalau ada item dengan stok real < stok sistem |
| created_at | timestamp | |

**`closing_stock_items`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| closing_stock_id | bigint FK | |
| ingredient_id | bigint FK | |
| stok_sistem | decimal | Hasil kalkulasi otomatis dari transaksi hari itu |
| stok_real | decimal | Input staf |
| selisih | decimal | `stok_real - stok_sistem` (negatif = kerugian) |

### 3.4 Transaksi

**`orders`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| outlet_id | bigint FK | |
| shift_id | bigint FK | |
| kasir_id | bigint FK → users | |
| invoice_no | string (unique) | mis. `INV-20260831-0007` |
| queue_no | integer | Nomor antrian harian, reset tiap hari |
| total | decimal | |
| payment_method | enum | `tunai`, `kupon`, `qris` (kupon & qris non-aktif Fase 1, lihat Dokumen 1) |
| status | enum | `diproses`, `siap`, `diambil`, `dibatalkan` |
| created_at | timestamp | |

**`order_items`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| order_id | bigint FK | |
| product_id | bigint FK | |
| qty | integer | |
| price | decimal | Harga saat transaksi (disimpan terpisah dari `products.price` supaya histori tidak berubah kalau harga produk diupdate belakangan) |

**`payments`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| order_id | bigint FK | |
| method | enum | `tunai`, `kupon`, `qris` |
| amount | decimal | |
| tunai_dibayar | decimal nullable | Khusus metode tunai |
| kembalian | decimal nullable | Khusus metode tunai |
| status | enum | `berhasil` |
| paid_at | timestamp | |

**`coupon_transactions`** *(Fase 1.1)*
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| order_id | bigint FK | |
| phone_number | string | Nomor WA pelanggan |
| wa_message_id | string nullable | ID pesan dari kirim.dev untuk tracking status |
| status | enum | `terkirim`, `terverifikasi` |
| sent_at | timestamp | |
| verified_at | timestamp nullable | |

**`cancellation_requests`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| order_id | bigint FK | |
| requested_by | bigint FK → users (kasir) | |
| status | enum | `menunggu`, `disetujui`, `ditolak` |
| approved_by | bigint FK nullable → users (SPV) | |
| requested_at | timestamp | |
| resolved_at | timestamp nullable | |

### 3.5 Operasional Outlet Lainnya

**`expenses`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| outlet_id | bigint FK | |
| shift_id | bigint FK | |
| nominal | decimal | |
| note | string nullable | |
| photo_path | string nullable | Path bukti foto nota |
| created_by | bigint FK → users | |
| created_at | timestamp | |

**`weather_logs`**
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| outlet_id | bigint FK | |
| status | enum | `normal`, `hujan` |
| changed_by | bigint FK → users | |
| changed_at | timestamp | |

---

## 4. Catatan Data yang Masih Terbuka

- **`product_ingredients` (resep/komposisi menu)** — struktur tabel sudah siap, tapi datanya belum ada. Ini blocker utama sebelum fitur pengurangan stok otomatis saat penjualan bisa benar-benar berfungsi. Development bisa tetap jalan dengan data dummy, tapi perlu sesi pemetaan bersama klien sebelum go-live.
- **Satuan (`unit`) tiap bahan baku** — perlu disepakati konsisten (gram vs kilogram, ml vs liter) supaya perhitungan stok tidak keliru; sebaiknya diselesaikan bersamaan dengan sesi resep di atas.

---

## 5. Relasi ke Skema KBMS Inti (Asumsi)

Karena database ini menyatu dengan KBMS pusat, dua asumsi berikut perlu dikonfirmasi terhadap skema yang sudah ada:

- Tabel `companies`/PT yang sudah dipakai KBMS inti — `outlets.company_id` mengacu ke situ.
- Tabel `users` inti KBMS yang sudah menampung login — modul POS tidak membuat tabel user baru, hanya menambah pivot `user_outlet_roles` untuk role spesifik POS (`kasir`, `spv_regional`, `admin_pusat`).

Kalau struktur `companies`/`users` inti KBMS sudah ada tapi penamaan kolomnya berbeda dari asumsi di atas, skema ini tinggal disesuaikan penamaan foreign key-nya saat development — tidak mengubah desain besarnya.

---

## 6. Referensi

- Dokumen 1 — Spesifikasi Fungsional: `Spesifikasi_Fungsional_POS_Kopi_Booth_v1.md`
- Dokumen 2 — Keputusan Arsitektur & Integrasi: `Keputusan_Arsitektur_Integrasi_POS_Kopi_Booth_v1.md`

---

## 7. Riwayat Revisi

| Versi | Tanggal | Catatan |
|---|---|---|
| v1 | 12 September 2026 | Draft awal, disusun dari Dokumen 1 & 2 |
