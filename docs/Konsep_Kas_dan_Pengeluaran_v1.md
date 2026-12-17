# Konsep Kas & Pengeluaran Outlet — v1

Status: **disetujui klien (2026-10-02)**, sudah diimplementasikan.

## Prinsip
Pengeluaran operasional kecil dibayar dari **laci kasir**, tetapi selalu tercatat, bernota, dibatasi, dan ikut dihitung dalam rekonsiliasi kas. Penjualan tetap dicatat bruto; pengeluaran muncul sebagai **beban operasional** terpisah di Laporan Keuangan.

## Rumus kas (per shift)

| | Rumus |
|---|---|
| Kas yang seharusnya ada di laci | modal awal + penjualan tunai − pengeluaran |
| Selisih | kas fisik yang dihitung − kas yang seharusnya |
| **Setoran** | kas fisik − modal awal |

Modal awal (uang kembalian) **tetap di outlet** dan tidak ikut disetor. Setoran ke pusat adalah hasil bersih penjualan tunai dikurangi pengeluaran, ditambah/dikurangi selisih.

Contoh: modal Rp300.000, penjualan tunai Rp1.200.000, pengeluaran Rp50.000
→ kas seharusnya Rp1.450.000. Kas fisik dihitung Rp1.450.000 → selisih Rp0, **setoran Rp1.150.000**.

## Aturan pengeluaran
1. **Foto nota wajib** untuk setiap pengeluaran.
2. **Kategori wajib**: es batu, gas/LPG, kebersihan, kemasan, transport/parkir, lain-lain.
3. **Batas** (dapat diubah tanpa mengubah kode, lewat `.env`):
   - maksimal **Rp100.000** per pengeluaran (`KAS_EXPENSE_LIMIT_PER_TRANSACTION`);
   - maksimal **Rp300.000** per shift (`KAS_EXPENSE_LIMIT_PER_SHIFT`).
4. Pembelian di atas batas **tidak diambil dari laci**; diajukan ke pusat.
5. Saat mengambil setoran, SPV Regional melihat daftar pengeluaran tiap shift beserta foto notanya — itulah pemeriksaannya, tanpa langkah approval tambahan.

## Dampak di aplikasi
- **Kasir**: form pengeluaran (kategori, nominal, foto wajib, sisa batas shift); layar Tutup Shift menampilkan rincian modal + tunai − pengeluaran dan setoran.
- **SPV Regional**: panel pengambilan kas menampilkan setoran, selisih, dan pengeluaran per shift; total setoran terisi otomatis dari shift terpilih.
- **Admin Pusat**: kolom "Total Setoran" pada Kas; Laporan Keuangan memuat Beban Operasional.

## Jalur pengembangan (belum dibangun)
Jika outlet bertambah besar: dana **kas kecil terpisah** (jumlah tetap per outlet, diisi ulang pusat berdasarkan nota). Struktur data saat ini sudah memadai untuk itu.
