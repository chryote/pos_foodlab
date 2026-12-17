## Efek pindai wajah + kembali otomatis setelah daftar wajah (10 Oktober 2026)
- Permintaan klien/admin: saat memindai wajah tidak ada tanda proses di kamera, dan setelah daftar wajah berhasil halaman diam di tempat.
- `FaceCapture` (dipakai Daftar Wajah, login kasir `Pos/Login`, login panel `Staff/Login`): bingkai sudut wajah + garis pindai bergerak selama proses (minimal 1,2 dtk agar tidak berkedip), status teks (Memuat kamera → Memindai wajah → Wajah terekam ✓ / Wajah tidak terdeteksi) dan bingkai berwarna (hijau/merah). Murni tampilan; deteksi face-api tidak berubah. Keyframe `face-scan-sweep` di `app.css`.
- Daftar Wajah (`EnrollFace`): setelah berhasil tampil "Wajah berhasil didaftarkan. Mengalihkan kembali..." lalu otomatis kembali setelah 1,5 dtk (tombol "Kembali" tersedia). Tujuan = asal klik: tombol di Akun Pengguna membawa `return=/admin/akun-pengguna`, di Karyawan `return=/admin/employees`; tanpa `return` = Akun Pengguna.
- Keamanan: `FaceEnrollmentController::safeReturnUrl` hanya menerima path internal `/admin...`; URL luar, `//host`, `javascript:`, backslash, `/administrator` jatuh ke default (anti open redirect).
- Diverifikasi di browser lokal (Playwright, kamera palsu): fase idle → scanning (garis pindai) → gagal bila tak ada wajah; dengan deteksi di-stub: terekam → notif → pindah ke `/admin/akun-pengguna`. Tombol Karyawan membawa `return=/admin/employees` (sempat 500 karena salah nama class, ditangkap pemeriksaan browser dan diperbaiki + dijaga tes).
- Tes: `EnrollFaceReturnTest` (5). 483 test lulus. Tanpa migrasi. Perlu `npm run build`.

## Rapikan daftar "Yang Baru": hanya fitur dan perbaikan atas laporan klien (5 Oktober 2026)
- Keluhan: beberapa entri di "Yang Baru" bukan fitur. Dihapus: `printer-kembali-pratinjau` (langkah operasional reset pengaturan perangkat; informasi yang berguna sudah di entri `pratinjau-struk`). Dipertahankan: `dialog-bayar-layar-pendek` (perbaikan atas laporan klien; chip "Perbaikan" membedakannya dari "Fitur baru").
- Aturan dipersempit (komentar kepala `config/changelog.php` + `docs/CATATAN-TEKNIS.md`): wajib untuk fitur/perubahan perilaku yang terlihat dan perbaikan atas laporan klien; TIDAK untuk perbaikan teknis internal, langkah operasional, atau hal yang sudah tercakup entri lain.
- Hanya data (`config/changelog.php`): tanpa build, tanpa migrasi.

## Dialog pembayaran muat di layar pendek + reset sekali pilihan printer (5 Oktober 2026)
- **Dialog pembayaran terpotong (laporan klien):** `PaymentDialog` setinggi ±768 px memakai `DialogContent` bawaan tanpa batas tinggi dan tanpa scroll, jadi di area pandang <±790 px (tablet landscape + bilah peramban: 1280×720, 1024×600, 960×540; laptop 1366×768 hanya ±650 px efektif) bagian atas (judul/total) dan bawah (tombol "Selesaikan Pembayaran") terpotong dan tak terjangkau. Pengukuran sebelum perbaikan: 1280×720 / 1024×600 / 960×540 terpotong; 1366×768, 1280×800, 1180×820, 1024×768, 768×1024, 600×960 muat.
- Perbaikan dua lapis: (1) **jaring pengaman semua dialog** — `DialogContent` dasar kini `max-h-[calc(100dvh-1rem)] overflow-y-auto`; (2) **dialog pembayaran disusun ulang**: isi dapat digulir, footer (Batal + Selesaikan Pembayaran) menempel di dasar (tidak ikut gulir), dipadatkan di `short:` (tinggi ≤760 px: tombol/jarak/ukuran huruf lebih kecil, nominal cepat satu baris) dan disusun **dua kolom** di `tiny:` (tinggi ≤620 px: ringkasan kiri, numpad kanan, lebar sm:max-w-2xl). Varian tinggi baru di `resources/css/app.css` (`@custom-variant short/tiny`). Urutan di layar biasa tidak berubah (kolom kiri `contents` + `order-*`).
- Diverifikasi di 10 ukuran (1366×768, 1366×650, 1280×800, 1280×720, 1180×820, 1024×768, 1024×600, 960×540, 768×1024, 600×960): dialog di dalam layar dan tombol Selesaikan terlihat di SEMUA; numpad di samping ringkasan di 1024×600 dan 960×540; ketik nominal lewat numpad → kembalian benar → selesai; mode Kupon di 960×540 muat.
- **Printer masih Bluetooth di perangkat klien (laporan klien):** bawaan server sudah `preview`, tetapi `PrinterSettings.update()` menyimpan SELURUH pengaturan (termasuk mode bawaan saat itu = Bluetooth) ke `localStorage` pada setiap ketukan (mis. memilih lebar kertas, atau memilih Bluetooth yang dulu berlabel "disarankan"), sehingga di perangkat itu Bluetooth menjadi "pilihan kasir" permanen dan bawaan baru diabaikan. Service worker BUKAN penyebab (halaman network-first; aset di-hash).
- Perbaikan: `SETTINGS_VERSION = 2` di `printer.js`; pengaturan tersimpan kini memuat `v`. Pilihan tanpa `v` = 2 diabaikan (mode kembali ke bawaan server), lebar kertas tetap dihormati; `savePrinterSettings` menulis `v`. Hasilnya SEMUA perangkat kembali ke Pratinjau SEKALI; pilihan yang dibuat sesudahnya (v:2) dihormati dan bertahan. Naikkan angka ini lagi bila perlu mereset semua perangkat lagi.
- Diverifikasi: pilihan lama Bluetooth/USB/browser (tanpa versi) → Pratinjau + Transaksi Baru aktif; lebar 80 mm tetap; v:2 Bluetooth dihormati (Cetak Struk, Transaksi Baru terkunci); ketukan di Pengaturan menyimpan `{"mode":"preview","width":80,"v":2}`; pilihan Bluetooth sengaja bertahan setelah muat ulang.
- Entri Yang Baru: `printer-kembali-pratinjau` (dengan sorot menu Lainnya) dan `dialog-bayar-layar-pendek`. Tanpa migrasi. 478 test lulus.

## Pratinjau struk di layar saat printer belum terhubung (5 Oktober 2026)
- Masalah: pilihan awal printer adalah Bluetooth bila peramban mendukung (Chrome/Edge), jadi di perangkat klien tanpa printer "Cetak Struk" membuka pemilih Bluetooth kosong lalu galat; satu-satunya jalan keluar "Printer bermasalah — lanjut tanpa struk" (tercatat di log), dan "Transaksi Baru" terkunci sampai struk dicetak/dilewati.
- Mode baru `preview` di `resources/js/lib/printer.js` (+ `PRINTER_MODES`, `loadPrinterSettings(defaultMode)`, `printerSupport`, `pairedPrinterName`; `printReceipt` mode ini tidak mencetak). Pilihan awal perangkat yang belum memilih = `config('pos.printer_default')` (env `POS_PRINTER_DEFAULT`, bawaan `preview`; nilai tak dikenal → `preview`), dikirim sebagai prop `printerDefault` dari `OrderController@index`. Perangkat yang sudah memilih mode sendiri (localStorage `pos.printer`) tidak berubah.
- `ReceiptDialog` (Transaksi): di mode pratinjau tombol "Lihat Struk" membuka `StrukPaper` (baris SAMA dengan hasil cetak lewat `receiptLines`: 32 kolom/58 mm, 48 kolom/80 mm, huruf lebar tetap) dan **"Transaksi Baru" langsung aktif** (tanpa kunci "cetak dulu", tanpa blok galat, tanpa log print-skip). Mode printer asli (Bluetooth/USB/dialog) tidak berubah: kunci + galat + lanjut-tanpa-struk tetap.
- Pengaturan Printer: opsi "Pratinjau di layar (tanpa printer)"; "Uji Cetak" di mode ini menjadi "Lihat Contoh Struk" (`sampleReceipt`). Penanda sorot `menu-lainnya` di tombol ⋯.
- **Go-live:** saat printer asli ada, set `POS_PRINTER_DEFAULT=bluetooth` (atau `usb`) di `.env`. PERHATIAN: Web Bluetooth hanya mendukung printer **BLE**; banyak printer 58 mm murah memakai Bluetooth Classic (SPP) dan TIDAK bisa dari peramban → pilih printer BLE, atau USB OTG (mode USB), atau aplikasi perantara (mis. RawBT). Model printer klien belum ditentukan (dibahas saat bertemu klien).
- Diverifikasi di browser (lokal): perangkat baru → pratinjau + Transaksi Baru aktif; isi struk (outlet, invoice, kasir, antrian, item, total, tunai, kembalian); 80 mm lebih lebar dari 58 mm; Pengaturan Printer + contoh struk; mode Bluetooth tetap mengunci "Transaksi Baru" dan menampilkan "Cetak Struk"; 0 permintaan print-skip di pratinjau; 3 ukuran layar (kertas dan dialog tidak keluar layar); "Tunjukkan" menyorot menu Lainnya.
- Tes: `PratinjauStrukTest` (3). 478 test lulus. Tanpa migrasi.

## Perintah `data:kosongkan-transaksi`: kosongkan transaksi, pertahankan master & stok (5 Oktober 2026)
- Permintaan klien: kosongkan SEMUA data transaksi (POS dan semua modul) di server demo; master data dan stok tetap. Perintah baru `App\Console\Commands\KosongkanTransaksi`: **dry-run secara default** (tabel + jumlah baris yang akan dihapus/dipertahankan), `--force` menjalankan, selalu backup (mysqldump) dulu.
- **Dikosongkan (36 tabel):** order/pembayaran/pembatalan/kupon, shift + checklist, closing stock, pengeluaran, setoran kas, cuaca, PO, batch, packing (+ alokasi lot), pengiriman + kendala, invoice penerimaan, tagihan selisih, retur, **riwayat mutasi stok** (`stock_movements`, `warehouse_stock_movements`), absensi, periode/slip/komponen gaji, tanda baca tugas, log aktivitas; foto dokumen (`qc`, `shipments`, `expenses`, `returns`, `receiving`; folder `masukan` klien TIDAK disentuh).
- **Dipertahankan:** outlet, PT, akun & peran, karyawan, perangkat, menu/resep/Master Item, target produksi & stok minimum, kredensial harian, masukan klien, **saldo stok & lot** (`ingredient_stocks`, `warehouse_stocks`, `outlet_stock_lots`, `warehouse_stock_lots`). Alasan: saldo dibaca langsung oleh kasir/produksi (bukan dihitung dari mutasi) dan lot konsisten dengan saldo; tautan lot ke invoice/batch yang dihapus dikosongkan (null) karena `TRUNCATE` tidak memicu FK `SET NULL`.
- `--naikkan-stok-ke-par`: bahan outlet di bawah minimum dinaikkan ke par lewat `OutletLotService::increase` (lot `STOK-AWAL`, sumber `stok_awal`, kedaluwarsa dari `shelf_life_days`) agar PO otomatis tidak langsung banjir. `--termasuk-stok`: ikut kosongkan saldo + lot (untuk **go-live**, membuang data dummy). Di `production` ditolak kecuali `--izinkan-production` + ketik `KOSONGKAN`.
- Di dalam transaksi (tes) memakai `DELETE` karena `TRUNCATE` melakukan commit implisit di MySQL; di luar transaksi memakai `TRUNCATE` (id mulai dari awal).
- Diuji pada SALINAN lokal (`erpkopibooth_kosong`, data nyata): 36 tabel kosong, master/stok utuh (saldo = jumlah lot untuk bahan berkedaluwarsa), **118 relasi tanpa data yatim**, `stk:check-auto-order` tidak membuat PO, semua halaman panel 6 peran terbuka di data kosong, kasir: pesanan pertama `INV-…-0001`/`#001`, lencana antrian 1.
- **Konsekuensi untuk cara kerja:** setelah server dikosongkan, server menjadi tempat klien bekerja → TIDAK BOLEH lagi di-reset dengan impor dump lama (akan mengembalikan data dummy dan menghapus data klien). Uji di server hanya baca, atau dengan data yang dibuat sendiri lalu dihapus satu per satu.
- Tes: `KosongkanTransaksiTest` (6: dry-run, force + master/stok utuh + tanpa yatim, foto, naikkan ke par, termasuk-stok, penjaga production). 475 test lulus.

## Tombol "Tunjukkan" di daftar Yang Baru: sorotan letak perubahan (5 Oktober 2026)
- Entri `config/changelog.php` boleh punya `sorot` (`halaman` = nama rute, `target`, `catatan`). Panel menampilkan tombol "Tunjukkan"; ketuk → panel menutup, halaman tujuan dibuka bila belum di sana, lalu elemen ber-atribut `data-sorot="<target>"` disorot: latar digelapkan dengan lubang di elemen (box-shadow 9999px), cincin putih berdenyut, gelembung penjelasan (di bawah elemen, atau di atas bila ruang sempit) + tombol "Mengerti"; ketuk di mana saja / Esc menutup. Elemen tidak ada/tersembunyi → gelembung di tengah dengan pesan "Bagian ini belum tampil di layar sekarang" + catatan (tidak gagal diam-diam).
- Perpindahan lewat `?sorot=<target>`; `ChangelogFab` di halaman tujuan membaca lalu membuang parameter dari URL (`history.replaceState`). Halaman Transaksi mengisi `window.__posCartCount`: pindah halaman saat keranjang terisi meminta konfirmasi ("Tetap di sini" / "Pindah dan tunjukkan"); entri yang targetnya di halaman yang sama tidak pernah berpindah (keranjang aman).
- Komponen baru `SorotOverlay.jsx` (portal, z-70, posisi dihitung ulang saat resize/scroll); penanda dipasang: `tombol-antrian` (Transaksi, tombol Antrian — SENGAJA tombolnya, bukan angka di dalamnya yang hilang saat 0) dan `tombol-yang-baru` (FAB).
- **Aturan kerja:** entri yang punya tempat fisik di layar WAJIB menyertakan `sorot` + penanda `data-sorot` di kode. `ChangelogTest` memeriksa rute `sorot.halaman` ada dan penanda ada di `resources/js`.
- Diverifikasi di browser (lokal): 1366×768, 1024×768, 768×1024 (cincin tepat di elemen, gelembung tidak keluar layar), dari halaman lain, konfirmasi keranjang, fallback elemen tidak ada.
- Tes: `ChangelogTest` 7 (+2). Tanpa migrasi.

## Tombol "Yang Baru" di layar kasir: daftar perubahan untuk klien (5 Oktober 2026)
- Tombol bulat "Yang Baru" di kiri bawah halaman kerja kasir (Transaksi, Antrian, Dashboard Kasir, Closing Stock [dinaikkan di atas bilah simpan], Cuaca, Tutup Shift; TIDAK di Login, TV, pendaftaran wajah) membuka panel daftar perubahan, terbaru di atas, dikelompokkan per tanggal, dengan chip "Baru" untuk entri 7 hari terakhir dan jenis (Fitur baru / Perbaikan / Perubahan). Tanpa angka belum dibaca dan tanpa penyimpanan apa pun (keputusan user: tidak perlu riwayat baca; tidak ada migrasi database).
- Data: `config/changelog.php` (kunci unik, `tanggal`, `modul` [saat ini hanya `pos`, siap diperluas ke panel], `jenis`, `judul`, `isi`), dibaca `App\Support\Changelog::for('pos')`, dikirim lewat prop bersama `changelog` (hanya rute `pos.*`, `HandleInertiaRequests`). Komponen: `resources/js/components/Pos/ChangelogFab.jsx` (`lifted` untuk halaman ber-bilah aksi melekat). Ruang bawah ditambah di grid menu Transaksi (`pb-20`) dan Dashboard Kasir (`pb-24`) agar konten terakhir tidak tertutup tombol.
- **Aturan kerja baru:** setiap perubahan yang terlihat pengguna wajib menambah entri di `config/changelog.php` (bahasa sederhana, tanpa istilah teknis) selain entri teknis di berkas ini.
- Diverifikasi di browser (lokal) pada 6 halaman × 3 ukuran (1366×768, 1024×768, 768×1024): tombol tidak menutup tombol/kolom permanen.
- Tes: `ChangelogTest` (5). 467 test lulus.

## Lencana jumlah antrian di tombol Antrian (5 Oktober 2026)
- Tombol Antrian di layar Transaksi POS kini punya lencana bulat biru di pojok kanan atas berisi jumlah pesanan yang masih dibuat. Yang dihitung HANYA status `diproses` (hari ini, outlet itu; cakupan sama dengan halaman Antrian): `siap`, `diambil`, dan `dibatalkan` tidak dihitung, pesanan yang sedang diajukan pembatalan tetap dihitung. Disembunyikan saat 0, "99+" untuk angka besar. Lencana pembatalan (kuning/hijau/abu) tidak berubah.
- Backend: `Order::activeQueueCount($outletId)`, prop lazy `queueCount` di `OrderController@index`. Frontend: `Transaksi.jsx`; ikut polling 10 detik yang sudah ada (`only: ['cancelBadge', 'queueCount']`), jadi pesanan dari perangkat lain di outlet yang sama muncul paling lama 10 detik kemudian.
- Diverifikasi di browser (lokal): tersembunyi → 1 → 2 → turun saat ditandai siap → tersembunyi di 0; header tetap satu baris di 1024 px.
- Tes: `BadgeAntrianTest` (4). 462 test lulus.

## Foto privat: tautan `/foto?p=…&signature=…` agar lolos CDN Hostinger (5 Oktober 2026)
- Masalah (ditemukan saat uji di server Hostinger): CDN `hcdn` membuang query string untuk URL berekstensi gambar, sehingga tautan bawaan `/storage/qc/x.jpg?expires=…&signature=…` sampai ke Laravel tanpa tanda tangan → 403 dan semua foto privat (QC, kasir, setoran, masukan) tidak tampil. URL `.pdf`/tanpa ekstensi tidak terpengaruh.
- Perbaikan di SATU titik: `App\Support\PrivateFileUrl::install()` (dipanggil di `AppServiceProvider::boot`) memasang `buildTemporaryUrlsUsing` pada disk privat → semua `temporaryUrl` (Filament `ImageEntry`, `QcPhotos::url`, `ImageThumb`) memakai rute `foto` (`/foto?p=qc/x.jpg&expires=…&signature=…`, middleware `signed`, `PrivateFileController`). Path tanpa ekstensi gambar. Aturan keamanan sama (tanda tangan, kedaluwarsa 20 menit); `..`/file tak ada = 404.
- Di server: setelah mengunggah berkas, WAJIB `php artisan route:cache` (rute baru).
- Tes: `PrivateFileUrlTest` (5). 458 test lulus.

## Header kasir tahap 2: inisial outlet, Tutup Shift keluar, modal pindah ke Dashboard (4 Oktober 2026)
- Kiri header: lencana inisial outlet (mis. Caturtunggal = CT; aturan di `App\Support\OutletInitials`: satu kata = huruf pertama + konsonan pertama setelah vokal pertama, banyak kata = huruf pertama dua kata; keenam outlet saat ini unik) dan nama kasir sebagai lencana biru muda. Informasi modal dihapus dari header.
- Tutup Shift keluar dari menu "Lainnya" menjadi tombol merah (rose) di kanan Closing Stock. "Lainnya" kini tombol ikon saja (isi: Pengaturan Printer, Keluar). Di bawah 1280 px ikon Closing Stock/Tutup Shift disembunyikan agar header tetap satu baris di 1024 px.
- Dashboard Kasir: kartu ringkasan shift berjalan (jam mulai, modal awal, jumlah transaksi + jumlah kupon, total penjualan; pesanan batal tidak dihitung, kupon bukan penjualan) lewat prop `shiftInfo` (`ComputesShiftSummary`).
- Tes: `HeaderKasirTest` (3). 453 test lulus.

## Header kasir: hari-tanggal-jam, Closing Stock, tombol Login SPV dihapus (4 Oktober 2026)
- Di sebelah tombol Normal/Hujan kini ada blok hari, tanggal, dan jam berdetik (WIB), format sama dengan dasbor admin dan disinkronkan ke waktu SERVER (prop `serverNow`), bukan jam tablet. Komponen `HeaderClock.jsx`.
- Tombol "Login SPV" (overlay `SpvOverlay.jsx`) dihapus dari layar kasir; berkasnya dihapus. SPV masuk lewat halaman login (kredensial pribadi dikenali otomatis, lalu langsung ke dasbor SPV yang memuat persetujuan pembatalan/PO/retur dan ambil kas). Teks petunjuk di Antrian diganti: SPV login dari perangkat lain.
- Closing Stock naik menjadi tombol header berwarna amber (dihapus dari menu "Lainnya").
- Header tetap satu baris dari lebar 1024 px: di bawah 1280 px label "Dashboard Kasir" jadi "Dashboard", ikon Antrian/Dashboard disembunyikan, tanggal diringkas. Di bawah ~900 px (tablet tegak) tombol boleh turun ke baris kedua.
- Tes: `MenuResepTest` memeriksa prop `serverNow`. 450 test lulus.

## Layar TV antrian: tampilan baru + nama menu (4 Oktober 2026)
- Tema "bar espresso" (cokelat sangrai, krim, karamel, hijau segar): kepala dengan identitas Kopi Booth + jam dan tanggal, kolom "Sedang dibuat" (kartu gelap, bar durasi tunggu) dan "Siap diambil" (kartu krim bergaris hijau, lebih dominan), keterangan di bawah layar.
- Ringkasan menu pesanan (mis. "2x Kopi Susu Gula Aren, 1x Caramel Latte") ditampilkan di tiap kartu; harga, invoice, dan data kasir tidak ditampilkan.
- Kepadatan otomatis agar selalu muat satu layar tanpa menggulir: <= 3 pesanan kartu besar, 4-6 sedang (2 kolom), lebih banyak rapat (maks 10 per kolom + "+N pesanan lagi").

## Layar TV antrian (4 Oktober 2026)
- Perbaikan: `/pos/tv-board` tanpa `?outlet=` kini TIDAK lagi menampilkan outlet pertama; outlet diambil dari `?outlet=ID`, lalu cookie perangkat kasir, dan bila tidak ada keduanya tampil halaman pilih outlet. Tombol "Tampilan Layar TV" di Antrian kini membawa id outlet.
- Antrian TV diperbarui tiap 4 detik (sebelumnya 7), durasi tunggu dan jam bergerak tiap detik, nomor yang baru siap berkedip hijau 10 detik, peringatan "Koneksi terputus" bila tidak ada pembaruan 20 detik, 2 kolom bila banyak pesanan (maks 12 per kolom + "+N pesanan lagi"). Tes: 450.

## Dashboard kasir lebar, Stok Outlet, Belanja Bahan (4 Oktober 2026)
- Dashboard Kasir memakai lebar layar penuh (dua kolom per tab); Closing Stock dua kolom di layar lebar.
- Tab "Stock Kecil" diganti "Stok Outlet": daftar semua bahan outlet dengan status aman/menipis/habis.
- "Belanja bahan" di Pengeluaran: satu nota untuk banyak bahan (total nota), foto nota + foto barang wajib, stok bertambah otomatis dan tertaut ke pengeluaran; harga per unit janggal ditandai "Perlu ditinjau". Foto pengeluaran kini privat.
- Menu Admin/Manajer/SPV Regional "Pengeluaran Outlet" (foto nota, foto barang, bahan dibeli). Perbaikan: Dashboard Kasir 500 untuk bahan tanpa batas minimum. Tes: 447.

## Kasir: Closing Stock & Penerimaan Barang dikelompokkan (4 Oktober 2026)
- Bahan dikelompokkan per jenis (Kopi & premix, Susu & krimer, Gula & sirup, Cokelat/teh/matcha, Topping, Air & es, Cup/tutup/sedotan, Kantong & tisu) dari awalan kode master item (`App\Support\IngredientGroups`); kode di luar daftar masuk "Lainnya".
- Closing Stock: penghitung "12/35 bahan terisi" + bar progres dan pencarian yang menempel di atas, filter "Belum diisi", penghitung per kelompok, bar simpan menempel di bawah; hasil yang sudah disimpan juga dikelompokkan.
- Penerimaan Barang: kelompok per jenis, pencarian bahan, dan penghitung bahan terisi (mode input manual).

## Kasir: Sentuh & Hierarki (4 Oktober 2026)
- Semua tombol dan kolom isian kasir kini 44-48 px (sebelumnya 32 px), termasuk pilihan native, tombol keranjang, dan tombol tutup dialog; teks kecil 12 px dinaikkan ke 13 px.
- Header kasir dirapikan: Hujan, Antrian (lencana), Dashboard Kasir, Login SPV di depan; Closing Stock, Tutup Shift, Pengaturan Printer, dan Keluar (merah, terpisah) masuk menu "Lainnya".
- Dialog pembayaran: total dan kembalian besar, tombol Selesaikan Pembayaran besar. Keranjang menampilkan subtotal per baris dan menyorot baris yang baru bertambah (menggantikan toast tiap ketukan). Lencana "Stok habis" tidak lagi ikut pudar.
- Antrian dua kolom (Diproses | Siap) dengan kartu lebih besar dan durasi tunggu merah setelah 10 menit; layar TV dengan nomor sangat besar dan durasi tunggu.

## Kasir: kartu menu seragam (4 Oktober 2026)
- Kartu menu kini berukuran sama (tinggi 112 px; 4 kolom di tablet 1024, 5 di layar 1280, 2 di potret), nama maksimal 2 baris, harga rata di bawah; jarak tab dan kartu disamakan. Stok demo: Sirup karamel, Perisa kelapa, NESCAFÉ Latte Premix dikosongkan dan Sirup hazelnut disisakan 3 porsi di 6 outlet.

## Kasir: kartu menu lebih ringkas (4 Oktober 2026)
- Kartu menu lebih kecil dan otomatis menyesuaikan lebar layar (5 kolom di layar 1280, 4 kolom di tablet 1024, sebelumnya 3 kolom); header kasir turun ke baris kedua di layar sempit alih-alih menumpuk.

## Menu & Resep, pengaman stok kasir (4 Oktober 2026)
- 20 menu awal dari master item (11 baru, 35 dari 42 bahan terpakai); harga disesuaikan agar margin >= 45% (Kopi Susu Gula Aren sebelumnya rugi).
- Layar Admin "Menu & Resep" (menu, harga, resep, biaya bahan, margin) di grup Master Data.
- Kasir: menu yang bahannya tidak cukup ditandai "Stok habis" dan tidak bisa dijual (mode blokir; `POS_OUT_OF_STOCK_MODE=warn` untuk hanya memberi peringatan); server menolak pesanan yang melebihi stok. Tes: 439.

## Ringkasan Modul: password kasir tidak lagi basi (4 Oktober 2026)
- Password kredensial harian kasir yang tampil di Ringkasan Modul disalin ke cache sehari penuh, sedangkan perintah `pos:generate-daily-credential` merotasinya di basis data: bisa terjadi password yang tampil sudah tidak berlaku. Kini waktu pembuatannya dibandingkan dengan basis data; bila berubah, halaman menampilkan kredensial yang baru.

## Kasir POS: pesan cuaca, kartu pilih kasir, akun uji (4 Oktober 2026)
- Cuaca: pesan "Tetap semangat!" saja; bisa ditutup dengan ketukan di mana saja, tombol Tutup, atau otomatis setelah 4 detik; hujan tercatat langsung.
- Login POS: kartu "Pilih Kasir" lebih lebar, 2-3 kolom dengan tinggi sama (tidak lagi gepeng dan tidak seragam).
- Akun uji "Tes Kasir" dipensiunkan (redundan: semua kasir Wilayah 2 = `w2.*` tanpa wajah).

## Kasir POS: kupon, scan invoice, struk, antrian (4 Oktober 2026)
- Kupon pembayaran (kode sekali pakai, semua produk) + menu Admin "Kupon"; kupon tidak masuk kas/pendapatan.
- Scan Invoice sungguhan (QR Surat Jalan lewat kamera) menggantikan tombol simulasi; cetak struk sungguhan (Bluetooth, USB, atau dialog cetak) dengan pengaturan printer per perangkat.
- Antrian: popup konfirmasi, lencana dan banner keputusan pembatalan; aksi antrian dikunci ke outlet perangkat. Tutup shift diblokir bila ada pembatalan menunggu.
- Kas SPV dibandingkan dengan sistem (catatan wajib bila beda); kerugian stok closing stock bernilai rupiah dan jadi peringatan Pusat/SPV. Tes: 428.

## Dasbor Manajer & Owner (4 Oktober 2026)
- Dasbor: daftar "Perlu perhatian" (antrean tertahan + peringatan, menaut ke laporan), strip "Keuangan bulan ini", aksi cepat baru. Laporan Keuangan: pembanding bulan lalu. Panduan Manajer/Owner diperbarui.
- Perbaikan performa: HPP laporan keuangan dihitung dengan satu query agregat (3,7 dtk -> 0,27 dtk per bulan, angka sama). Tes: 416.

## Konsolidasi, satu SPV per outlet, komponen gaji (4 Oktober 2026)
- Laporan Keuangan: PT Produksi mencatat pendapatan/HPP dari pengiriman ke outlet; konsolidasi mengeliminasi penjualan internal.
- Akun Pengguna: satu outlet hanya boleh punya satu SPV Regional aktif.
- Penggajian: tambahan/potongan per slip (draft saja), tampil di slip PDF dan laporan keuangan. Tes: 409.

## Admin Pusat lanjutan (4 Oktober 2026)
- Laporan Keuangan: gaji PT Holding ikut konsolidasi, label "gaji belum final", kas terkonfirmasi memakai jumlah diterima.
- Akun Pengguna: SPV Regional wajib punya peran panel + outlet; dasbor memperingatkan outlet tanpa SPV Regional.
- Masukan: tangkapan layar privat, "Masukan Saya" untuk semua pengguna, urutan prioritas, filter bawaan baru & diproses.
- Penggajian: status "Dibayar" (tombol Tandai dibayar, terkunci, tercatat). Tes: 405.

## Admin Pusat: audit (4 Oktober 2026)
- Setoran Kas: konfirmasi lunas dengan jumlah diterima, selisih, catatan wajib bila berbeda, foto bukti setor opsional (privat); detail memuat rincian shift; menu "Setoran Kas" dengan lencana.
- Dasbor Admin: daftar "Perlu diputuskan sekarang". Penggajian dan Setoran Kas diurut prioritas + filter "Perlu tindakan"; aksi tabel di kiri.
- Laporan Region terbuka untuk Admin/manajemen dengan filter wilayah. "Bahan Mentah (Segera)" disembunyikan dari menu; Master Item masuk grup "Master Data". Tes: 399.

## Ringkasan Modul: latar halus (4 Oktober 2026)
- Latar diberi cahaya lembut di bagian atas dan pola titik tipis yang memudar ke bawah (Tailwind, tanpa gambar); header sedikit tembus pandang; bayangan kartu lebih halus; footer menempel di dasar layar. Bagian pembuka (judul + petunjuk) dihapus dan lebar diperluas hingga 4 kolom kartu per baris.

## Ringkasan Modul: desain ulang dengan Tailwind (4 Oktober 2026)
- Tampilan sederhana, bersih, dan premium memakai kelas Tailwind (palet netral): header putih tipis dengan label "Masa review", judul besar + petunjuk satu kalimat, tiap bagian berjudul dengan label kebijakan wajah (hijau = verifikasi wajah, ambar = mode demo), kartu putih berbingkai tipis yang bisa dilipat, kotak kredensial dengan tombol salin, tombol masuk gelap. Fokus keyboard terlihat; tampilan ponsel tanpa gulir samping. (Versi CSS mandiri sebelumnya diganti karena kurang cocok.)

## Ringkasan Modul: kartu bisa dilipat (4 Oktober 2026)
- Setiap kartu modul tertutup di awal (hanya ikon + nama), klik untuk membuka lengkap (fitur, kredensial, tombol masuk); boleh banyak yang terbuka, ada tombol "Buka semua" / "Tutup semua". Memakai elemen bawaan browser `<details>`, tanpa JavaScript tambahan selain tombol buka/tutup semua. Tes: 391.

## Ringkasan Modul: urutan kartu (4 Oktober 2026)
- Bagian "Holding" (Manajer Holding / Owner, lalu Admin Pusat), bagian "Perusahaan Afiliasi" (SPV Produksi, Packing, Pengiriman), lalu Wilayah 1 dan Wilayah 2. Kotak "Login langsung" dihapus. Tes: 390.

## Login terbuka masa review (4 Oktober 2026)
- Halaman login staf dan kasir bisa dibuka langsung (`/staff/login`, `/pos/login`) tanpa tautan bertoken; PT ditentukan dari akun staf dan outlet dari username kredensial harian / akun SPV, lalu cookie token dipasang/diganti — klien tidak perlu lagi bolak-balik ke Ringkasan Modul. Panel `/admin` tanpa login langsung ke halaman login.
- Hanya aktif bila `REVIEW_OPEN_LOGIN=true` dan bukan production; halaman POS lain tetap 404 tanpa token. Perbaikan terkait: `spv1` kini wajib wajah juga di login kasir (sebelumnya semua SPV Regional dilewatkan bila bypass demo menyala). Tes: 379 -> 389.

## Outlet demo: 6 outlet dalam 2 wilayah (4 Oktober 2026)
- Tiga outlet lama diganti nama menjadi **Kotabaru, Terban, Demangan** (Kec. Gondokusuman = Wilayah 1, aturan sebenarnya: wajib wajah) dan ditambah **Caturtunggal, Condongcatur, Maguwoharjo** (Kec. Depok, Sleman = Wilayah 2, mode demo tanpa wajah dengan SPV `tes.spv` dan kasir `tes.kasir` / `w2.*`). SPV Regional tiap wilayah hanya melihat outlet wilayahnya.
- Halaman Ringkasan Modul dibagi per wilayah; username kredensial harian kasir memakai nama outlet (`kotabaru-1004`).
- Perbaikan: `dummy:rebuild` sempat gagal di tengah jalan karena penolakan PO/retur kini wajib beralasan; seeder disesuaikan. Tes: 374 -> 379.

## SPV Regional: audit & perbaikan (4 Oktober 2026)
- **Bug diperbaiki**: PO otomatis yang ditolak SPV muncul lagi dalam 15 menit; kini item+outlet itu ditahan 3 hari (`config/ordering.php`).
- **Alasan keputusan wajib**: tolak PO, tolak retur, dan ubah jumlah PO (tersimpan di `decision_note`, terlihat outlet/Pusat); PO dengan semua jumlah 0 ditolak.
- **Konteks keputusan**: modal Setujui menampilkan stok outlet, minimum, par, dan nilai tiap bahan + total; kartu approval di kasir ikut menampilkan; kasir melihat keputusan order bahan terakhir beserta alasan.
- **Antrean & dasbor**: urut prioritas, filter cepat, aksi di kiri, lencana menu, daftar kerja "Perlu diputuskan sekarang", kartu bisa diklik, hitungan pembatalan/setoran yang menunggu (info).
- **Laporan Region** baru. Akun uji `tes.spv` melewati wajah di overlay SPV (review saja). Tes: 365 -> 374.

## Pengiriman: audit & perbaikan (4 Oktober 2026)
- **Mulai Pengiriman banyak paket** sekaligus (satu ekspedisi), ekspedisi dari daftar + no. resi, kardus dicocokkan fisik; kotak "Siap diambil dari Packing" di halaman Pengiriman.
- **Tolak Paket** saat serah terima (kembali ke antrean QC Packing dengan alasan), **Lapor Kendala** (rusak/hilang/tertunda/ditolak outlet, foto) dan **Konfirmasi Tiba** dengan catatan + foto + pelaku.
- **Kasir outlet boleh menerima barang walau pengiriman masih "Dalam Perjalanan"** (otomatis ditandai tiba) — tidak lagi terkunci menunggu SPV.
- **Surat Jalan** PDF (Cetak/Unduh), **Laporan Pengiriman**, dasbor dengan daftar kerja dan kartu yang bisa diklik, tabel dengan aksi di kiri, urutan prioritas, filter cepat, tanda lewat batas 48 jam; bukti Admin memuat resi, kardus, kendala, dan bukti tiba. Tes: 355 → 365.

# Changelog — CBMS Coffee Booth Management System (sebelumnya bernama kerja "KBMS")

Semua perubahan signifikan per fase dicatat di sini.

## Packing: audit akhir (4 Oktober 2026)
- **Cetak vs Unduh untuk semua dokumen PDF**: tombol "Cetak" membuka PDF di tab baru (siap print), tombol "Unduh" menyimpan file. Berlaku untuk Daftar Ambil, Label Paket, Packing List, BA, SPP, Label Lot, invoice, nota retur, slip gaji, laporan keuangan & produksi. Rute cetak bertanda tangan + cek hak akses.
- **Jumlah kardus** dicatat saat QC lolos (default jumlah dus di label, tampil di Packing List, detail, dan bukti Admin). **Tambah Bukti** (foto/catatan koreksi, hanya menambah) untuk paket lolos QC yang belum diambil. **Tarik ke QC** kini menyimpan foto & keputusan lama sebagai riwayat (tidak lagi tertimpa). Tes: 351.
- Foto bukti QC disimpan **privat** (tautan sementara bertanda tangan) dan **dikompres** (maks. 1600px).
- Admin Pusat melihat bukti Packing & Pengiriman (foto QC, daftar periksa, catatan serah terima, ekspedisi) di detail invoice dan modal Validasi; SPV Produksi melihat foto & catatan QC gagal di detail batch.
- Aksi **Tarik ke QC** untuk paket lolos QC yang belum diambil Pengiriman.
- SPV Packing / Pengiriman melihat tagihan selisih yang dibebankan ke PT-nya (hanya baca) + lonceng.
- Daftar Packing jauh lebih ringan (N+1 dibereskan). Tes: 336 → 347.
- Filter cepat "Menunggu diambil" / "Sudah diambil Pengiriman" + info diambil kapan & oleh siapa (tabel dan detail).
- **Perbaikan kartu dasbor**: angka di dasbor tidak menyegar otomatis (9 widget tidak punya polling); kini menyegar sendiri tanpa reload.

## Packing: bukti QC, daftar ambil, label paket, laporan, pencarian (4 Oktober 2026)
- **Bukti QC wajib**: QC lolos = semua poin daftar periksa (`config/qc.php`, 4 poin) + foto paket; QC gagal = alasan + foto; maks 3 foto. Bukti tampil di detail paket, Packing List (centang + foto), dan BA Pemusnahan; dasar Pusat menetapkan penanggung selisih penerimaan.
- **Catatan serah terima** (opsional, saat QC lolos) terlihat oleh PT Pengiriman (detail, kolom tabel, pilihan "Mulai Pengiriman") bersama foto paket saat QC.
- **Daftar ambil** (Cetak, paket menunggu): lot FEFO yang harus diambil fisik + pratinjau "(rencana ambil)" di detail. **Label paket** kotak luar: satu per dus, QR, outlet tujuan, catatan serah terima.
- **Laporan Packing** (spv_packing + manajemen): paket dikemas per hari, QC gagal per alasan, kemas kurang per alasan, kemas ulang, dimusnahkan, PO susulan, kecepatan kerja, antrean lewat batas; unduh Excel.
- **Pencarian header** untuk Packing, Pengiriman, Retur, dan Tagihan Selisih.
- Tes: 321 → 336 (`PackingBuktiTest`); diuji di browser (QC ditolak tanpa bukti, daftar ambil & label terunduh, pencarian, laporan, Pengiriman melihat catatan).

## Packing: paket otomatis, antrean prioritas, tampilan tablet (4 Oktober 2026)
- **Paket dibuat otomatis** saat batch selesai (pesanan / dipenuhi dari stok); tombol "Mulai Packing" dihapus. Pengemas dicatat saat hasil kemas disimpan (`packed_by` kini boleh kosong). Data lama: batch selesai tanpa paket dibuatkan paket menunggu.
- **Antrean diurutkan menurut prioritas** (QC gagal → menunggu QC → menunggu dikemas, terlama dulu) dengan lama menunggu & penanda lewat batas; filter "Perlu tindakan saya"; filter tidak menempel antar kunjungan; pencarian mencakup no. batch, PO, dan nama outlet.
- **Dasbor**: daftar "Perlu dikerjakan sekarang", kartu angka bisa diklik ke daftar terfilter, lencana jumlah di menu.
- **Tablet**: aksi Lihat/Cetak jadi ikon, Status dan lama menunggu di kolom pertama, outlet & PO jadi keterangan di bawah No. Batch.
- **Label status paket seragam** (`PackingStatus`): "Dikemas, menunggu QC", "Diserahkan ke Pengiriman", dst.
- **Detail paket**: tabel "Isi paket" tunggal (dipesan / hasil batch / dikemas / kedaluwarsa / lot terpakai, angka berformat + satuan), "Dikemas Oleh" kosong sampai dikemas, lini masa PO ringkas satu baris per tahap.
- **Bug**: alasan kemas kurang / QC gagal / hasil di bawah rencana tampil sebagai kode mentah di lini masa — kini label.
- Tes: 308 → 321.

## Tagihan selisih & kelebihan langsung diterima (3 Oktober 2026)
- **Kelebihan** barang kini langsung diterima (stok naik penuh, invoice sah otomatis bila tak ada yang kurang); alasan + foto tetap wajib dan kelebihan hanya dicatat sebagai pemberitahuan (Ringkasan Rantai Pasok, Laporan Produksi, kolom Selisih). Aturan awal "kelebihan ditahan" dihapus.
- **Tagihan selisih** (baru): nilai kekurangan (jumlah kurang × harga serah) DITAGIHKAN ke PT penanggung yang ditetapkan Admin Pusat saat validasi — Packing / Pengiriman (status `ditagihkan`), penanggung Outlet = `ditanggung_outlet`. Menu baru "Tagihan Selisih" (Admin Pusat): daftar, filter, "Tandai Diselesaikan" (catatan bukti bayar/potongan). Lonceng Admin untuk tagihan terbuka.
- **Laporan Produksi**: tile "Tagihan selisih (kurang)" (+ belum diselesaikan) dan "Kelebihan diterima"; PDF memuat rincian per penanggung.
- Tes: 298 → 308; diuji di browser (kasir terima lebih, Admin validasi → tagihan, selesaikan tagihan, laporan).

## Alur penerimaan barang: status PO baru & persetujuan berdasarkan pengecualian (3 Oktober 2026)
- **Status PO**: `dikirim` → **`tiba`** (konfirmasi tiba Pengiriman) → **`diterima_outlet`** (kasir mengonfirmasi, perlu tinjauan Pusat) → `diterima` (divalidasi). Label seragam di semua layar (`PoStatus`); `menunggu_pickup` dihapus.
- **Penerimaan di outlet**: acuan jumlah kirim diambil dari isi paket (sebelumnya `qty_kirim` selalu disamakan dengan input kasir, jadi selisih tak pernah terdeteksi). Tanpa selisih → sah otomatis, stok langsung naik. Kurang → stok naik sesuai yang ada, kasir wajib alasan + foto, Pusat menetapkan penanggung (Packing/Pengiriman/Outlet). Lebih → langsung diterima (stok naik penuh, alasan + foto tetap wajib, hanya dicatat; keputusan akhir 2026-10-03). Manual tanpa pengiriman → menunggu Pusat. Toleransi selisih `RECEIVING_TOLERANCE` (bawaan 0).
- **Cek ulang**: Pusat bisa mengembalikan invoice ke kasir (`cek_ulang`); koreksi kasir hanya menerapkan selisih stok (`qty_posted`), sah otomatis bila kini sesuai.
- **Lini masa PO** (selesai / sedang berjalan / belum, + waktu & pelaku) di detail Packing, Pengiriman, Invoice, PO, dan Lacak PO; Ringkasan Rantai Pasok punya tahap "Tiba, menunggu konfirmasi kasir", "Diterima outlet, menunggu validasi", dan "Menunggu cek ulang kasir".
- Layar Admin: kolom Selisih, aksi Validasi (penanggung wajib bila kurang) & Minta Cek Ulang, detail dengan foto bukti; lonceng hanya untuk pengecualian. POS: tab "Penerimaan Barang" baru. Waktu QC lolos punya kolom sendiri. Invoice PDF memuat status baru & penanggung.
- Data: kolom baru (`qty_posted`, `validation`, `stock_posted_at`, foto, alasan, `qc_passed_at`), indeks unik `shipment_id`; fixture review di `dummy:rebuild`.
- Tes: 276 → 298 (`PenerimaanBarangTest`); diuji end-to-end di browser (konfirmasi tiba → kasir selisih → validasi Pusat → cek ulang → koreksi → sah otomatis).

## Perbaikan modul Packing setelah audit (3 Oktober 2026)
- **Kemas tidak bisa memotong stok dua kali** (dobel klik / halaman basi); QC, kemas ulang, dan musnahkan juga dikunci — QC lolos dari halaman basi tak lagi menimpa QC gagal. Satu batch hanya boleh punya satu paket (indeks unik).
- **Jumlah kemas divalidasi**: tidak negatif, hanya bahan hasil batch, tidak melebihi hasil batch maupun pesanan PO (dulu bisa mengemas 100 dari batch yang hanya menghasilkan 60 dan memakai stok bebas).
- **Kemas kurang dari hasil produksi** (termasuk bahan tidak dikemas): alasan wajib + PO susulan otomatis untuk selisihnya (bisa dimatikan); alasan tampil di tabel, detail, dan Packing List.
- **Antrean benar**: batch stok tak lagi dihitung "menunggu dikemas" (dasbor 10 → 3), di lonceng, maupun pilihan "Mulai Packing" (scope `awaitingPacking`).
- **Tampilan**: aksi di kiri tabel (sebelumnya di luar layar 1440 px), detail paket menampilkan "Yang harus dikemas" (dipesan / hasil batch / dikemas / kedaluwarsa), form kemas membatasi jumlah, Packing List PDF memuat kolom Dipesan + bahan tidak dikemas, `packed_by` = pengemas yang mencatat.
- Tes: 259 → 276 (`PackingPerbaikanTest`).

## Perbaikan modul Produksi setelah audit (3 Oktober 2026)
- **Produksi Stok bisa dipakai**: batch `stok` tidak lagi dianggap "dicadangkan" selamanya (dulu stok layak kemas 0 dan "Penuhi dari Stok" gagal).
- **Selesaikan batch aman dari dobel klik**: status dikunci & dicek ulang dalam transaksi; bahan di luar rencana dan jumlah negatif ditolak. Mulai produksi & batalkan juga dikunci.
- **Retur barang rusak**: batas klaim per invoice kini kumulatif (sebelumnya satu invoice bisa diretur berkali-kali penuh).
- **Koreksi stok / buang lot vs cadangan**: ditolak (perlu konfirmasi) bila membuat batch selesai-belum-dikemas tak bisa dikemas; peringatan di form, tercatat di log.
- **Lepas Batch** (baru): jalan keluar untuk batch selesai yang hasilnya hilang / PO berubah — PO kembali ke Order Masuk, sisa stok jadi stok bebas.
- **Kedaluwarsa lot koreksi**: stok tambahan bahan berkedaluwarsa wajib bertanggal (default masa simpan).
- **Biaya perkiraan 22 item** (biaya + harga serah) diisi — migrasi `2026_10_03_600001_fill_estimated_item_costs` + `ItemMasterSeeder::COST`; semua angka perkiraan dikumpulkan di `docs/Asumsi_Sementara.md`.
- **`dummy:rebuild` tidak lagi menghapus master item & resep** — koreksi di menu Master Item bertahan; data dummy dibangun ulang bersih (paket menunggu kini selalu punya stoknya).
- Tes: 234 → 259 (`ProduksiPerbaikanTest`).

## Fase 3 SPV Produksi — susulan, stok, harga, lot outlet, pantau (3 Oktober 2026)
- **3A**: lot kedaluwarsa diblokir dari packing + aksi "Buang" lot (alasan wajib, Berita Acara); qty packing dibatasi ≤ PO; produksi kurang → alasan wajib + PO susulan otomatis (`source=susulan`, `parent_po_id`); halaman "Bahan Mentah" (placeholder "Segera").
- **3B**: "Produksi Stok" (di luar pesanan, tanpa persetujuan), "Penuhi dari Stok" (stok batch selesai dicadangkan), cetak A4: SPP, Label Lot (QR), Packing List, BA Pemusnahan/Buang, Laporan Produksi, Nota Retur.
- **3C**: harga serah tingkat 1 (`ingredients.transfer_price`, default biaya+20%) di-snapshot ke PO/invoice/retur; nilai susut memakai biaya produksi; retur ganti baru Rp0; nota kredit; nilai antar-PT hanya info di laporan keuangan.
- **3D**: stok outlet per lot (`outlet_stock_lots`, item berkedaluwarsa): lot dibuat saat invoice disetujui, FEFO saat jual, Stock Kecil wajib tanggal kedaluwarsa, tab "Kedaluwarsa" di POS + buang, peringatan lonceng, Telusur Lot, closing stock dibatasi item relevan. Perintah `scm:rebuild-outlet-lots`.
- **3E**: menu "Pantau SCM" read-only (Admin Pusat/Manajer/Owner): Ringkasan Rantai Pasok, Lacak PO, Laporan Produksi, Telusur Lot, Bahan Mentah.

## Tahap 2 SPV Produksi — Retur (3 Oktober 2026)

- **Retur per bahan + foto**: tabel `return_request_items` (bahan, qty, alasan: rusak/kemasan bocor/kedaluwarsa/tidak sesuai), foto bukti hingga 3 lembar (wajib untuk barang rusak). Validasi: kelebihan stok ≤ stok outlet; barang rusak terkait invoice ≤ yang diterima di invoice. Form POS baru (`ReturForm.jsx`) dengan riwayat status retur; daftar approval SPV di POS menampilkan bahan, alasan, dan foto.
- **Stok outlet**: barang rusak dihapusbukukan saat SPV Regional menyetujui; kelebihan stok dikurangi saat PT Pengiriman menandai diambil (dibatasi stok yang ada, sekali per retur, gerakan `keluar_retur_rusak`/`keluar_retur_kelebihan`).
- **Keputusan SPV Produksi (barang rusak)**: ganti baru (PO pengganti `source=retur` langsung `disetujui_spv`, prioritas teratas di Order Masuk bertanda "Ganti retur"), kredit (dicatat susut), atau tolak klaim (alasan wajib); jumlah diakui bisa dikurangi per bahan.
- **Pemeriksaan kelebihan stok**: SPV Produksi memeriksa setelah diambil Pengiriman; yang layak masuk gudang sebagai lot `RETUR-<id>` (kedaluwarsa wajib untuk bahan kedaluwarsa, tidak boleh lewat), gerakan `retur_masuk`. Penyelesaian lama oleh Pengiriman dihapus.
- Lonceng: tugas `return_rusak` (diputuskan), `return_inspect` (diperiksa), `po_retur`; Laporan Produksi menampilkan statistik retur; tombol aksi retur dipindah ke kiri tabel agar tidak terpotong.
- `Storage::disk('public')->url()` kini relatif (`/storage/...`) karena APP_URL berbeda dari host yang dipakai (127.0.0.1:8123) membuat semua foto gagal dimuat.
- Tes: 152 → 177 (`ReturnsTest`).

## Akun uji tanpa verifikasi wajah (3 Oktober 2026)

- `php artisan review:test-accounts` membuat **tes.kasir** (kasir di semua outlet) dan **tes.spv** (SPV Regional: POS + panel), password `Demo@2026`; idempoten, `--deactivate` untuk menonaktifkan. Bypass hanya untuk username di `config/review.php` (`face_bypass_usernames`), hanya bila `REVIEW_DEMO_FACE_BYPASS=true` dan bukan production (`App\Support\ReviewBypass`). Tidak mencatat absensi palsu.
- Kasir uji login: kredensial harian outlet (`pos:generate-daily-credential`) → pilih "Tes Kasir" → checklist → buka shift.
- Form Invoice Pengiriman di POS kini hanya menampilkan bahan dari pengiriman yang dipilih (daftar 42 item terlalu panjang); input manual tetap menampilkan semua.
- Diuji menyeluruh lewat browser: SPV Regional (panel) setujui PO → Order Masuk → batch → packing → QC → kirim → tiba → kasir uji isi invoice (kedaluwarsa tampil) → Admin setujui + PDF → PO diterima.
- Tes: 147 → 152 (`ReviewBypassTest`).

## Tahap 1 SPV Produksi (3 Oktober 2026)

- **Order Masuk** (menu baru): antrean PO disetujui SPV Regional + PO produksi ulang (paling atas, tanpa approval ulang), umur & batas SLA, ringkasan kebutuhan bahan vs stok, mulai produksi per baris atau massal.
- **Batch Produksi**: hasil vs rencana PO, durasi, posisi di rantai (produksi → packing → QC → kirim → diterima), filter periode/outlet, **batalkan batch** dengan alasan (PO kembali ke Order Masuk).
- **Kedaluwarsa per lot + FEFO**: tabel `warehouse_stock_lots` (invarian: stok = jumlah sisa lot). Produksi membuat lot dengan kedaluwarsa default = masa simpan bahan (bisa diubah); pengemasan mengambil lot terdekat kedaluwarsa dulu dan mencatat lot per item; koreksi stok ikut mengubah lot. Kolom/filter/relation "Lot & Kedaluwarsa" di Stok Gudang, widget & peringatan lonceng (≤30 hari), tanggal kedaluwarsa di infolist pengiriman, PDF invoice, dan tab Invoice POS.
- **QC gagal**: alasan wajib (kemasan/jumlah/label/produk cacat/lainnya) → karantina → **kemas ulang** (maks. 2×, stok tidak dipotong lagi) atau **musnahkan** (batch dimusnahkan, PO ke Order Masuk sebagai produksi ulang).
- **Laporan Produksi**: periode bebas, KPI (batch, waktu proses, capaian vs rencana, % QC gagal, kemas ulang, dimusnahkan, dibatalkan), grafik harian, realisasi per bahan vs target, penyebab QC gagal, unduh Excel.
- Menu SPV Produksi dikelompokkan: Produksi (Order Masuk, Batch, Retur), Stok (Stok Gudang, Target & Minimum, Master Item), Laporan. Lonceng: tugas Produksi ulang terpisah, QC gagal sebagai tugas SPV Packing.
- Pesanan otomatis dibulatkan ke atas ke satuan utuh. Data dummy: batch dibatalkan, QC gagal/kemas ulang/dimusnahkan, lot hampir/sudah kedaluwarsa.
- Tes: 134 → 147 (`ProductionLotsAndQcTest`, `ProductionUiTest`).

## Master item bisnis kopi (2 Oktober 2026, sore)

Item disesuaikan dengan riset klien (`docs/produksi/master_item_stok_produksi_outlet.csv`, salinan di `database/seeders/data/master_item.csv`).

- **Skema**: `ingredients` + kode, kategori, bentuk, satuan beli + pengali konversi, isi bersih, flag batch/kedaluwarsa, masa simpan default, `outlet_purchasable`, `is_active`, `needs_confirmation`, catatan. `unit` tetap satuan STOK (resep memakai satuan yang sama; `g/ml` dibakukan ke `g`).
- **`ItemMasterSeeder`**: 42 item dari CSV, idempoten per kode; masa simpan/biaya/"boleh dibeli outlet" hanya diisi saat item baru dibuat (tidak menimpa ubahan admin). Masa simpan & biaya = ASUMSI demo.
- **Menu Master Item** (Filament, admin_pusat + spv_produksi): daftar, filter, ubah, tambah; item tidak dihapus, hanya dinonaktifkan; perubahan masuk Log Aktivitas.
- **Stock Kecil kasir** kini hanya untuk item bertanda "boleh dibeli outlet" (validasi server + daftar POS) — PT Produksi memasok semua item, outlet hanya boleh beli darurat.
- **Data dummy**: menu Roti Bakar & Pisang Goreng (kategori Snack) dihapus; 9 resep disusun ulang dengan item baru (cup 8/12/16 oz + tutup/seal/sedotan/tisu). `php artisan dummy:rebuild` mengosongkan transaksi/master item dummy lalu seed ulang 60 hari TANPA menyentuh akun, outlet, perangkat, dan face enrollment (ditolak di production).
- **Kemasan standar sementara**: 29 item yang isi kemasannya "sesuai label" diisi ukuran standar pasar (mis. susu UHT 1 karton = 12 × 1.000 ml, cup 1 sleeve = 50 pcs, sirup botol 750 ml) dan diberi catatan "asumsi standar demo"; tidak ada lagi item berstatus perlu konfirmasi. Seeder tidak menimpa isi kemasan yang sudah dikonfirmasi admin.
- 122 test (6 baru: `ItemMasterTest`).

## Sesi 2 Oktober 2026 — multi-outlet, konsep kas, dasbor per role, fitur umum panel

Rekap lengkap + keputusan + hal terbuka: `docs/Rekap_Progress_2026-10-02.md`. Ringkasan:

- **Bug diperbaiki**: `invoice_no` bentrok antar outlet; stok gudang tak pernah berkurang saat packing; status PO `dikirim` tak terpakai; POS selalu memakai outlet pertama; kas sistem tak memperhitungkan pengeluaran; zona waktu UTC (kini WIB, MySQL disamakan); login tanpa pembatasan percobaan; penjadwal kredensial hanya outlet 1; widget dasbor bocor ke semua role; error 500 daftar Akun Pengguna (peran panel + outlet sekaligus).
- **Multi-outlet**: outlet ditentukan dari device token; 3 outlet aktif; kartu kasir per outlet; dasbor konsolidasi.
- **Konsep kas** (disetujui klien): pengeluaran dari laci dengan kategori + foto nota + batas; setoran = kas fisik − modal.
- **SPV Produksi**: dasbor khusus, target produksi, Stok Gudang + riwayat + koreksi stok, Target & Stok Minimum.
- **Fitur umum panel**: sidebar ciut, jam WIB, lonceng tugas (SLA, tandai dibaca), profil/ubah password/wajib ganti password, log aktivitas, pencarian global, Akun Pengguna, ekspor Excel/CSV, PDF, dasbor analitik, aksi cepat, Beri Masukan, Panduan, batas tidak aktif 60 menit.
- **Infrastruktur**: Apache Laragon port 8123, DB test terpisah (116 test), data dummy 60 hari.

## Fix: badge role topbar tidak muncul untuk 3 role SCM baru (2026-09-23, sore, sebelum SPV Regional)

User cek header setelah login sebagai spv_produksi/spv_packing/spv_pengiriman — keterangan role (badge pill di topbar Filament) belum muncul. Root cause: `resources/views/filament/role-badge.blade.php` dibuat saat Fase 1 (cuma admin_pusat/manajer_holding/owner) dan belum sempat diupdate saat migrasi SCM pagi harinya menambahkan 3 role baru ke Filament. Fix: tambah `spv_produksi`/`spv_packing`/`spv_pengiriman` ke whitelist role & label query-nya.

**Verifikasi**: Playwright — login sungguhan sebagai ketiga role via UI, badge topbar tampil persis "SPV Produksi"/"SPV Packing"/"SPV Pengiriman". Catatan sampingan: verifikasi ini perlu domain `erpkopibooth.test` bisa diakses Playwright (yang hanya bisa navigasi ke domain asli, tidak bisa set header `Host` custom seperti curl) — ditambahkan baris `127.0.0.1 erpkopibooth.test` ke hosts file Windows (`C:\Windows\System32\drivers\etc\hosts`), dikonfirmasi user untuk dibiarkan (berguna untuk testing manual lewat browser biasa juga ke depannya, bukan cuma curl).

## Link "Kembali ke Ringkasan Modul" di halaman login (2026-09-23, malam)

User bertanya: setelah login lalu logout, bagaimana cara balik ke halaman kartu semua role (`/`)? Sebelum ini, satu-satunya cara adalah mengetik ulang alamat root manual — tidak ramah untuk klien yang sedang eksplorasi berbagai role di masa review. Ditambahkan link kecil "← Kembali ke Ringkasan Modul" (ikon panah + teks, ke route `erp.overview`):
- `Staff/Login.jsx` (2-step: kredensial/wajah) — SELALU tampil di bawah card.
- `Pos/Login.jsx` (4-step: kredensial/pilih-kasir/wajah/checklist) — HANYA tampil di step `credential`, sengaja disembunyikan di step lanjutan karena step-step itu sudah punya tombol back/restart sendiri untuk navigasi dalam alur (mis. "← Ganti kasir"), munculkan link keluar total di tengah wizard akan membingungkan.

Ditandai sebagai kemudahan KHUSUS masa review (eksplorasi lintas-role) — kalau nanti sistem live, perlu dipikir ulang apakah staf produksi sungguhan masih perlu diarahkan lihat semua role lain atau tidak.

**Verifikasi**: Playwright — link muncul dengan teks persis di kedua halaman, klik dari Staff/Login berhasil ke `/` dan render kartu modul, link correctly HILANG begitu POS login lanjut ke step "Pilih Kasir", regresi (submit form kredensial di kedua halaman) tetap normal, zero console error. `npm run build` sukses sebelumnya.

## Fix bug: step "wajah" salah muncul untuk company lain di sesi browser yang sama (2026-09-23, malam)

**Gejala** (dilaporkan user): testing login `spvproduksi`/`spvpacking`/`spvpengiriman` (yang seharusnya bypass wajah lewat `REVIEW_DEMO_FACE_BYPASS`) malah diminta verifikasi wajah.

**Root cause**: `Staff\AuthController::create()` menentukan step ('credential' vs 'face') HANYA dari `session()->has('staff_login.credential_verified_at')` — flag ini GLOBAL per browser session, tidak pernah di-scope ke company/user mana yang sedang login. Bug ini SEBENARNYA sudah lama ada secara struktural (sejak Fase 8 SCM), tapi DORMAN sampai hari ini — sebelum SPV Regional (siang ini) ditambahkan, SEMUA role yang lewat controller ini selalu di-bypass (permanen untuk admin_pusat/manajer_holding/owner, sementara untuk spv_produksi/packing/pengiriman), jadi flag ini tidak pernah benar-benar ke-set. SPV Regional adalah role PERTAMA yang genuinely lewat 2-step kredensial→wajah — begitu user testing login SPV Regional (submit kredensial, sempat set flag) lalu di BROWSER YANG SAMA membuka link login SPV Produksi/Packing/Pengiriman, flag lama itu ikut kebawa dan langsung menyodorkan step "wajah" untuk company yang SAMA SEKALI belum diverifikasi kredensialnya.

**Bug turunan yang lebih serius, ditemukan sekalian saat investigasi**: `verifyFace()` juga tidak pernah cek company — kalau step wajah yang salah itu SEMPAT diselesaikan (in reality would need a webcam, jadi belum benar-benar tereksploitasi), yang ter-`Auth::login()` adalah USER dari verifikasi kredensial company LAMA, sementara `AttendanceLog` tercatat untuk company BARU — identitas dan company jadi tidak sinkron.

**Fix**: tambah `staff_login.company_id` ke session saat kredensial diverifikasi (`verifyCredential()`). `create()` sekarang mensyaratkan `company_id` di session SAMA dengan company yang sedang diakses baru menganggap "step: face" — kalau beda (atau memang belum ada), flag lama di-`forget()` sekalian dan step kembali ke 'credential'. `verifyFace()` dapat guard yang sama (`company_id` mismatch → 403) untuk menutup celah identitas di atas.

**Verifikasi**: direproduksi persis skenario laporan user via curl (submit kredensial SPV Regional → buka link Produksi di sesi sama → sebelum fix: `"step":"face"` untuk PT Produksi yang belum pernah diverifikasi; sesudah fix: `"step":"credential"` yang benar). Regresi: SPV Regional sendiri tetap dapat `"step":"face"` untuk company-nya sendiri (tidak rusak), `spvproduksi` bypass tetap langsung ke `/admin` (409+X-Inertia-Location). `php artisan test` tetap hijau.

## SPV Regional — panel Filament kedua (hybrid, 1 identitas 2 pintu login) (2026-09-23, sore)

Dikonfirmasi ulang lewat 2 dokumen rancangan (`Rancangan Custom ERP...pdf` Bab 3/6/9 dan `catatan aplikasi POS.txt` baris 50-56): tugas SPV Regional yang harus hadir fisik di outlet (ambil kas, serah-terima, tandatangan di sistem) **tetap 100% di Inertia/POS**, login overlay di atas sesi kasir — TIDAK diubah. Tapi rolenya akan meluas ke tugas yang tidak perlu hadir fisik (approve order bahan lintas-outlet di region-nya, proses retur) — untuk ini ditambahkan **panel Filament kedua**, kredensial SAMA (1 identitas, `spv1`/`Demo@2026`), cuma beda pintu masuk tergantung jenis kerjanya.

- **Akses & DB**: migrasi baru (pola sama persis `2026_09_22_100001_migrate_admin_pusat_to_company_role.php`) widen enum `user_company_roles.role` + `'spv_regional'`, backfill baris `user_company_roles` (company_id=PT Penjualan) dari baris aktif `user_outlet_roles` yang sudah ada — **beda dari cleanup admin_pusat, baris lama di `user_outlet_roles` SENGAJA TIDAK dihapus**, tetap dipakai untuk (1) login overlay fisik kasir yang sudah ada, (2) definisi "outlet mana saja termasuk region SPV ini" (`User::regionOutletIds()`, method baru) untuk fitur Filament baru. `User::canAccessPanel()` + `AssignCompanyRole` command + `role-badge.blade.php` diperluas.
- **Approve PO (baru)**: logic diekstrak dari `Pos\PurchaseOrderController` ke `PurchaseOrderService` baru (dipakai KEDUA jalur — controller Inertia lama jadi tipis, delegasi ke Service yang sama) supaya tidak duplikasi. `PurchaseOrderResource` Filament baru (nav "Order Bahan") — baris disaring per REGION (`regionOutletIds()`), bukan per company, karena 1 SPV bisa cuma cakup sebagian outlet PT Penjualan. Row action "Setujui" (Repeater terkunci, `qty_disetujui` numeric `->minValue(0)` — bukan `0.0001`, pelajaran dari bug SCM pagi ini)/"Tolak".
- **Approve retur (perluas, bukan baru)**: `ReturnRequestResource` yang sudah ada (dipakai spv_produksi/spv_pengiriman untuk tahap pickup/complete) diperluas — `spv_regional` sekarang bisa approve/reject tahap AWAL (`diajukan`), disaring per region (bukan per tipe seperti 2 role lain), lewat 2 row action baru di `ReturnRequestsTable`. `ReturnRequestPolicy::allowedRoles()` +`spv_regional`.
- **Jalur Inertia lama TETAP ADA** (tidak dihapus/cutover) — beda dari migrasi SCM pagi ini yang full cutover, karena SPV Regional genuinely masih akan approve sambil di outlet juga kadang. Keduanya pakai Service yang sama, tidak akan pernah beda perilaku.
- **Halaman ringkasan ERP**: kartu "SPV Regional" tambah tombol kedua (`secondaryUrl`/`secondaryLabel`) ke pintu Filament — Blade-nya sendiri TIDAK perlu diubah, sudah punya branch itu sejak kasirCard dibuat (belum pernah benar-benar dipakai sampai sekarang).
- **Gap kecil ditemukan & sekalian diperbaiki**: `ErpOverviewController::isFilamentRole()` (dipakai supaya user yang sudah login tidak lihat kartu lagi kalau buka `/` manual) sempat tertinggal cuma cek 3 role lama sejak migrasi SCM pagi tadi — sekarang disinkronkan dengan whitelist penuh `User::canAccessPanel()`.
- **Verifikasi**: `php artisan test` hijau, Policy `viewAny` PurchaseOrder/ReturnRequest dicek manual (spv_regional lolos, admin_pusat ditolak — dan role lain seperti spv_packing dikonfirmasi TIDAK ikut ke-grant akses baru). End-to-end via Playwright: login `spv1`/`Demo@2026` lewat pintu Filament baru (kredensial → **wajah asli**, sengaja TIDAK di-bypass) → `/admin` → badge "SPV Regional" → approve 1 PO uji + 1 retur uji lewat UI sungguhan → status DB berubah benar → data uji dibersihkan. Regresi jalur Inertia lama didorong penuh via curl (kredensial+wajah overlay asli → approve PO lewat controller lama yang sekarang delegasi ke Service) — hasil identik dengan sebelum ekstraksi.
- **Temuan pre-existing, bukan bug dari pekerjaan ini**: akun demo `spv1` (user id=4) ternyata belum punya face enrollment — baru ketahuan sekarang karena pintu Filament baru sengaja tidak di-bypass wajah (beda dari SPV Produksi/Packing/Pengiriman). User memilih mendaftarkan wajah asli (lewat "Daftar Wajah" di Manajemen Pegawai, perlu webcam manual) daripada pakai bypass sementara — item ini TIDAK otomatis selesai lewat sesi ini, perlu tindakan manual user.

## Fix bug login SPV Produksi/Packing/Pengiriman gagal setelah ganti PT di browser yang sama (2026-09-23)

**Gejala**: login sebagai spv_produksi/spv_packing/spv_pengiriman gagal dengan "Username atau password salah, atau tidak terdaftar di PT ini." — padahal kredensial & role di DB sudah benar. Selalu terjadi setelah sebelumnya sempat login/test ke PT lain (mis. Admin Pusat/PT Holding) di browser yang sama.

**Root cause**: `EnsureCompanyDeviceProvisioned` (dan `EnsureDeviceProvisioned` versi outlet, pola sama) resolve token dengan `$request->cookie(...) ?? $request->query('device_token')` — cookie SELALU menang kalau sudah ada. Blok refresh cookie di akhir `handle()` juga menyimpan kembali variabel `$token` yang sudah kadung ke-lock ke nilai cookie lama itu, bukan token baru dari query string. Akibatnya begitu ada 1 cookie `company_device_token` tersimpan dari PT manapun, cookie itu TIDAK PERNAH bisa ter-refresh lagi ke PT lain — link login PT Produksi/Packing/Pengiriman di halaman ringkasan ERP (masing-masing bawa `?device_token=` sendiri) jadi percuma, request tetap resolve ke PT lama, sehingga role yang dicari tidak ditemukan di company yang salah itu.

**Fix**: balik prioritas jadi `$request->query('device_token') ?? $request->cookie(...)` (query string yang eksplisit di URL selalu menang), dan blok refresh cookie menyimpan token baru itu (`$queryToken`), bukan variabel `$token` yang sudah campur aduk. Diterapkan di kedua middleware (`EnsureCompanyDeviceProvisioned` untuk staf non-kasir, `EnsureDeviceProvisioned` untuk POS/outlet — yang kedua belum dilaporkan bermasalah karena pilot baru 1 outlet, tapi pola bug-nya identik jadi ikut diperbaiki untuk konsistensi).

**Verifikasi**: direproduksi & dikonfirmasi via curl (kunjungi login PT Holding → kunjungi login PT Produksi → POST kredensial spvproduksi → sebelum fix dapat 302 balik ke form dengan error; setelah fix dapat 409 + `X-Inertia-Location: /admin`, sama untuk spvpacking & spvpengiriman). Regresi dicek: login admin_pusat tanpa cookie stale tetap ke `/admin`, `php artisan test` tetap 2/2 lulus.

## Migrasi SCM (SPV Produksi/Packing/Pengiriman) dari Inertia ke Filament (2026-09-23)

Setelah audit desain panel Filament (Admin Pusat), didiskusikan apakah 5 modul yang masih Inertia (SPV Regional, SPV Produksi, SPV Packing, SPV Pengiriman, Kasir POS) sebaiknya ikut pindah ke Filament. Keputusan per modul (bukan satu jawaban untuk semua): **Kasir POS tetap Inertia** (terminal transaksi real-time sangat custom — keranjang, numpad, kamera wajah, TV board — bukan pola "tabel+form" yang jadi kekuatan Filament). **SPV Regional tetap Inertia** (login-nya pakai sesi overlay `spv_session.*` di atas sesi kasir yang aktif, bukan `Auth::login()` biasa — tidak cocok dengan asumsi Filament 1 identitas per sesi panel). **SPV Produksi/Packing/Pengiriman DIMIGRASIKAN ke Filament** — dicek dulu kode `Scm/Dev/Production.jsx` yang ternyata masih literal peninggalan dev-tool Fase 3-6 (`scm.dev.*`), belum pernah dapat sentuhan desain, dan company-scoped (bukan device/outlet-terikat) sama seperti admin_pusat yang sudah lebih dulu migrasi.

**Backup dulu** ke `_backups/2026-09-23-scm-filament-migration/` sebelum eksekusi (4 controller Scm, 4 halaman Inertia, `staffNav.js`, `Sidebar.jsx`, `routes/scm.php`, `routes/staff.php`, `User.php`) — permintaan eksplisit user sebelum migrasi besar ini dijalankan.

**4 Resource Filament baru dibangun**, semua reuse service class LAMA apa adanya (logic bisnis tidak ditulis ulang sama sekali, cuma lapisan UI-nya yang baru):
- **ProductionBatchResource** (SPV Produksi) — header action "Mulai Produksi" (pilih PO yang disetujui SPV Regional) → `ProductionBatchService::start()`; row action "Selesaikan Produksi" (`Repeater` terkunci addable/deletable=false, pre-filled dari item PO) → `ProductionBatchService::finish()`.
- **PackingOrderResource** (SPV Packing) — "Mulai Packing" (pilih batch selesai) → `PackingOrderService::start()`; "Catat Hasil Kemas" (Repeater pre-filled dari item batch) → `::pack()`; "QC Lolos"/"QC Gagal" → `::qc()`.
- **ShipmentResource** (SPV Pengiriman) — "Mulai Pengiriman" (pilih PO lolos QC + input vendor logistik) → `ShipmentService::dispatch()`; "Tandai Terkirim" → `::markDelivered()`.
- **ReturnRequestResource** (SPV Produksi UNTUK barang_rusak, SPV Pengiriman UNTUK kelebihan_stok — 2 pemilik beda tipe, lihat `ReturnRequestService`) — baris tabel disaring PER TIPE via `getEloquentQuery()` sesuai role yang login (bukan cuma Policy resource-level). **Penyimpangan kecil disengaja dari versi Inertia lama**: versi lama sengaja menampilkan riwayat selesai/ditolak LINTAS role, di sini disederhanakan jadi konsisten per-tipe semua baris (sejalan pola Policy-per-role yang dipakai di semua Resource lain).

**Akses & Policy**: `App\Policies\Concerns\RestrictsToCompanyRoles` (versi generik `RestrictsToAdminPusat` Fase 1, subclass cuma isi `allowedRoles()`) + 4 Policy baru (`ProductionBatchPolicy`→spv_produksi, `PackingOrderPolicy`→spv_packing, `ShipmentPolicy`→spv_pengiriman, `ReturnRequestPolicy`→KEDUA role). `App\Filament\Support\CompanyRoleAccess` (versi generik `AdminPusatAccess`) dipakai untuk `shouldRegisterNavigation()` per Resource. `User::canAccessPanel()` & `Staff\AuthController::redirectAfterLogin()` diperluas mencakup 3 role baru ini.

**Cutover — SEMUA role sekarang Filament-bound, `staff.home` jadi 100% dead code**: karena admin_pusat/manajer_holding/owner (Fase 7, kemarin) DAN spv_produksi/packing/pengiriman (hari ini) SEMUANYA sekarang ke Filament, TIDAK ADA LAGI company role (cek `user_company_roles.role` enum lengkap: 6 role) yang pernah mendarat di Staff/Home — jadi seluruh shell-nya dihapus total: `Staff/Home.jsx`, `BackOfficeShell.jsx`, `BackOfficeHeader.jsx`, `Sidebar.jsx`, `staffNav.js`, `HomeController.php`, route `staff.home`, plus 4 controller Scm lama + `AuthorizesCompanyRole` trait (tapi BUKAN `ResolvesCurrentCompanyDevice` — itu masih dipakai `Staff\AuthController` untuk resolve company dari device token, dicek dulu referensinya sebelum hapus apa pun). `redirectAfterLogin()` disederhanakan total — tidak ada lagi percabangan, SELALU ke `/admin` (masih pakai `Inertia::location()`, bukan `redirect()` biasa, karena tetap keluar dari app Inertia).

**Bug nyata ditemukan lewat verifikasi Playwright pipeline penuh (klik sungguhan end-to-end Produksi→Packing→Pengiriman, bukan cuma cek halaman muncul)**: field qty di `Repeater` (ProductionBatch & PackingOrder) pakai `->minValue(0.0001)` — ini SALAH SALIN dari batasan validasi Laravel (`'min:0.0001'`, constraint semantik "harus lebih dari nol") tanpa sadar Filament's `minValue()` juga jadi atribut HTML `min` yang ikut menggeser grid validasi `step` milik browser — akibatnya angka bulat seperti 480/950 DITOLAK validasi native browser (grid valid jadi 0.0001, 0.0101, 0.0201..., tidak pernah pas di angka bulat). Form Inertia ASLINYA pakai `min="0"` (dicek ulang di `Production.jsx` yang di-backup) — diperbaiki kembali ke `->minValue(0)` di kedua tempat, dikonfirmasi lewat pengecekan `validity.stepMismatch`/`rangeUnderflow` langsung via Playwright bahwa angka bulat sekarang diterima bersih.

**Verifikasi menyeluruh**: akses per-role dikonfirmasi benar (spv_packing 403 ke production-batches, spv_produksi 403 ke packing-orders/shipments, dst) — termasuk `shouldRegisterNavigation()`+Policy `viewAny` dicek langsung via tinker. Penyaringan baris ReturnRequest per tipe dikonfirmasi dengan data uji nyata (1 baris kelebihan_stok cuma muncul untuk spv_pengiriman, 1 baris barang_rusak cuma muncul untuk spv_produksi, keduanya dibersihkan setelah tes). **Pipeline penuh 9 langkah via Playwright klik sungguhan** (PO uji → Mulai Produksi → Selesaikan Produksi → Mulai Packing → Catat Hasil Kemas → QC Lolos → Mulai Pengiriman → Tandai Terkirim → cek Retur kosong) — SEMUA lolos, termasuk transisi status yang benar di tiap tahap dan data yang genuinely mengalir dari 1 tahap ke tahap berikutnya (qty hasil produksi terbawa jadi default qty di form packing). Data uji (2 PO + turunannya, termasuk efek samping stok gudang PT Produksi) dibersihkan total setelah setiap verifikasi. `php artisan test` + `npm run build` hijau di titik akhir.

**Catatan operasional**: `config('review.demo_face_bypass')` (Fase 1/2, dibuat sebelum migrasi ini) otomatis tetap berlaku untuk ke-3 role baru ini tanpa perubahan apa pun — bypass wajah untuk masa review sudah lebih dulu mencakup spv_produksi/packing/pengiriman sejak dibuat.

## Audit `frontend-design` panel Filament (Admin Pusat) + 7 perbaikan, termasuk custom theme Filament (2026-09-23)

User minta audit tampilan INTERIOR panel Filament (setelah login) pakai skill `frontend-design`, scope Admin Pusat dulu. 6 halaman diaudit (Dashboard, Manajemen Pegawai, Penggajian, Kas, Invoice Pengiriman, Laporan Keuangan) — 8 temuan: (1) warna brand nyaris tidak ada di topbar/judul/avatar, (2) widget Dashboard cuma tumpukan teks tanpa desain, (3) Laporan Keuangan tidak lebih rapi dari Resource standar, (4) empty-state generik ikon "X" (kesan error), (5) campur Inggris-Indonesia di elemen framework ("New X", "Search", breadcrumb "List"), (6) kolom pertama tabel per-PT terlalu padat (nama PT + catatan digabung), (7) tidak ada indikator role di topbar, (8) [positif] header tabel sudah rapi.

**7 perbaikan dieksekusi sekaligus:**
1. **Locale `.env` `APP_LOCALE` diganti `en`→`id`** — paket `filament/filament`, `filament/tables`, `filament/actions` sudah menyediakan terjemahan Indonesia lengkap (dicek dulu kualitasnya sebelum diterapkan) — otomatis membereskan #5 tanpa perlu override manual per-label ("New Pegawai"→"Buat Pegawai", breadcrumb "List"→"Daftar", placeholder "Search"→"Cari"). Dicek dulu tidak ada `__()`/`trans()`/`resources/lang` custom di proyek ini yang bisa kebentur locale switch — aman, POS/Inertia semua hardcode Indonesia sendiri, tidak bergantung locale Laravel.
2. **Brand logo + role badge** — `AdminPanelProvider::brandLogo()` (kotak biru monogram "C", konsisten dengan halaman ringkasan ERP) + render hook `TOPBAR_LOGO_AFTER` menampilkan badge role user ("Admin Pusat"/dst, `resources/views/filament/role-badge.blade.php`) — beres-in #1 & #7.
3. **`SalesTodayWidget` diubah dari `StatsOverviewWidget` bawaan jadi widget kustom** — `Stat::make()` bawaan Filament TIDAK punya method `->color()` untuk background/ikon per-stat (cuma `descriptionColor()`), jadi tidak bisa dibuat konsisten dengan pola badge ikon+aksen-warna yang sudah dipakai di app ini. Widget baru pakai Blade kustom dengan 2 kartu ikon-badge (biru untuk penjualan, hijau untuk kas). 3 widget lain (Kas/Cuaca/SCM) dapat icon badge di heading + progress bar dipertebal + empty-state lebih ramah (ikon inbox + copy lebih jelas, bukan cuma teks abu polos). `ScmPipelineWidget` dapat pewarnaan status BERBASIS KATA KUNCI (ditolak/gagal=merah, selesai/diterima/terkirim/disetujui/lolos=hijau, menunggu/draft=abu, sisanya=biru) — bukan peta per-model karena tiap 4 model SCM punya enum status sendiri (dicek migration masing-masing). Beres-in #2.
4. **Laporan Keuangan**: 5 tile ringkasan dapat icon badge (warna dinamis sesuai profit/rugi untuk tile Laba Bersih). Kolom "Kas Lunas" dipisah jadi kolom tabel tersendiri (sebelumnya digabung teks di kolom nama PT) — dicek dulu field `cashConfirmed` di `KeuReportService` SELALU ada di tiap baris (default 0.0), jadi aman ditambah sebagai kolom biasa untuk semua tipe PT, bukan cuma kondisional PT Penjualan. Catatan metodologi "HPP dummy kategori Kopi saja" dipindah jadi footnote di bawah tabel (bukan lagi teks tambahan yang bikin sel padat). Beres-in #3 & #6.
5. **Empty state 4 Resource** (Pegawai/Penggajian/Kas/Invoice) — `->emptyStateIcon()`/`->emptyStateHeading()`/`->emptyStateDescription()` per tabel, ikon disamakan dengan ikon nav masing-masing Resource, heading Indonesia yang jelas ("Belum ada pegawai", dst) — bukan ikon X generik bawaan Filament yang terkesan error. Beres-in #4.
6. **Bug ditemukan saat implementasi**: 3 ikon widget/Laporan Keuangan sempat pakai class `h-4.5 w-4.5` — Tailwind TIDAK punya step "4.5" di skala default-nya (persis gotcha yang sudah pernah tercatat di proyek ini sebelumnya, kali ini kejadian lagi di tempat baru), jadi diam-diam tidak menghasilkan CSS sizing sama sekali, ikon jadi render di ukuran native SVG-nya yang besar. Diperbaiki jadi `h-4 w-4`.
7. **Bug arsitektur ditemukan lewat verifikasi Playwright (bukan cuma lihat markup)**: SEMUA perbaikan visual di atas (badge ikon berwarna, logo brand, badge role) awalnya TIDAK PUNYA EFEK SAMA SEKALI meski markup class Tailwind-nya sudah benar — dikonfirmasi lewat computed style, bukan cuma dugaan. Akar masalah: **panel Filament TIDAK memakai build Tailwind proyek ini (`resources/css/app.css`) sama sekali** — Filament me-load CSS bundle sendiri dari vendor package (`...css?v=4.13.4.0`), yang cuma berisi class yang dipindai dari file Filament sendiri, BUKAN dari file Blade/PHP custom milik proyek ini. Solusi resmi Filament: `php artisan make:filament-theme admin` — membuat `resources/css/filament/admin/theme.css` (import base Filament + `@source` scan `app/Filament/**/*` dan `resources/views/filament/**/*`), otomatis mendaftarkan `->viteTheme(...)` di `AdminPanelProvider` dan menambah entry ke `vite.config.js`. **Ditambah 1 `@source` manual lagi** untuk `app/Providers/Filament/**/*` — brand logo di `AdminPanelProvider.php` sendiri (bukan Blade view) ada DI LUAR panel provider bukan di bawah `app/Filament/`, jadi tidak ikut ke-scan tanpa baris tambahan ini.

**Verifikasi Playwright dengan computed style (bukan cuma screenshot)**: logo brand terkonfirmasi 32×32px, `background-color` biru solid (bukan transparan), border-radius 8px. Badge role "Admin Pusat" terkonfirmasi jadi pill biru muda sungguhan (border-radius penuh, padding benar). Semua ikon widget/Laporan Keuangan terkonfirmasi ukuran wajar (~20px) di dalam kotak warna ~40px (bukan lagi raksasa 300-500px). Empty-state 4 Resource dikonfirmasi tetap benar (tidak terpengaruh perubahan theme). Regresi: sidebar, tombol, tabel di seluruh panel dikonfirmasi tetap terstyle normal, tidak ada yang rusak akibat migrasi ke custom theme. `php artisan test` hijau di setiap titik verifikasi.

**Catatan penting untuk pengerjaan Filament ke depan di proyek ini**: SEKARANG proyek ini punya 2 pipeline Tailwind terpisah — `resources/css/app.css` (untuk Inertia/POS + halaman ringkasan ERP Blade polos) dan `resources/css/filament/admin/theme.css` (khusus panel Filament). **Setiap kali menambah class Tailwind baru di file manapun di bawah `app/Filament/`, `resources/views/filament/`, atau `app/Providers/Filament/`, HARUS jalankan `npm run build` supaya `theme-*.css` ikut ter-compile ulang** — sama seperti kebutuhan build untuk `app.css`, tapi ini file YANG BEDA, jadi tidak otomatis ikut kalau lupa. Manajer Holding/Owner tidak diaudit terpisah (halaman yang sama persis dengan Admin Pusat, cuma beda sidebar) — perbaikan ini otomatis berlaku untuk mereka juga.

## Halaman ringkasan ERP: mode "launcher" dihapus, login Filament langsung ke /admin (2026-09-23)

User pakai sistem beberapa saat, sadar bahwa mode "launcher" (kartu per-modul yang tampil di `/` setelah login sebagai admin_pusat/manajer_holding/owner, dibangun sebelumnya hari ini) itu **navigasi ganda** — begitu masuk Filament, sidebar Filament sendiri SUDAH menampilkan semua modul yang bisa diakses role itu, jadi kartu di `/` cuma mengulang hal yang sama dengan cara tampil berbeda, tanpa nilai tambah nyata untuk pengguna yang sudah login (beda dengan pengunjung yang BELUM login — mereka tidak punya sidebar apa pun untuk dilihat, jadi kartu di situ tetap perlu).

**Dihapus**: mode "launcher" di `ErpOverviewController` — method `launcherModules()` dan seluruh logic terkait dihapus total, begitu juga entri `MODULE_FEATURES` yang cuma dipakai mode itu (pegawai/penggajian/kas/invoice/laporan_keuangan/dashboard — 6 entri mati dihapus). `index()` sekarang: kalau user yang mengakses `/` sudah login sebagai role Filament (admin_pusat/manajer_holding/owner), langsung `redirect()->route('filament.admin.pages.dashboard')` — TIDAK PERNAH lagi render kartu untuk user yang sudah login. `Staff\AuthController::redirectAfterLogin()` dikembalikan ke tujuan semula: `Inertia::location(route('filament.admin.pages.dashboard'))` (bukan lagi `route('erp.overview')` seperti perubahan pagi harinya) — tetap pakai `Inertia::location()`, bukan `redirect()` biasa, karena `/admin` tetap tujuan non-Inertia yang perlu penanganan khusus itu (lihat bug Fase 2 sebelumnya). `erp-overview.blade.php` disederhanakan total — variabel `$mode` dan semua cabang `@if ($mode === 'launcher')` dihapus, karena halaman ini sekarang SELALU mode review (satu-satunya audiens-nya memang cuma pengunjung belum login).

**Verifikasi Playwright end-to-end**: login sebagai admin_pusat & manajer_holding, keduanya dikonfirmasi mendarat LANGSUNG di `/admin` (sidebar lengkap/terbatas sesuai role, tidak pernah mampir ke `/` dulu). Mengetik `/` manual saat sudah login → redirect otomatis ke `/admin`, tidak ada kartu/teks "Halo, {nama}" yang muncul sama sekali. Logout via Filament → `/` kembali menampilkan mode review (7 kartu + kredensial) seperti semula. `php artisan test` hijau.

## Rebranding: KBMS → CBMS (Coffee Booth Management System) (2026-09-23)

Klien sebenarnya belum pernah memberi nama resmi untuk sistem ini — "KBMS" cuma nama kerja internal yang tidak pernah muncul di dokumen resmi ke klien (yang hanya menyebut "Custom ERP Kopi Booth"). Didiskusikan dulu apakah sistem ini layak disebut ERP (ya — modulnya (POS, Stok, SCM, SDM, Penggajian, Kas, Laporan Keuangan, Dashboard) memang mengintegrasikan proses bisnis inti lintas 5 PT dalam satu database, sesuai definisi ERP standar DAN sesuai apa yang memang ditawarkan ke klien sejak awal). User memutuskan nama baru: **"Coffee Booth Management System"** (disingkat CBMS, meski akhirnya singkatan & kata "for Coffee Booth" di tagline dihapus lagi setelah dilihat langsung — terlalu ramai).

**Diterapkan**: `.env` `APP_NAME` → `"CBMS - Coffee Booth Management System"` (otomatis dipakai Filament untuk judul panel/topbar karena Filament baca `config('app.name')`, tidak perlu diubah manual). Halaman ringkasan ERP (`erp-overview.blade.php`) — mode review (belum login): heading utama diganti total dari "Ringkasan Modul ERP" + "Masa review — pilih modul..." jadi **"Coffee Booth Management System"** + **"Enterprise Resource Planning"** (dua baris final setelah "(CBMS)" dan "for Coffee Booth" dihapus atas permintaan user berikutnya — dianggap kepanjangan/berlebihan). Mode launcher (sudah login): tetap ada baris kecil nama+tagline di atas "Halo, {nama}" (tidak diminta diubah, beda konteks dari komplain user yang spesifik ke mode review). Monogram kotak biru di header diganti dari "K" jadi "C". `public/manifest.webmanifest`'s description field disamakan juga.

**Catatan**: `<title>` tag browser tab (`CBMS — Ringkasan Modul ERP` dst.) dan `.env` `APP_NAME` MASIH pakai singkatan "CBMS" — belum diminta dihapus juga, cuma teks yang tampil di badan halaman ringkasan yang diubah. CHANGELOG lama (semua entri sebelum tanggal ini) SENGAJA tidak ditulis ulang — itu catatan historis apa yang benar-benar terjadi saat itu (dengan nama kerja "KBMS" yang berlaku waktu itu), bukan dokumen yang perlu konsisten dengan nama final.

**Verifikasi**: Playwright mengonfirmasi monogram "C", judul Filament panel `/admin` menampilkan "CBMS - Coffee Booth Management System" di title tag & topbar, halaman ringkasan render bersih tanpa sisa teks "KBMS" di badan halaman. `php artisan test` hijau di setiap iterasi (3× — versi awal nama+tagline, versi ganti heading, versi hapus "(CBMS)"/"for Coffee Booth").

## Grid auto-fill (ganti dari 4 kolom tetap) + relokasi enrollment wajah ke Admin Pusat (2026-09-23)

**Grid diganti dari fixed 4-kolom jadi CSS auto-fill+minmax**: user perhatikan lebar card jadi beda dari sebelumnya (grid 4-kolom tetap di container `max-w-6xl` bikin card lebih sempit) DAN ruang kosong tetap tersisa besar di kanan di layar lebar. Solusinya: `max-w-6xl` dihapus total dari div pembungkus (`erp-overview.blade.php`, sekarang benar-benar pakai lebar viewport penuh minus padding), grid diganti `grid-cols-[repeat(auto-fill,minmax(280px,1fr))] sm:grid-cols-[repeat(auto-fill,minmax(360px,1fr))]` — otomatis nambah kolom sesuai lebar layar yang tersedia, TAPI lebar minimum tiap card dikunci ~360px (dipilih supaya persis 3 kolom muncul di lebar layar umum 1366-1440px, sesuai lebar yang user anggap "rapi" sebelumnya) dan otomatis nambah ke 4-5 kolom di layar lebar (1920px+) tanpa card jadi sempit. Diverifikasi lewat `getBoundingClientRect()`: 1440px→3 kolom (~460px/card), 1920px→5 kolom (~370px/card, pas target), 1366px→3 kolom, HP (390px)→1 kolom tanpa geser horizontal.
**Trade-off yang dikonfirmasi ke user & diterima**: karena 7 kartu (mode review) di lebar 1366-1440px cuma dapat 3 kolom (bukan 4), jadinya 3 baris lagi (bukan 2) — halaman butuh scroll tipis (~123px) di lebar layar itu. User diberi pilihan lewat `AskUserQuestion` (pertahankan lebar card vs balik ke lebih sempit demi 1 layar penuh) tapi percakapan berlanjut ke topik lain sebelum dijawab eksplisit — opsi "Recommended" (pertahankan lebar card, terima scroll tipis) tetap berlaku sebagai default karena tidak dibatalkan.

**Enrollment wajah dipindah dari dev tool publik ke Admin Pusat** (ide user: enrollment wajah itu aksi administratif terkait pegawai, wajar hidup di bawah Manajemen Pegawai, bukan link bebas). `Pos\FaceEnrollmentController::index()`/`store()` sekarang `abort_unless(AdminPusatAccess::check(), 403)` — menutup celah keamanan nyata yang dari awal memang dicatat "sementara" (siapa saja bisa daftarkan wajah untuk akun manapun tanpa login sama sekali, sejak Fase 4 Face Recognition). UI capture (webcam+face-api.js, React/Inertia) TIDAK ditulis ulang ke Livewire — cukup reuse apa adanya, cuma AKSES-nya dipindah: row action baru "Daftar Wajah" (ikon `Heroicon::OutlinedFaceSmile`) di `EmployeesTable` (Filament, Manajemen Pegawai) me-link ke `route('pos.dev.enroll-face', ['user_id' => $record->user_id])`. Halaman enroll (`Pos/EnrollFace.jsx`) dapat prop baru `preselectUserId` supaya dropdown-nya otomatis terpilih ke pegawai yang diklik, bukan selalu user pertama di daftar.
**Konsekuensi ke halaman ringkasan ERP**: tombol "Daftar Wajah" yang dulu ada di kartu Kasir POS (bisa diklik siapa saja) dihapus total — awalnya diganti teks instruksi biasa ("Wajah kasir 'Rangga' perlu didaftarkan dulu oleh Admin Pusat..."), lalu teks itu (plus badge "Verifikasi wajah sungguhan") DIHAPUS JUGA atas permintaan user berikutnya — kartu Kasir POS sekarang polos seperti kartu lain (ikon+judul+bullet+kredensial+tombol), tanpa badge/catatan tambahan.

**Verifikasi Playwright**: akses langsung tanpa login ke `/pos/dev/enroll-face` → 403 (dulu 200, bug keamanan lama sudah tertutup). Login sebagai admin_pusat → akses `?user_id=5` → 200 + dropdown ter-preselect ke user id 5 (bukan default user pertama). Halaman capture (video/canvas + tombol) tetap render normal. Halaman ringkasan dikonfirmasi nol link "Daftar Wajah" yang bisa diklik, dan setelah permintaan susulan, nol lagi teks/badge terkait wajah sama sekali di kartu Kasir POS. `php artisan test` hijau di setiap titik verifikasi.

## Halaman ringkasan ERP: rata kiri + grid 4 kolom + Kasir POS gabung ke grid (2026-09-23)

Diskusi lanjutan setelah polish desain sebelumnya — user perhatikan masih ada ruang kosong di sisi kontainer (karena `mx-auto` bikin konten center, jadi gutter simetris kiri-kanan di layar lebar). Sempat diusulkan sidebar tapi dibatalkan setelah didiskusikan (Filament sendiri sudah punya sidebar begitu masuk modul — sidebar kedua di halaman ini cuma jadi navigasi ganda/redundan untuk tujuan yang sama). Keputusan akhir: rata kiri + 4 kolom, baris terakhir boleh tidak penuh (disengaja — user: kemungkinan ke depan ada modul tambahan yang mengisi slotnya), dan Kasir POS digabung balik jadi kartu seragam di grid yang sama (bukan strip terpisah lagi).

**Implementasi**: `mx-auto` dihapus dari div pembungkus (`erp-overview.blade.php`) — otomatis rata kiri tanpa perlu class tambahan. Grid disederhanakan jadi SELALU `xl:grid-cols-4` (logika kondisional 2/3-kolom berdasarkan jumlah kartu, yang dipakai di 2 revisi sebelumnya, dihapus total). `ErpOverviewController::kasirCard()` (rename dari `kasirDemoCredential()`) sekarang mengembalikan bentuk array YANG SAMA seperti kartu lain (title/features/icon/accent/username/password), ditambah 2 key baru yang cuma dipakai kartu ini: `secondaryUrl`/`secondaryLabel` (tombol "Daftar Wajah (Rangga)" di atas tombol utama "Masuk Kasir") dan `badge` (teks pill kecil "Verifikasi wajah sungguhan"). Kasir digabung ke array `$modules` yang sama di `index()` (bukan variabel `kasir` terpisah lagi) — Blade cuma butuh 1 loop `@foreach` untuk semua kartu, dengan cabang render tombol tunggal vs 2-tombol berdasarkan ada-tidaknya `secondaryUrl`.

**Verifikasi Playwright**: rata kiri dikonfirmasi (grid mulai persis di padding kiri, gap kosong cuma di kanan). Grid 4 kolom: mode review 7 kartu jadi 4+3 (1 slot kosong, disengaja), launcher admin_pusat 6 kartu jadi 4+2 (2 slot kosong, disengaja), launcher manajer_holding 2 kartu nempel kiri (tidak center, tidak rusak). Kartu Kasir POS lebar SAMA dengan kartu lain di barisnya, 2 tombol tidak tabrakan/terpotong. Karena Kasir lebih tinggi (2 tombol+badge+teks ekstra), kartu lain di barisnya (SPV Packing/Pengiriman) ikut stretch tinggi — menyisakan ruang kosong ekstra di bawah bullet mereka sebelum tombol (tombol tetap rata bawah berkat fix sebelumnya, jadi TIDAK kembali "melayang" tidak sejajar — cuma terasa lebih lega, bukan rusak). Halaman tetap pas 1 layar di 1440×900 (900 vs 900, 0px lebih). `php artisan test` hijau.

**Catatan bukan bug**: fork verifikasi sempat kena `409 Conflict` saat submit form login dilakukan SANGAT cepat (isi+klik dalam hitungan milidetik oleh skrip) — begitu diberi jeda ~300ms sebelum submit (mendekati kecepatan realistis manusia), login berhasil normal. Kemungkinan besar ini artefak kecepatan otomasi Playwright, bukan regresi dari perubahan hari ini (tidak ada logika auth yang disentuh) — dicatat sebagai observasi, bukan item perbaikan, kecuali muncul lagi di luar skenario submit-instan seperti ini.

## Polish desain halaman ringkasan ERP — audit `frontend-design` + 6 perbaikan (2026-09-23)

User tes langsung halaman `/` yang baru direvisi (adaptif review/launcher), merasa tampilannya "sangat polos" dan tombol antar kartu tidak konsisten posisi/ukurannya. Diaudit dulu pakai skill `frontend-design` (fork, screenshot 2 mode di 1440×900) sebelum eksekusi — 7 temuan: (1) tombol "melayang" beda tinggi antar kartu dalam 1 baris karena kartu di-stretch rata tinggi (default CSS Grid) tapi tombol tidak dikunci ke bawah, (2) kartu Kasir POS py struktur beda (2 tombol + badge + paragraf ekstra) jadi biang paling tinggi & pemicu #1, (3) semua kartu identik gaya "SaaS card kit" tanpa ikon/identitas visual, (4) tidak ada hierarki visual antara role/modul penting (Admin Pusat, Kas, Laporan Keuangan) vs rutin (SPV Packing), (5) warna monoton (cuma biru + 1 badge hijau), (6) label kecil header terasa breadcrumb generik, (7) grid 7 kartu di 4 kolom nyisain slot kosong menggantung di baris terakhir.

**6 perbaikan dieksekusi sekaligus** (user approve "eksekusi semua sekaligus"):
1. **Ikon per kartu** — badge kotak kecil berwarna + ikon Heroicon (paket `blade-ui-kit/blade-heroicons` yang sudah terpasang, dipakai lewat `<x-dynamic-component :component="'heroicon-o-'.$module['icon']" />` — SAMA persis set ikon yang dipakai Filament di app ini, bukan gaya baru). Tiap kartu (`ErpOverviewController`) sekarang punya key `icon` (nama Heroicon: users/banknotes/wallet/document-text/document-chart-bar/home/squares-2x2/eye/building-storefront/building-office-2/archive-box/truck/credit-card) + `accent` (primary/success/neutral).
2. **Kunci tombol ke bawah kartu** — struktur kartu diubah jadi `flex h-full flex-col`, konten (ikon+judul+bullet+kredensial) dibungkus `div.flex-1` sebagai spacer, tombol DILUAR div itu — jadi tombol otomatis nempel rata di bawah semua kartu di baris yang sama, berapa pun beda jumlah bullet-nya.
3. **Kasir POS dipisah total dari grid utama** — bukan lagi kartu ke-7 di grid yang sama, sekarang jadi "strip" horizontal tersendiri di bawah grid 6 kartu (ikon+badge kiri, bullet tengah, kredensial+2 tombol kanan, stack vertikal cuma di layar sempit). Ini sekaligus membereskan #1 (dia tidak lagi menyeret tinggi kartu lain) dan #7 (grid utama sekarang rata 6 kartu = 3 kolom × 2 baris, tidak ada slot menggantung).
4. **Hierarki via warna aksen** — badge ikon dikategorikan: biru/`primary` (role Filament + sebagian besar modul), abu-abu/`neutral` (4 role SPV — sengaja TIDAK pakai warna baru di luar token app yang ada, cukup warna netral yang sudah ada), hijau/`success` (Kasir POS, DAN khusus mode launcher: Kas + Laporan Keuangan dapat hijau juga untuk menandakan modul finansial/berdampak lebih besar dibanding Pegawai/Penggajian/Dashboard yang tetap biru).
5. **Header dapat brand mark** — kotak biru kecil bertuliskan "K" di samping judul, menggantikan label kecil polos yang sebelumnya terasa breadcrumb.
6. **Grid kolom disederhanakan** — karena Kasir POS sudah dikeluarkan, logika grid sekarang cuma 2 kondisi (≤2 kartu → 2 kolom center untuk Manajer Holding/Owner, selain itu → 3 kolom) — tidak perlu lagi cabang 4-kolom yang sebelumnya khusus menampung 7 kartu.

**Verifikasi Playwright dengan bukti angka piksel** (bukan cuma dilihat sekilas): tombol di setiap baris kartu (mode review MAUPUN launcher) diukur `getBoundingClientRect().top` — 0px selisih dalam 1 baris (benar-benar sejajar). Halaman tetap pas 1 layar di 1440×900 (900 vs 900, 0px lebih) dan nyaris pas di 1366×768 (772 vs 768, cuma 4px). Warna badge dikonfirmasi tepat sesuai kategori di kedua mode (termasuk Kas & Laporan Keuangan hijau vs modul lain biru di mode launcher). Kasir POS dikonfirmasi jadi elemen strip terpisah, bukan bagian grid 3 kolom. Nol console error, nol ikon rusak/kosong. Regresi login (admin_pusat & manajer_holding) dan `php artisan test` tetap hijau.

## Halaman ringkasan ERP jadi adaptif + bullet fitur per modul (2026-09-23)

Setelah user tes langsung, halaman `/` (Fase 2 persiapan review klien) direvisi berdasarkan masukan: (1) kartu perlu bullet fitur yang menjual, bukan cuma 1 baris deskripsi, (2) tampilan kartu-modul ini akan JUGA jadi halaman depan default Admin Pusat/Manajer Holding/Owner setelah login (bukan cuma untuk klien saja), bukan langsung ke Dashboard Filament bawaan.

**`ErpOverviewController::index()` jadi adaptif** berdasar status login:
- **Belum login ("mode review")**: sama seperti Fase 2 — 6 kartu role + Kasir POS, kredensial demo, link login. Sekarang tiap kartu punya 2-4 bullet fitur konkret (mis. Admin Pusat: "Kelola Pegawai & Penggajian", "Approve Kas & Invoice Pengiriman", dst).
- **Sudah login sebagai admin_pusat/manajer_holding/owner ("mode launcher")**: BARU — kartu berbasis MODUL (bukan role), tanpa kredensial, tombol "Buka {modul}" langsung ke Filament. admin_pusat lihat 6 modul (Pegawai/Penggajian/Kas/Invoice/Laporan Keuangan/Dashboard), manajer_holding/owner cuma 2 (Laporan Keuangan/Dashboard) — konsisten dengan pembatasan Policy Fase 1. Header jadi "Halo, {nama}" + tombol "Keluar" (POST ke `filament.admin.auth.logout`).
- Bullet fitur disimpan 1 kali di `MODULE_FEATURES` (const array per modul: pegawai/penggajian/kas/invoice/laporan_keuangan/dashboard/spv_*/kasir), dipakai ulang di kedua mode — tidak ditulis dobel.

**`Staff\AuthController::redirectAfterLogin()` diubah**: tujuan Filament sekarang `route('erp.overview')` (`/`, biar halaman itu sendiri yang render mode launcher sesuai role), BUKAN lagi langsung `route('filament.admin.pages.dashboard')`. Tetap pakai `Inertia::location()` (bukan `redirect()->route()` biasa) — alasan sama seperti bug yang diperbaiki kemarin, tujuan ini juga meninggalkan app Inertia menuju halaman Blade polos.

**Layout dibuat rapat supaya muat 1 layar tanpa scroll** (permintaan eksplisit user): grid kolom dibuat DINAMIS berdasar jumlah kartu (bukan fixed) — ≤2 kartu (manajer_holding/owner) pakai 2 kolom center, ≤6 kartu (launcher admin_pusat) pakai 3 kolom, >6 kartu (mode review, 7 kartu) pakai 4 kolom — supaya 7 kartu jadi 2 baris (4+3), bukan 3 baris (3+3+1) yang sebelumnya meluber. Header & padding kartu juga dirapatkan sedikit.

**Verifikasi Playwright (ukur `scrollHeight` vs `innerHeight`, bukan cuma lihat screenshot)**: sebelum fix, 1440×900 meluber 116px (kartu Kasir POS kepotong). Setelah fix: 1440×900 pas persis (900 vs 900, 0px meluber), semua 7 kartu (termasuk Kasir POS lengkap dengan kredensial+2 tombol) sepenuhnya terlihat. Di 1366×768 (layar laptop lebih kecil) masih meluber ~88px (tombol Kasir POS sedikit kepotong) — diterima sebagai degradasi wajar di layar lebih kecil, bukan target utama. Mode launcher (6 kartu admin_pusat) dikonfirmasi TIDAK terpengaruh, tetap 3 kolom x 2 baris rapi. Login round-trip penuh (klik sungguhan, bukan curl) dikonfirmasi: admin_pusat & manajer_holding landing di `/` (bukan `/admin` langsung) dengan kartu modul yang benar, nol kredensial tampil, klik "Buka Laporan Keuangan" beneran masuk ke halaman Filament asli, tombol "Keluar" beneran logout (kembali ke mode review di kunjungan berikutnya). `php artisan test` hijau di semua titik verifikasi.

## Persiapan review klien — Fase 2: halaman ringkasan ERP + bug login Filament (2026-09-22)

Halaman publik baru di `/` (`App\Http\Controllers\ErpOverviewController`, view Blade polos `resources/views/erp-overview.blade.php`, tanpa auth) menggantikan redirect lama ke `pos.login` — daftar 6 modul (Admin Pusat, Manajer Holding/Owner sebagai 1 representatif, SPV Regional, SPV Produksi, SPV Packing, SPV Pengiriman) + kartu terpisah Kasir POS, masing-masing dengan tombol "Masuk sebagai..." (device token disertakan di URL) dan kredensial demo tampil langsung di halaman. 6 kredensial statis pakai password seragam `Demo@2026` (di-set lewat `pos:set-password`). Token device diambil live dari `device_provisionings` per company (PT Holding/Produksi/Packing/Pengiriman) dan per outlet — tidak di-hardcode di view, di-resolve controller lewat nama company/outlet.

**Kasir POS ditangani beda sengaja**: kredensial harian (`daily_credentials.password_hash`) tersimpan ter-hash, TIDAK bisa di-query plaintext-nya seperti kredensial statis lain — di-generate ulang sekali per hari lewat `DailyCredentialGenerator::generateFor()` yang sudah ada, plaintext-nya di-cache (`Cache::store('database')`, TTL sampai akhir hari) supaya tidak berubah tiap halaman ini di-refresh. Beda dari perluasan bypass wajah di atas, Kasir POS SENGAJA tidak dibypass — verifikasi wajah tetap wajib (fitur nyata yang mau didemokan ke klien), halaman ringkasan mengarahkan ke `/pos/dev/enroll-face` supaya klien bisa daftarkan wajahnya sendiri dulu untuk kasir bernama "Rangga" (user id=1) sebelum coba login.

**Bug nyata ditemukan & diperbaiki, ditemukan lewat verifikasi Playwright klik-sungguhan (bukan curl)**: tombol "Masuk sebagai Admin Pusat/Manajer Holding" di halaman ringkasan tidak terlihat melakukan apa-apa — browser tetap di halaman login. Akar masalah dikonfirmasi LANGSUNG dari source `@inertiajs/core` (`node_modules`, bukan cuma dugaan fork): form login di-submit lewat Inertia (XHR ber-header `X-Inertia`), dan `Staff\AuthController::redirectAfterLogin()` sebelumnya pakai `redirect()->route('filament.admin.pages.dashboard')` biasa — untuk request Inertia, redirect 302 biasa yang berakhir di HTML non-Inertia (Filament, tanpa header `X-Inertia`) bikin Inertia client menganggapnya respons "tak terduga" dan me-render-nya di dalam **iframe sandbox debug bawaan Inertia** (`dialog_default.show()` di `handleNonInertiaResponse()`), BUKAN navigasi halaman sungguhan. Ini juga menjelaskan gejala "sandboxed iframe/CORS" yang sempat 2× dilihat fork Playwright sebelumnya di sesi ini (Fase 7 cutover, verifikasi Fase 1) dan waktu itu disimpulkan cuma artefak harness — ternyata BUG SUNGGUHAN yang selama ini tidak ketara ke pengguna asli karena `curl` (dipakai untuk semua verifikasi login sebelumnya) tidak pernah mengirim header `X-Inertia`, jadi tidak pernah memicu jalur ini.

**Fix**: `redirectAfterLogin()` sekarang pakai `Inertia::location(route('filament.admin.pages.dashboard'))` (bukan `redirect()->route()`) khusus untuk tujuan Filament — dikonfirmasi lewat source `inertiajs/inertia-laravel` bahwa `Inertia::location()` mengembalikan 409 + header `X-Inertia-Location` HANYA kalau request itu sungguhan request Inertia (`Request::inertia()`), selain itu tetap `redirect()` biasa seperti sebelumnya — jadi 100% kompatibel dengan verifikasi curl lama. Tujuan `staff.home` (masih sesama app Inertia) TIDAK diubah, tetap `redirect()->route()` biasa.

**Verifikasi**: curl simulasi request Inertia (header `X-Inertia: true` + XSRF) ke `/staff/login/credential` mengonfirmasi respons sekarang `409` + `X-Inertia-Location: .../admin` (bukan lagi 302 polos). Fork Playwright klik-sungguhan (bukan raw HTTP): admin_pusat & manajer_holding, keduanya `document.location.href` benar-benar berpindah ke `/admin` (bukan iframe, dikonfirmasi tidak ada `iframe[sandbox]` di DOM), sidebar masing-masing benar (admin_pusat lengkap, manajer_holding cuma Dashboard+Laporan Keuangan), nol console error. Regresi SPV Produksi (jalur `staff.home` yang tidak disentuh) dikonfirmasi tetap normal. Fork Playwright terpisah untuk halaman ringkasan sendiri: render bersih (palet warna app terpakai, bukan HTML polos tak berstyle), SPV Regional & 3 SPV company (Produksi/Packing/Pengiriman) semua landing benar tanpa layar wajah (bypass Fase 1 bekerja), halaman `/pos/dev/enroll-face` mengonfirmasi "Rangga" bisa dipilih, kredensial Kasir POS terbukti stabil (sama persis) di-reload kedua kalinya (cache bekerja).

**Catatan environment tambahan**: `pdo_sqlite` diaktifkan di `php.ini` (sebelumnya disabled, bikin `php artisan test` gagal total dengan "could not find driver" begitu ada test yang menyentuh DB — test root lama tidak pernah menyentuh DB sama sekali jadi celah ini baru ketahuan sekarang). Test suite bawaan (`ExampleTest`) TIDAK dijalankan penuh lewat DB (baik sqlite maupun MySQL — sqlite gagal migrate total karena 1 migration lama pakai raw SQL `MODIFY COLUMN` yang MySQL-only, mengarahkan test ke MySQL dev sungguhan pun ditolak sengaja oleh classifier permission sesi ini sebagai aksi berisiko), jadi test root cuma cek routing (`route('erp.overview')` = `/`) — verifikasi request penuh sudah dilakukan manual lewat curl+Playwright di atas, konsisten dengan pola proyek ini (artisan test = smoke gate ringan, curl/tinker/Playwright = verifikasi sungguhan).

**INI MENUTUP KEDUA FASE PERSIAPAN REVIEW KLIEN** (Fase 1 perbaikan akses + Fase 2 halaman ringkasan) — sistem siap direview klien secara lokal. Deploy ke Hostinger Cloud Hosting TIDAK bagian dari pekerjaan ini, akan di-step user sendiri nanti.

## Persiapan review klien — Fase 1: perbaikan akses Manajer Holding/Owner (2026-09-22)

Celah yang tertinggal dari migrasi Filament 7 fase: Manajer Holding & Owner ternyata masih punya akses CRUD PENUH di 4 Resource yang seharusnya cuma tugas Admin Pusat (`EmployeeResource`/Pegawai, `PayrollPeriodResource`/Penggajian, `CashHandoverResource`/Kas, `DeliveryInvoiceResource`/Invoice Pengiriman) — role Holding seharusnya read-only, cuma Laporan Keuangan + Dashboard (yang sudah benar sejak Fase 5).

**Implementasi**: bukan override method statis langsung di tiap Resource seperti draf awal, tapi lewat Laravel Policy sungguhan — dari baca source `vendor/filament/filament/.../HasAuthorization.php` ketahuan `canViewAny()`/`canCreate()`/dst bawaan Filament v4 justru DELEGASI ke Policy Model standar (`viewAny`/`create`/`update`/`delete`/dst), jadi Policy lebih idiomatik daripada override manual. Dibuat: `App\Policies\Concerns\RestrictsToAdminPusat` (trait, cek `companyRoles()->where('role','admin_pusat')->where('is_active',true)->exists()`, pola sama seperti `User::canAccessPanel()`), dipakai 4 Policy baru (`EmployeePolicy`/`PayrollPeriodPolicy`/`CashHandoverPolicy`/`DeliveryInvoicePolicy`) — pertama kali proyek ini pakai Policy, mengandalkan auto-discovery konvensi Laravel 13 (`App\Policies\{Model}Policy`), tidak ada registrasi manual. Untuk sidebar: `shouldRegisterNavigation()` (mekanisme TERPISAH dari Policy — sumber Filament sendiri bilang cuma sembunyikan nav, BUKAN blokir akses URL langsung) ditambah ke 4 Resource, dipanggil dari helper baru `App\Filament\Support\AdminPusatAccess::check()`.

**Verifikasi**: tinker — Gate-level (`$user->can('viewAny'/'create', Model::class)`) DAN static-method langsung (`Resource::shouldRegisterNavigation()`/`canViewAny()`) dicek untuk admin_pusat (user #5): semua `true`; manajer_holding (#12) & owner (#13): semua `false` di 4 resource, sementara `LaporanKeuangan::canAccess()` tetap `true` untuk ketiganya (regresi aman). `php artisan test` hijau. Fork Playwright: login admin_pusat live dikonfirmasi PASS (sidebar lengkap tanpa regresi, `/admin/employees` render normal). Login live manajer_holding/owner tidak bisa dituntaskan fork — ketahuan ada gate verifikasi wajah (`/staff/login/face`) di `Staff\AuthController::verifyCredential()` yang cuma di-bypass untuk admin_pusat (bukan manajer_holding/owner meski `redirectAfterLogin()` mengarahkan ketiganya ke `/admin` yang sama) — ini PRE-EXISTING, tidak disentuh perubahan ini, jadi dicatat sebagai temuan terpisah, bukan blocker fase ini; substitusi verifikasi lewat cek Gate/Policy langsung di atas (setara logika yang dipakai Filament sendiri) dianggap cukup.

**Catatan operasional**: password akun `admin`/`manajerholding`/`owner` (semua company_id=5) di-set sementara ke `TempVerif123!` lewat `pos:set-password` untuk kebutuhan verifikasi ini — akan digenerate ulang jadi kredensial demo final di Fase 2 (halaman ringkasan ERP), bukan nilai akhir.

**Temuan tambahan & diperbaiki (setelah dikonfirmasi user)**: gate verifikasi wajah di atas ternyata bukan cuma soal test — Manajer Holding/Owner SUNGGUHAN akan tersangkut layar `/staff/login/face` juga saat klien nanti login demo di Fase 2, karena belum pernah ada `FaceEnrollment` untuk akun-akun ini. User memilih perluas bypass (bukan enroll wajah dummy) — `Staff\AuthController::verifyCredential()` sekarang bypass wajah untuk 3 role sekaligus (`admin_pusat`, `manajer_holding`, `owner`), bukan cuma admin_pusat — konsisten karena ketiganya sama-sama bukan staf lapangan dan berujung ke panel Filament yang sama (`redirectAfterLogin()`). SPV Produksi/Packing/Pengiriman tidak disentuh, tetap 2 step (kredensial+wajah) seperti biasa.

**Verifikasi ulang, kali ini live penuh** (fork Playwright kedua, setelah gate wajah diperluas): manajerholding & owner login live — credential POST langsung 302 ke `/admin`, `/staff/login/face` TIDAK PERNAH ter-hit (PASS), sidebar keduanya cuma tampil Dashboard+Laporan Keuangan (PASS), akses langsung ke `/admin/employees` ditolak 403 Forbidden (PASS), Laporan Keuangan+Dashboard tetap render normal (PASS, no regresi). Regresi admin_pusat re-dikonfirmasi: masih 302 langsung ke `/admin` tanpa wajah, sidebar lengkap, `/admin/employees` normal (PASS). `php artisan test` hijau lagi setelah perubahan ini.

## Migrasi Filament — Fase 6 & 7: Dashboard, cutover login, PENUTUP MIGRASI (2026-09-22)

**Fase 6 — Dashboard & Analitik.** 4 widget Filament (semua auto-discovered lewat `discoverWidgets` yang sudah dikonfigurasi Fase 1, tanpa registrasi manual) muncul di halaman Dashboard bawaan panel (`/admin`, `Filament\Pages\Dashboard`) — jadi `/admin` sekarang jadi landing page yang benar-benar berisi, bukan kosong: `SalesTodayWidget` (StatsOverviewWidget bawaan, polling 10 detik — "Penjualan Hari Ini" + "Total Setoran Kas"), `WeatherVsRevenueWidget`/`KasRecapWidget`/`ScmPipelineWidget` (widget kustom, Blade view sendiri, bar visual mirip versi Inertia). `DashboardService` — 3 method yang tadinya `protected` (`weatherVsRevenue`/`kasRecap`/`scmPipeline`) dijadikan `public` supaya tiap widget bisa ambil bagian yang dibutuhkan sendiri-sendiri (`build()` tetap dipertahankan apa adanya untuk siapa pun yang butuh payload lengkap sekaligus) — method baru `salesToday()` juga ditambah untuk konsistensi pola yang sama.

**2 bug ditemukan & diperbaiki dari verifikasi Playwright**: (1) `$pollingInterval` sempat saya deklarasikan `static` di `SalesTodayWidget` — Filament v4 mendeklarasikannya NON-static di trait `CanBeLazy`, jadi bentrok redeclare fatal error, sampai memblokir SEMUA command `artisan` lain (termasuk generator widget berikutnya) sampai diperbaiki. (2) `KasRecapWidget` render KOSONG TOTAL (tanpa error konsol) — root cause: `max(1, ...array_column($data, 'total'))` di Blade meledak jadi `TypeError` kalau `$data` array kosong (spread dari array kosong bikin `max()` cuma dapat 1 argumen scalar, bukan array) — persis kejadian nyata karena saat itu tidak ada `CashHandover` sama sekali di DB. Diperbaiki jadi `max(array_merge([1], array_column($data, 'total')))` yang aman untuk kasus kosong maupun berisi; pola sama juga diterapkan preventif ke `WeatherVsRevenueWidget` (belum pernah kejadian di sana tapi rawan sama).

**Fase 7 — Cutover login penuh, PENUTUP MIGRASI.** `Staff\AuthController` dapat method baru `redirectAfterLogin(User $user)` — dipakai di SEMUA jalur login berhasil (bypass kredensial admin_pusat, DAN alur wajah normal manajer_holding/owner/SPV): kalau role user admin_pusat/manajer_holding/owner → langsung ke `/admin` (panel Filament); selain itu (SPV Produksi/Packing/Pengiriman) → tetap `staff.home` seperti sebelumnya, tidak disentuh sama sekali. `staffNav.js` — entry admin_pusat/manajer_holding/owner DIHAPUS TOTAL (mereka tidak pernah mendarat di `Staff/Home` lagi, jadi link ke sana jadi dead code) — file ini sekarang murni untuk 3 role SPV yang tetap di Inertia.

**Verifikasi penutup**: curl step-by-step (bukan `-L` sekaligus, supaya tidak salah interpretasi redirect POST→GET) mengonfirmasi rantai penuh: login admin_pusat → 302 ke `/admin` → GET `/admin` beneran render Dashboard asli (title "Dashboard - KBMS - POS Kopi Booth", markup Filament lengkap). `redirectAfterLogin()` dites langsung via tinker untuk 3 role sekaligus: manajer_holding→`/admin`, owner→`/admin`, spv_produksi→`/staff`, semua benar. Rute Inertia lama (`/sdm/dev/employees`, `/keu/dev/report`, `/kas/dev/handovers`, `/dsh/dev/dashboard`) dikonfirmasi 404 total. `/staff` & `/pos/tv-board` (sisi kasir) dikonfirmasi tidak terpengaruh sama sekali. Bug encryption-key dari Fase 2 dikonfirmasi tidak pernah kambuh di sepanjang 7 fase ini. `php artisan test` + `npm run build` hijau di titik akhir migrasi.

**INI MENUTUP SELURUH RENCANA MIGRASI FILAMENT 7 FASE** (disetujui & dieksekusi bertahap dalam 1 sesi, 2026-09-22): SDM (Pegawai+Penggajian), Kas & Approval Invoice, Laporan Keuangan, Dashboard & Analitik — semuanya sekarang di Filament dengan akses berbasis role yang lebih ketat dari sebelumnya (KEU/DSH dulu cuma `company.auth` generik, sekarang dibatasi role spesifik), pagination gratis bawaan Filament di semua daftar, format Rupiah & label modal konsisten Bahasa Indonesia, dan 2 bug lingkungan nyata (SSL antivirus, race condition `putenv()` di server threaded) ketemu & diperbaiki di sepanjang jalan yang juga menguntungkan bagian lain aplikasi ini. POS/kasir/SPV Regional/SPV Produksi-Packing-Pengiriman TIDAK disentuh sama sekali, tetap 100% Inertia+React seperti semula — sesuai rencana awal.

## Migrasi Filament — Fase 5: Laporan Keuangan + perbaikan celah akses lama (2026-09-22)

`App\Filament\Pages\LaporanKeuangan` (`/admin/laporan-keuangan`) — **Page kustom, bukan Resource** (datanya agregasi read-only dari `KeuReportService::buildConsolidated()`/`buildForCompany()` yang sudah ada, bukan 1 model Eloquent mentah). Filter periode (`<input type="month">` reaktif via `wire:model.live`, tanpa perlu tombol submit) + 5 stat tile konsolidasi Holding + tabel per-PT (PT Holding sengaja dikecualikan dari breakdown, sama seperti versi Inertia). **Akses dibatasi `canAccess()` ke admin_pusat/manajer_holding/owner** — sebelumnya (versi Inertia) cuma digembok `company.auth` generik, staf PT manapun yang login bisa lihat laporan keuangan; ini perbaikan celah lama yang sudah dicatat sejak Fase login Admin Pusat, bukan scope tambahan — konsekuensi natural pindah ke pola Filament yang memang mendorong Policy per halaman.

**Bug ditemukan & diperbaiki dari verifikasi Playwright**: input bulan tampil KOSONG saat halaman pertama dibuka (padahal data laporannya sendiri sudah benar) — root cause: `mount()` menyimpan `periodMonth` sebagai `"2026-09-01"` (`toDateString()`), sementara `<input type="month">` HTML cuma menerima format persis `"Y-m"` (`"2026-09"`), browser diam-diam menolak format yang salah tanpa error. Diperbaiki jadi `->format('Y-m')` — dites ulang, input sekarang tampil benar dari awal DAN tetap reaktif saat diganti.

**Verifikasi**: halaman render bersih (5 tile + 4 baris PT — Penjualan/Produksi/Packing/Pengiriman, Holding tidak ikut), format Rupiah dikonfirmasi benar di semua angka (bukan lagi "IDR..."), ganti periode ke bulan kosong (Jan 2020) → semua Rp0 tanpa data nyangkut dari periode sebelumnya, ganti balik ke bulan berjalan → angka asli muncul lagi (Pendapatan Rp161.000, HPP Rp63.600, Laba Bersih Rp97.400 untuk PT Penjualan, PT lain tetap Rp0 karena memang tidak ada pendapatan/HPP di luar tipe penjualan — sesuai desain `KeuReportService`). Catatan "Kas lunas.../HPP dummy kategori Kopi saja" dikonfirmasi cuma tampil di baris PT Penjualan. `canAccess()` dites langsung: admin_pusat=true, manajer_holding=true, spv_produksi=false. Nol console error, bug encryption-key dari Fase 2 dikonfirmasi tidak kambuh.

**Cutover**: `Keu/Dev/Report.jsx`, `Keu\ReportController.php`, `routes/keu.php` (+ require-nya) dihapus total. `staffNav.js` — link "Laporan Keuangan" untuk admin_pusat/manajer_holding/owner sekarang ke `filament.admin.pages.laporan-keuangan`. `php artisan test` + `npm run build` hijau.

## Migrasi Filament — Fase 4: Kas & Approval Invoice + polish lokalisasi (2026-09-22)

`App\Filament\Resources\CashHandovers\CashHandoverResource` (`/admin/cash-handovers`, nav "Kas") dan `App\Filament\Resources\DeliveryInvoices\DeliveryInvoiceResource` (`/admin/delivery-invoices`, nav "Invoice Pengiriman") — keduanya digrup nav "Kas & Keuangan", tanpa halaman Create/Edit (kedua record dibuat lewat flow Inertia yang sudah ada di sisi SPV Regional/kasir, Filament di sini murni tugas approval Admin Pusat). Row action "Konfirmasi Lunas" (CashHandover, cuma tampil status disetor) memanggil `CashHandoverService::confirmLunas()` apa adanya. Row action "Setujui" (DeliveryInvoice, cuma tampil status menunggu_approval) memanggil service BARU `App\Services\Pos\DeliveryInvoiceService::approve()` — diekstrak dari `DeliveryInvoiceController::approve()` (logic sama persis: approve status + increment stok + catat stock movement + cascade PO ke 'diterima' kalau invoice tertaut shipment), method lama di controller dihapus (route `staff.delivery-invoices.approve` juga dihapus).

**2 temuan polish dari verifikasi Playwright, keduanya diperbaiki**: (1) `->money('IDR')` bawaan Filament menghasilkan format generik "IDR 500,000.00" (ikut `APP_LOCALE=en`), beda dari kebiasaan "Rp500.000" di seluruh aplikasi ini — diganti helper baru `App\Filament\Support\Idr::format()` dipakai lewat `formatStateUsing()` di 6 tempat (Employees, PayrollPeriods + relation manager-nya, CashHandovers). (2) Modal konfirmasi bawaan Filament pakai tombol default Inggris "Confirm"/"Cancel" — ditambahkan `modalSubmitActionLabel()`/`modalCancelActionLabel()` berbahasa Indonesia ke semua aksi konfirmasi kustom (Konfirmasi Lunas, Setujui, Finalisasi, Generate Slip Gaji).

**Cutover**: `AdminTasks` (kartu invoice/kas menunggu approval) dihapus dari `Staff/Home.jsx` + `Staff\HomeController` (Filament sudah menutupinya penuh) — halaman ini sekarang murni landing+menu. Dihapus total: `Kas/Dev/CashHandovers.jsx`, `Kas\CashHandoverController.php` (Inertia), `routes/kas.php` (+ require-nya).

**Verifikasi**: data uji nyata (1 CashHandover status disetor, 1 DeliveryInvoice status menunggu_approval + 1 item) → Konfirmasi Lunas berhasil (status jadi Lunas, `confirmed_by` terisi user admin sungguhan) → Setujui invoice berhasil, dikonfirmasi di DB: `IngredientStock.current_stock` naik dari tidak ada baris jadi `10.0000`, `StockMovement` baru tercatat (`type=masuk_invoice`), invoice `approved_by` terisi user sungguhan. Pass kedua re-verifikasi format Rupiah ("Rp750.000", bukan "IDR 750,000.00" lagi) dan label modal Indonesia ("Ya, Konfirmasi"/"Batal", "Generate"/"Batal") — semua dikonfirmasi benar. Halaman `/staff` dikonfirmasi masih render normal tanpa kartu AdminTasks yang sudah dihapus, nol console error di seluruh alur. `php artisan test` + `npm run build` hijau. Data uji dibersihkan.

## Migrasi Filament — Fase 3: Penggajian + cutover Pegawai & Penggajian (2026-09-22)

`App\Filament\Resources\PayrollPeriods\PayrollPeriodResource` (`/admin/payroll-periods`) — sengaja **tidak ada halaman Create/Edit manual** (periode payroll cuma boleh dibuat lewat aksi, bukan form generik): header action "Generate Slip Gaji" (modal: pilih PT + bulan) memanggil `PayrollService::generate()` apa adanya; row action "Finalisasi" (cuma muncul untuk status draft, minta konfirmasi) memanggil `PayrollService::finalize()`. Relation manager "Slip Gaji" (read-only) dapat row action "Lihat Detail Kehadiran" — modal menampilkan tanggal-tanggal hadir dari `PayrollService::hadirDates()` lewat view Blade kecil baru (`resources/views/filament/payslip-attendance-modal.blade.php`).

**Temuan kecil dari verifikasi Playwright**: `ViewPayrollPeriod.php` masih menyisakan `EditAction` di header padahal resource ini sengaja tidak punya route 'edit' — tombol Edit nampil tapi tidak ke mana-mana. Dihapus.

**Verifikasi**: data uji nyata (1 pegawai + 2 tanggal absensi) → klik Generate (berhasil, 1 slip) → klik Generate lagi PT+bulan sama (idempoten, tetap 1 baris bukan 2) → buka halaman View → tab Slip Gaji tampil benar (2 hari hadir, gaji sesuai) → klik "Lihat Detail Kehadiran" → 2 tanggal yang tampil cocok PERSIS dengan tanggal absensi yang dibuat → klik Finalisasi → status jadi Final (hijau), aksi Finalisasi hilang dari baris itu. **Dikonfirmasi bug env dari Fase 2 tidak kambuh** (nol error di sepanjang alur). `php artisan test` hijau.

**Cutover Pegawai + Penggajian (kedua modul sekaligus, karena dikerjakan berurutan di sesi yang sama)**: dihapus total — `Sdm/Dev/Employees.jsx`, `EmployeeDetail.jsx`, `Payroll.jsx`, `PayslipDetail.jsx`, `EmployeeController.php`, `PayrollController.php`, `routes/sdm.php` (+ require-nya di `routes/web.php`). `staffNav.js` — link "Manajemen Pegawai"/"Penggajian" untuk admin_pusat sekarang mengarah ke route Filament (`filament.admin.resources.employees.index`/`...payroll-periods.index`) bukan lagi Inertia — navigasi dari Sidebar akan keluar dari SPA Inertia ke halaman Filament penuh, ini disengaja/wajar (dua sistem berbeda). Laporan Keuangan & Dashboard di sidebar TETAP mengarah ke Inertia lama (belum dimigrasi, Fase 5-6 berikutnya). `npm run build` sukses, `php artisan route:list --path=sdm` dikonfirmasi kosong total, dan kedua URL Filament (`/admin/employees`, `/admin/payroll-periods`) dikonfirmasi tetap 200 setelah cutover.

## Migrasi Filament — Fase 2: Manajemen Pegawai + bug env kritis (2026-09-22)

Modul pilot migrasi Filament. `App\Filament\Resources\Employees\EmployeeResource` (`/admin/employees`) dengan form (semua field yang ada: user/PT/jenis kelamin/no HP/email/jenis kepegawaian/gaji pokok/tanggal bergabung/tanggal berhenti/status — field "Pegawai" dibatasi ke user yang belum jadi pegawai saat tambah baru, terkunci saat edit), tabel (kolom + filter PT/Status + pencarian + pagination bawaan Filament), halaman View (Infolist read-only), halaman Edit, dan Relation Manager "Riwayat Slip Gaji" (read-only, slip gaji cuma dibuat lewat modul Penggajian di Fase 3, bukan dari sini).

**Bug kritis ditemukan & diperbaiki saat verifikasi Playwright pertama** (bukan bug di Resource-nya sendiri, tapi infrastruktur server): berinteraksi dengan dropdown pencarian "Pegawai" di form memicu error 500 — log menunjukan `"No application encryption key has been specified"` padahal `.env` jelas-jelas punya `APP_KEY` valid. Akar masalah: server Apache di sini pakai build PHP **Thread-Safe**, 64 thread dalam 1 proses (diset waktu perbaikan performa sebelumnya) — dotenv (pembaca `.env` Laravel) defaultnya pakai `putenv()` yang scope-nya **PROSES**, bukan per-thread/per-request. Saat beberapa request datang BERSAMAAN (persis pola Livewire/Filament yang penuh request AJAX, beda dari Inertia yang requestnya lebih jarang), 1 request bisa "menimpa" environment request lain yang sedang diproses bareng, sampai-sampai `.env` seolah kosong sesaat.

**Perbaikan**: `\Illuminate\Support\Env::disablePutenv();` ditambahkan di `public/index.php` (tepat setelah baris `require vendor/autoload.php`, sebelum Laravel mulai bootstrap) — Laravel jadi cuma mengandalkan `$_ENV`/`$_SERVER` (superglobal ini AMAN di server threaded manapun, karena PHP sendiri yang reset per-request, beda dari `putenv()`). Ini fix resmi bawaan Laravel untuk skenario persis ini, bukan workaround custom.

**Verifikasi**: 40 request bersamaan via curl ke halaman list+create — nol error baru di log. Playwright ulang persis interaksi yang tadi gagal (klik+ketik di dropdown Pegawai) — sekarang bersih, nol error. Siklus CRUD penuh dites: buat pegawai (9 field, dicek cocok di DB via tinker) → lihat detail (Infolist + tab riwayat kosong) → edit (field "Pegawai" dikonfirmasi terkunci, ubah gaji+no HP, dicek tersimpan) → hapus (dicek `Employee::count()` kembali 0). `php artisan test` tetap hijau.

**Dampak fix ini di luar Filament**: perbaikan ini juga melindungi SEMUA request Laravel di server ini dari race condition yang sama, bukan cuma halaman Filament — cuma baru ketahuan sekarang karena Filament/Livewire pertama kalinya menghasilkan pola request bersamaan yang cukup padat untuk memicunya.

## Migrasi Filament — Fase 1: Fondasi (2026-09-22)

Setelah diskusi & riset (Laravel+Inertia+React dikonfirmasi tetap fondasi yang benar, tapi disepakati modul admin/back-office murni pindah ke Filament — lihat memory untuk latar belakang lengkap), dimulai eksekusi bertahap sesuai rencana yang disetujui (7 fase). Fase 1: pasang fondasi Filament tanpa menyentuh modul apa pun dulu.

**Instalasi**: `filament/filament ^4.0` → resolve ke v4.13.4, kompatibel bersih dengan Laravel 13.32 (tidak ada konflik versi). **Kendala tak terduga**: instalasi awal gagal total dengan error SSL "unable to get local issuer certificate" — ternyata bukan masalah composer/Laravel, tapi **antivirus AVG di laptop ini melakukan inspeksi TLS/HTTPS** (menyisipkan sertifikat root sendiri "AVG Web/Mail Shield Root" di semua koneksi HTTPS keluar), dan PHP (curl/openssl extension) tidak otomatis mempercayai root store Windows seperti browser. Diperbaiki dengan mengekspor sertifikat root AVG itu dari Windows Trusted Root store (sudah dipercaya Windows sendiri, jadi aman) lalu ditambahkan ke bundle CA (`C:/laragon/etc/ssl/cacert.pem`) yang sudah dipakai `curl.cainfo`/`openssl.cafile` di `php.ini` bersama — perbaikan ini juga akan membantu request HTTPS keluar PHP lainnya di masa depan (webhook, API pihak ketiga, dll), bukan cuma composer.

**Konfigurasi panel** (`app/Providers/Filament/AdminPanelProvider.php`): path `/admin`, **TIDAK memanggil `->login()`** — sengaja tidak ada halaman login Filament sendiri, panel dipasang di belakang middleware yang SAMA dengan seluruh area staf lain (`EnsureCompanyDeviceProvisioned` + `EnsureCompanyAuthenticated`, dipakai langsung sebagai middleware/authMiddleware panel, bukan `Filament\Http\Middleware\Authenticate` bawaan) — login tetap 100% lewat `Staff\AuthController` yang sudah ada, termasuk bypass kredensial-saja khusus admin_pusat. `->spa()` diaktifkan (wajib per hasil riset navigasi). Warna brand disamakan dengan token palet aplikasi (`primary` #2f6feb, `success` #2f8f5b) via `Color::hex()`.

**Otorisasi**: `User` model implementasi `Filament\Models\Contracts\FilamentUser` — `canAccessPanel()` true untuk role `admin_pusat`/`manajer_holding`/`owner`, false untuk lainnya (SPV Produksi/Packing/Pengiriman tidak pernah menyentuh panel ini, tetap 100% di Inertia `Staff/Home`+`Sidebar`).

**Verifikasi**: curl — tanpa device token → 404 (sama seperti area staf lain); dengan token tapi belum login → redirect `staff.login`; login sebagai admin_pusat → `/admin` 200 dengan markup Filament asli (bukan halaman error). Tinker — `canAccessPanel()` dites langsung untuk 3 role: admin_pusat=true, manajer_holding=true, spv_produksi=false, semua sesuai rencana. `php artisan test` & `npm run build` (sisi Inertia/React) tetap hijau — instalasi Filament tidak mengganggu apa pun yang sudah ada. Ditutup dengan fork Playwright: login sungguhan → `/admin` render bersih (warna biru brand terpasang benar, bukan amber default Filament, judul halaman benar, nol console error), lalu balik ke `/staff` dikonfirmasi masih normal.

Belum ada Resource/Page/Widget sama sekali — `/admin` baru nampilkan Dashboard kosong bawaan Filament. Fase 2 (Manajemen Pegawai) berikutnya.

## Review fitur Admin Pusat — sidebar, detail slip gaji, field pegawai inti (2026-09-22)

Menyusul review desain sebelumnya, user minta review fitur menyeluruh untuk area Admin Pusat. Ditemukan 2 hal: (1) tidak ada sidebar/nav persisten sama sekali — tiap halaman cuma bisa balik ke Home dulu untuk pindah modul; (2) `employees` terlalu bare untuk direview sebagai fitur HR (cuma jenis kepegawaian/gaji/tanggal gabung/status). Dicek dulu ke dokumen Rancangan klien sebelum membangun apa pun: field lengkap (NIK/alamat/tempat-tanggal lahir) ternyata memang Fase 2 ("Manajemen SDM Lengkap", terpisah dari Fase 1 yang sedang dikerjakan) — dikonfirmasi ke user, disepakati cuma field inti (jenis kelamin, no HP, email) yang dikerjakan sekarang, sisanya menunggu Fase 2.

**1. Sidebar persisten** — `resources/js/components/Staff/staffNav.js` (ROLE_LINKS/ROLE_NAMES/linksForRoles, satu sumber kebenaran, sebelumnya duplikat cuma di `Home.jsx`), `Sidebar.jsx` (nav kiri, highlight link aktif berdasar `usePage().url`), `BackOfficeShell.jsx` (bungkus Sidebar+Header+konten, dipakai semua 5 halaman: Home/Employees/Payroll/Report/Dashboard, tombol "Kembali" di header dihapus karena sudah tidak perlu). Data role di-share global lewat `HandleInertiaRequests` (`staffAuth` prop baru: userName+roles) — sebelumnya cuma dihitung di `Staff\HomeController`, sekarang otomatis tersedia di SEMUA halaman staf tanpa perlu diulang per controller.

**2. Detail slip gaji + drill-down tanggal hadir** — sebelumnya cuma angka "3 hari hadir" tanpa bisa tahu tanggal mana saja. `PayrollService` dapat method baru `hadirDates()` (refactor dari `countHadirDays()`, query dasarnya sama, cuma beda `pluck` vs `count`). Route baru `sdm.dev.payroll.payslip`, halaman baru `Sdm/Dev/PayslipDetail.jsx` — baris slip gaji di `Payroll.jsx` sekarang bisa diklik ke sana.

**3. Field pegawai inti + halaman detail** — migration baru menambah `jenis_kelamin` (enum L/P), `no_hp`, `email` (nullable) dan `ended_at` (tanggal berhenti kerja, sebelumnya cuma ada toggle aktif/nonaktif tanpa tanggal). Halaman baru `Sdm/Dev/EmployeeDetail.jsx` (route `sdm.dev.employees.show`) — form profil lengkap + riwayat slip gaji per pegawai. Form "Tambah Pegawai" dapat 3 field baru. **Bug ditemukan & diperbaiki sebelum sempat jadi masalah nyata**: validasi `update()` awalnya menandai field baru sebagai `nullable` tanpa `sometimes` — kalau baris quick-edit di daftar (yang cuma kirim employment_type/base_salary/status) dipakai, field profil yang sudah terisi akan IKUT TERTIMPA jadi null karena Laravel tetap menyertakannya sebagai `null` di data tervalidasi walau tidak dikirim. Diperbaiki dengan `sometimes` pada keempat field itu — dites ulang, quick-edit sekarang dikonfirmasi tidak menyentuh field yang tidak dikirim.

**Verifikasi**: `php -l`, `npm run build`, `php artisan test` semua sukses. Alur penuh dites via curl+DB nyata (bukan cuma tinker): buat pegawai dengan field baru → quick-edit (cuma 3 field lama) → field baru dikonfirmasi TIDAK berubah → buat attendance log 3 tanggal → generate payroll → buka detail slip gaji → 3 tanggal yang tampil dikonfirmasi cocok persis dengan tanggal yang dibuat. Ditutup dengan verifikasi visual via fork Playwright terpisah (login sungguhan, klik navigasi sidebar antar 4 modul, buka 2 halaman detail baru) — sidebar & highlight aktif dikonfirmasi benar di SEMUA halaman termasuk 2 halaman detail baru, tidak ada bug visual, zero console error. Semua data uji (pegawai/slip/periode payroll/attendance log) dibersihkan setelahnya.

**Belum dikerjakan (disepakati menunggu keputusan scope/harga ke klien)**: field profil lengkap (NIK, alamat, tempat/tanggal lahir, dll — Fase 2), Laporan Keuangan multi-bulan/tren/export (Fase 2), analitik GEO di Dashboard (Fase 2).

## Desain ulang halaman back-office Admin Pusat (2026-09-22)

Setelah berhasil login, user menilai tampilan halaman dalam "sangat polos" dan "tidak sesuai layar". Audit visual (fork Playwright, screenshot 1440×900) mengonfirmasi: 5 halaman (Staff/Home, SDM Pegawai, SDM Penggajian, KEU Laporan, DSH Dashboard) semuanya dibungkus kolom sempit `max-w-md`/`max-w-2xl` peninggalan pola tablet-kasir POS, plus nyaris tanpa ikon/hierarki visual — wajar karena halaman-halaman ini dulu dibangun cepat sebagai "dev tool" backend di berbagai fase SDM/KEU/DSH, tidak ikut melalui audit desain berulang yang dialami modul POS.

**Perbaikan (semua disetujui user, "kerjakan semua sekarang")**:
1. Komponen baru `resources/js/components/Staff/BackOfficeHeader.jsx` — header konsisten (ikon+judul+deskripsi+tombol Kembali, `bg-card`) menggantikan pola lama tombol "Kembali" mengambang + `<h1>` polos di 4 halaman.
2. `Staff/Home.jsx`: dilebarkan `max-w-md` → `max-w-5xl`, kartu tugas admin & kartu menu role jadi grid responsif, tiap kartu menu dapat ikon (UsersIcon/WalletIcon/FileTextIcon/LayoutDashboardIcon/FactoryIcon/ArchiveIcon/TruckIcon).
3. `Sdm/Dev/Employees.jsx` & `Sdm/Dev/Payroll.jsx`: dilebarkan ke `max-w-5xl`, form input jadi grid responsif (bukan 1 kolom vertikal panjang), daftar kartu jadi grid 2 kolom di layar lebar.
4. `Keu/Dev/Report.jsx` — perbaikan paling besar: rekap konsolidasi jadi 5 "stat tile" (kartu angka besar) alih-alih daftar teks 2 kolom; laporan per PT dirombak total jadi **tabel sungguhan** (PT | Pendapatan | HPP | Beban Ops. | Beban Payroll | Laba Bersih) menggantikan tumpukan card yang memaksa scroll panjang.
5. `Dsh/Dev/Dashboard.jsx`: 2 stat tile besar di atas (Penjualan Hari Ini, Total Setoran Kas), "Cuaca vs Pendapatan" & "Rekap Setoran Kas" sekarang pakai bar progres berwarna (proporsional terhadap nilai maksimum), grid SCM 4 kolom dengan ikon per tahap.

**Verifikasi**: `npm run build` + `php artisan test` sukses. Satu bug ditemukan & diperbaiki sendiri sebelum verifikasi visual: kelas `size-4.5` yang saya tulis di `Home.jsx` ternyata BUKAN bagian dari skala default Tailwind (lompat dari 4 ke 5, tidak ada 4.5) — jadi ikon akan render tanpa ukuran; diperbaiki ke `size-4`. Verifikasi visual akhir via fork Playwright terpisah (login sungguhan sebagai Admin Pusat, screenshot 1440×900 tiap halaman): kelima halaman dikonfirmasi beres — kontainer memakai lebar layar wajar, ikon tampil benar, tabel KEU terbaca jelas tanpa overflow, bar progres DSH proporsinya benar (dites dengan data cuaca normal vs hujan yang nilainya jauh berbeda). Tidak ada bug baru ditemukan.

## Admin Pusat: login tanpa wajah, khusus role ini (2026-09-22)

User mencoba login Admin Pusat sungguhan untuk pertama kali dan menemukan wajahnya belum terdaftar (belum pernah di-enroll), plus mempertanyakan kenapa step wajah tertulis "untuk absensi" — ternyata memang benar: `AuthController::verifyFace()` mencatat baris `attendance_logs` di SETIAP login staf non-kasir, bukan cuma untuk verifikasi identitas. User memutuskan: absensi staf non-kasir akan dibuatkan web app terpisah nanti (rencana lama sejak perencanaan STK/SCM/SDM, belum digarap) — untuk sementara, **khusus role `admin_pusat`**, step wajah dihapus dari login sama sekali (login cukup username+password), karena Admin Pusat bukan staf lapangan yang perlu dipantau kehadirannya, dan dia sudah account super-user lintas PT. SPV Produksi/Packing/Pengiriman TIDAK ikut diubah — tetap 2 langkah (kredensial+wajah) seperti sebelumnya.

**Implementasi**: `Staff\AuthController::verifyCredential()` sekarang mengambil row `UserCompanyRole` (bukan cuma `exists()`) untuk tahu role spesifik apa yang cocok di PT ini. Kalau role-nya `admin_pusat`, langsung `Auth::login($user)` + `session()->regenerate()` + redirect ke `staff.home` — TIDAK PERNAH menyentuh `staff_login.user_id`/`credential_verified_at` (session key yang dipakai step wajah), jadi otomatis tidak ada `AttendanceLog` yang tercatat untuk login ini. Role lain tetap lewat jalur lama (redirect ke step wajah).

Konfirmasi tambahan dari user sebelum eksekusi: kredensial Admin Pusat memang harus tetap personal permanen (username/password sendiri), BUKAN kredensial harian bergantian seperti kasir — dikonfirmasi ini sudah sesuai kode yang ada sejak awal (Fase 8), tidak perlu perubahan untuk bagian itu.

**Verifikasi via curl HTTP sungguhan** (bukan tinker) terhadap `php artisan serve` yang sedang jalan di port 8123: (1) Admin Pusat — aktivasi device token PT Holding → POST kredensial dengan password benar → **redirect langsung ke `/staff` (home)**, BUKAN ke `/staff/login` (step wajah) → GET `/staff` mengonfirmasi 200 dan merender halaman Admin Pusat yang benar; jumlah `attendance_logs` untuk user ini dikonfirmasi TIDAK bertambah (tetap 2, sama seperti sebelum test). (2) Regresi SPV Produksi — device token PT Produksi → POST kredensial dengan password benar → **redirect ke `/staff/login`** (bukan langsung home), mengonfirmasi role ini masih lewat step wajah seperti biasa, tidak ikut terpengaruh. `php -l` bersih.

**Password sementara dipakai untuk test** (`admin`/`spvproduksi`) sudah dirotasi ulang ke acak setelah verifikasi — password baru: Admin Pusat (`admin`) = `HnUZ;y7zA!%k`, SPV Produksi (`spvproduksi`) = `j*ANT9$B*M.L`. Seperti biasa, password ini dilaporkan ke user via chat, tidak tersimpan di mana pun secara plaintext selain sini — kalau lupa, aman untuk dirotasi ulang lagi kapan saja lewat `pos:set-password {user}`.

**Catatan untuk enrollment wajah staf lain** (dijawab ke user sebelum perubahan ini): halaman `/pos/dev/enroll-face` (dev-tool, tidak digembok token device apa pun) dipakai untuk mendaftarkan wajah siapa pun kecuali sekarang Admin Pusat (karena Admin Pusat tidak lagi butuh wajah untuk login).

## Kategori C/D audit pra-klien — 3 kerapian teknis ditutup (2026-09-22)

Menyusul kategori A & B — lanjut ke sisa temuan kategori D (kerapian teknis) yang bisa langsung dikerjakan tanpa perlu keputusan produk baru dari user.

**Item 13 — admin_pusat tidak lagi tercatat di 2 tabel role sekaligus**: `ProvisionDevice`/`ProvisionCompanyDevice` sudah dipindah query dari `outletRoles` ke `companyRoles` sejak retrofit login sungguhan, tapi baris lama `admin_pusat` di `user_outlet_roles` masih dibiarkan (untuk reversibility). Migration baru `2026_09_22_110001_remove_old_admin_pusat_outlet_role.php` menghapusnya — sekarang cuma ada 1 sumber data untuk role ini. Diverifikasi: grep tidak ada lagi referensi `outletRoles`+`admin_pusat`, dan `user_outlet_roles` sekarang murni kasir/spv_regional.

**Item 14 — halaman retur SCM (`/scm/dev/retur`) sekarang filter tampilan sesuai role viewer**: sebelumnya SPV Pengiriman & SPV Produksi sama-sama melihat SEMUA seksi (termasuk milik role lain yang tidak relevan buat mereka) walau aksinya tetap dijaga `ensureCompanyRole` per-route — cuma tampilannya yang tidak disaring. Trait `AuthorizesCompanyRole` dapat method baru `hasCompanyRole()` (varian non-aborting dari `ensureCompanyRole()`, untuk menyaring tampilan bukan menolak akses). `ReturnRequestController::index()` sekarang cuma menghitung/mengirim seksi kelebihan_stok kalau viewer `spv_pengiriman`, dan seksi barang_rusak kalau viewer `spv_produksi`; `Scm/Dev/ReturnRequest.jsx` juga disesuaikan supaya card yang tidak relevan tidak ikut dirender sama sekali (bukan cuma dikosongkan). Riwayat 10 terbaru tetap tampil ke siapa pun yang punya akses halaman ini.

**Verifikasi**: 3 baris retur uji dibuat (2 kelebihan_stok beda status, 1 barang_rusak), controller dipanggil langsung dengan `Auth::login()` bergantian sebagai user SPV Pengiriman (id 11), SPV Produksi (id 9), dan user tanpa role SCM (id 1) — hasil props dikonfirmasi cocok persis (Pengiriman lihat 2 baris miliknya + `canProduksi:false`, Produksi lihat 1 baris miliknya + `canPengiriman:false`, user tanpa role lihat keduanya kosong). Data uji dibersihkan setelahnya.

**Item 15 — test suite default diperbaiki**: `tests/Feature/ExampleTest.php` bawaan Laravel meng-assert `GET /` → 200, padahal root route sengaja redirect ke `/pos/login` (302) — test ini gagal sejak awal proyek dan tidak pernah ada yang memperhatikan karena memang belum ada automated test sama sekali. Diganti jadi `test_root_redirects_to_pos_login()` yang assert redirect sesuai perilaku asli. `php artisan test` sekarang hijau (2 test, 3 assertion).

**Item 12 — fitur lama "Ambil Total Setoran" dihapus** (bukan direlabel): method `SpvController::takeSetoran()` cuma menampilkan flash message berisi angka kas sistem untuk shift yang MASIH BERJALAN — tanpa efek apa pun ke database (tidak ada `CashHandover` dibuat, tidak ada status shift berubah). Ini peninggalan sebelum modul KAS (Fase 10) dibangun, dan sejak Fase 10 tombolnya nangkring berdampingan dengan flow handover ASLI (`CashHandoverPanel` — beroperasi di shift yang SUDAH ditutup, benar-benar membuat record `CashHandover`) baik di `SpvDashboard.jsx` maupun overlay `SpvOverlay.jsx` di dalam Transaksi — berpotensi bikin klien bingung mana yang aksi sungguhan. Dihapus total: tombol+paragraf di kedua halaman JSX, route `pos.spv.setoran`, method `takeSetoran()` di controller (import `SpvPanelData` yang jadi tidak terpakai juga dibersihkan).

**Verifikasi**: `php artisan route:list --path=spv` dikonfirmasi cuma menyisakan 6 route (dashboard/credential/face/logout/handovers.take/handovers.deposit, tidak ada lagi `spv.setoran`); grep dikonfirmasi tidak ada referensi tersisa ke `takeSetoran`/`spv.setoran` di manapun. `php -l`, `npm run build`, dan `php artisan test` semua sukses.

**Sisa dari 16 temuan**: 4 keterbatasan fitur disengaja (retur kelebihan_stok belum sentuh stok, QC gagal belum ada rework, HPP masih kategori Kopi saja, Fase 2 ERP belum digarap) sengaja BELUM dikerjakan — masing-masing butuh keputusan produk baru dari user, bukan sekadar kerapian kode, jadi menunggu instruksi lebih lanjut alih-alih diimplementasikan diam-diam.

## Kategori B audit pra-klien — otomatisasi scheduler & runbook operasional (2026-09-22)

Menyusul kategori A (celah blokir) — lanjut ke 3 temuan kategori operasional/deployment.

**Kredensial harian kasir kini otomatis** (bukan cuma didokumentasikan) — `routes/console.php` dapat `Schedule::command('pos:generate-daily-credential 1')->dailyAt('00:05')`. Sebelumnya ini murni manual, dengan komentar asli di `GenerateDailyCredential` bilang "menggantikan dashboard Pusat yang belum dibangun" — ternyata tidak perlu menunggu dashboard itu, cukup dijadwalkan langsung.

**`php artisan schedule:work` dijalankan di background** untuk lingkungan lokal (Laragon/Windows tidak punya cron Unix) — supaya 2 job terjadwal (auto-order STK + kredensial harian di atas) benar-benar jalan selama sesi kerja/demo berlangsung, bukan cuma terdaftar tapi tidak pernah dieksekusi. **Catatan penting**: proses ini TIDAK persisten — mati kalau laptop restart, harus dijalankan ulang manual tiap sesi baru (sama seperti MySQL/`artisan serve` yang juga bukan Windows service).

**Dokumen baru `docs/Runbook_Operasional_v1.md`** — sebelumnya pengetahuan operasional (cara onboarding staf baru, provision device, enrollment wajah, ganti password, urutan start aplikasi) cuma ada tersebar di CHANGELOG.md per-fase, belum ada satu panduan langkah-demi-langkah yang bisa diikuti tim non-teknis. Mencakup: (1) urutan start MySQL/server/scheduler, (2) onboarding staf company-scoped (assign role → provision device → set password → aktivasi → enrollment → login), (3) alur kasir/SPV Regional yang beda mekanisme, (4) reset password, (5) checklist deploy ke server produksi (crontab, rotasi ulang password, provision ulang device — token lokal tidak otomatis pindah ke production), (6) command cek kesehatan sistem cepat.

**Verifikasi**: `schedule:list` mengonfirmasi kedua job terdaftar dengan jadwal benar; `schedule:work` dikonfirmasi tetap berjalan di background (proses PHP terpisah terlihat di tasklist).

## Audit menyeluruh pra-review klien + tutup 4 celah blokir (Item A) (2026-09-22)

User minta audit menyeluruh aplikasi sebelum direview klien. Ditemukan 16 temuan (dikelompokkan blokir/operasional/keterbatasan disengaja/kerapian teknis, lihat memory untuk daftar lengkap). 4 temuan paling mendesak (kategori "blokir" — staf non-kasir tidak bisa benar-benar dites) dikerjakan sekarang:

1. **Bug ditemukan & diperbaiki**: `FaceEnrollmentController::index()` cuma query `whereHas('outletRoles')`, jadi SPV Produksi/Packing/Pengiriman (role company-scoped dari Fase 8) TIDAK PERNAH muncul di dropdown enrollment wajah — secara teknis tidak ada cara mendaftarkan wajah mereka lewat UI manapun. Diperbaiki: query sekarang union outlet role + company role, dropdown juga menampilkan label role+PT supaya jelas siapa itu siapa.
2. **Device provisioning sungguhan** dibuat untuk 4 PT (Holding/Produksi/Packing/Pengiriman) — sebelumnya cuma ada saat testing lalu dihapus lagi, jadi staf tidak punya cara masuk sama sekali. Kali ini token DIPERTAHANKAN (bukan tes-lalu-hapus).
3. **Password default `"password"` dirotasi ke acak 12-karakter** untuk semua 10 user (termasuk 3 kasir — walau kasir sebenarnya tidak pernah pakai `users.password` untuk login, dia pakai kredensial harian; tetap dirotasi untuk konsistensi/jaga-jaga). Command baru `pos:set-password {user} {password?}`.
4. **User placeholder Manajer Holding & Owner dibuat** — sebelumnya role ada di enum tapi 0 user ter-assign, jadi tidak ada apa pun untuk diuji klien. `CompanyStructureSeeder` diperluas (support banyak user per PT, bukan cuma 1). `Staff/Home.jsx` juga diperluas — kedua role baru ini dapat akses lihat Laporan Keuangan & Dashboard (read-only, bukan aksi mutating admin_pusat).

**Verifikasi menyeluruh**: enrollment via endpoint ASLI (bukan tinker) untuk SPV Produksi berhasil, lalu login penuh (kredensial password BARU hasil rotasi + wajah) berhasil sampai `Staff/Home` dengan role benar. Owner & Admin Pusat juga dites ulang dengan password baru masing-masing, keduanya berhasil login penuh. Regresi kasir (pakai kredensial harian, bukan `users.password`) dikonfirmasi tetap normal setelah rotasi password. Data uji sintetis (enrollment palsu yang dipakai buat verifikasi) dibersihkan setelahnya — device provisioning & password baru DIPERTAHANKAN karena itu infrastruktur sungguhan yang mau dipakai, bukan artefak tes.

**16 temuan audit lengkap** (4 dikerjakan di atas, sisanya dicatat sebagai item lanjutan — kategori operasional/deployment: cron `schedule:run` belum di-setup di server manapun, kredensial harian kasir masih manual, tidak ada runbook operasional; kategori keterbatasan disengaja: retur kelebihan_stok tidak sentuh stok, QC gagal tidak ada rework, HPP cuma kategori Kopi dummy, seluruh Fase 2 ERP belum digarap, fitur lama "Ambil Total Setoran" tumpang tindih konsep dengan KAS baru; kategori kerapian: admin_pusat tercatat di 2 tabel role, halaman retur SCM tidak filter tampilan per role, tidak ada automated test suite, resep asli klien masih kosong) — lihat memory project untuk detail lengkap tiap poin.

## Login sungguhan Admin Pusat + tutup celah akses SDM/KAS/KEU/DSH (2026-09-22)

Menyusul pertanyaan user yang mengungkap masalah nyata: Admin Pusat memang menjalankan aksi SUNGGUHAN (approve invoice, konfirmasi kas lunas, kelola pegawai, generate/finalisasi payroll), tapi selama ini **tanpa gerbang otentikasi APA PUN** — beberapa route bahkan bisa diakses siapa pun tanpa login sama sekali. Ini prioritas keamanan nyata, bukan sekadar rapi-rapi kode, jadi dikerjakan segera atas persetujuan user.

**Koreksi arsitektur**: role `admin_pusat` sejak awal modul POS keliru di-scope ke `user_outlet_roles` (seolah milik 1 outlet), padahal dia peran lintas-outlet. Migration data memindahkannya ke `user_company_roles` (scoped ke PT Holding) — baris lama di `user_outlet_roles` dibiarkan (tidak dihapus, migration reversibel). Dengan ini Admin Pusat bisa pakai **infrastruktur login staf yang sama dengan Fase 8** (kredensial personal + face recognition + `Auth::login()` sungguhan) — tidak perlu bangun sistem baru.

**Retrofit 4 aksi yang tadinya tanpa aktor sungguhan**: `DeliveryInvoiceController::approve()` (dulu dipicu tombol "[Simulasi] Pusat Setujui" dari SESI KASIR, sekarang dipindah ke sesi Admin sendiri — kasir tidak lagi bisa memicu approval Admin), `CashHandoverController::confirm()`, `EmployeeController::store/update`, `PayrollController::generate/finalize` — semua sekarang pakai `Auth::user()` sungguhan + `ensureCompanyRole('admin_pusat')`, bukan lagi `User::whereHas('outletRoles', ...)->first()` (lookup "siapa saja yang kebetulan punya role itu").

**Gerbang route ditambahkan** ke `routes/sdm.php`, `kas.php`, `keu.php`, `dsh.php` (`company.device.provisioned` + `company.auth`) — sebelumnya SAMA SEKALI TIDAK ADA middleware, benar-benar publik. `staff.php` dapat route baru `delivery-invoices.approve`.

**`Staff/Home.jsx`** diperluas — kalau role mencakup `admin_pusat`, tampil seksi "Invoice Menunggu Approval" & "Setoran Menunggu Konfirmasi Lunas" langsung di halaman utama (bisa disetujui/dikonfirmasi dari situ), plus link ke Manajemen Pegawai/Penggajian/Laporan Keuangan/Dashboard. Semua halaman `*/Dev/*.jsx` yang sebelumnya berlabel "(Dev Tool)" diperbarui labelnya + ditambah tombol "Kembali" ke `staff.home`.

**Verifikasi paling ketat untuk keamanan sejauh ini**: (1) akses tanpa device token ke `/sdm/dev/employees` & `/keu/dev/report` dikonfirmasi 404 (dulu 200, publik); (2) login penuh sebagai Admin Pusat (kredensial+wajah) berhasil, akses ke SEMUA 5 halaman admin (employees/payroll/kas/keu/dsh) dikonfirmasi 200; (3) **role guard lintas-role** dites eksplisit — SPV Produksi yang sudah login (device & sesi berbeda) mencoba akses `/sdm/dev/employees` dikonfirmasi 403; (4) invoice+handover uji dibuat, keduanya tampil benar di `adminTasks` Staff/Home, disetujui/dikonfirmasi dari sana, dan **`approved_by`/`confirmed_by` di DB dikonfirmasi terisi user ID Admin Pusat yang sungguhan login** (bukan lagi id acak); (5) efek samping lama (stok bertambah saat invoice disetujui) dikonfirmasi tetap jalan; (6) regresi kasir — Dashboard.jsx kasir dikonfirmasi masih render normal tanpa tombol approve, status invoice tetap tampil benar. `npm run build` sukses. Semua data uji dibersihkan.

**Catatan yang masih terbuka**: Manajer Holding & Owner masih belum punya login (tidak ada aksi mutating yang terikat ke mereka saat ini, jadi tidak mendesak); KEU/DSH cuma digerbang `company.auth` generik (staf PT manapun yang login bisa lihat), belum ada pembatasan role spesifik untuk laporan keuangan — dicatat sebagai keputusan sementara, bukan diabaikan.

## HPP/COGS dummy untuk kategori Kopi di Laporan Keuangan (2026-09-22)

Menyusul pertanyaan user soal gap HPP di KEU (Fase 11) — dibuatkan data DUMMY (bukan angka asli dari klien) supaya HPP mulai tampil di laporan, dibatasi ke kategori Kopi saja sesuai permintaan (Non-Kopi/Snack sengaja belum, resep asli klien masih menunggu sesi pemetaan sejak awal modul POS).

**Migration**: `ingredients` dapat kolom `cost_per_unit` (default 0). **Seeder baru** `RecipeDummySeeder` (didaftarkan di `DatabaseSeeder`, terpisah dari `ProductCatalogSeeder` supaya gampang diganti kalau data asli klien datang) — isi biaya dummy 4 bahan (Kopi Bubuk Rp150/gram, Susu UHT Rp15/ml, Gula Aren Cair Rp40/ml, Cup 16oz Rp800/pcs) + resep dummy 4 produk Kopi (Kopi Hitam, Kopi Susu Gula Aren, Cappuccino, Kopi Susu Original).

**`KeuReportService::calculateCogs()`** — dihitung dari resep (`product_ingredients`) diterapkan ke `order_items` PADA PERIODE terkait, bukan dari histori `stock_movements` — sengaja begitu supaya tetap benar untuk order LAMA yang sudah ada sebelum resep dummy ini di-seed (`stock_movements` histori tidak akan pernah punya baris untuk order-order lama itu, karena `product_ingredients` memang kosong waktu order itu terjadi).

**Verifikasi**: order uji 2× Kopi Susu Gula Aren (15g×150 + 120ml×15 + 20ml×40 + 1pcs×800 = Rp5.650/unit × 2 = Rp11.300) dikonfirmasi cocok persis dengan angka HPP yang tampil di laporan; ditambah 1 order Teh Manis (non-Kopi, tanpa resep) dikonfirmasi menyumbang HPP Rp0 tanpa error — produk tanpa resep memang belum ada datanya, bukan bug. `npm run build` sukses. Data uji dibersihkan.

## Fase 12 DSH — Dashboard & Analitik (2026-09-21) — PENUTUP ROADMAP 12 FASE

Fase terakhir dari roadmap besar yang disusun 2026-09-21 (STK→SCM→SDM→Login Staf→KAS→KEU→DSH). Sesuai keputusan sesi perencanaan: **tetap polling** (konsisten dengan Keputusan Arsitektur POS yang sudah dikunci — bukan WebSocket/Laravel Reverb meski rancangan awal sempat menyebutnya), **tidak ada tabel baru** — murni agregasi read-only lintas SEMUA modul yang sudah dibangun (POS, SCM, KAS). Dev-tool tanpa auth (`/dsh/dev/dashboard`), sama pola dengan KEU (Holding/Owner belum punya login sungguhan).

**`App\Services\Dsh\DashboardService`**: penjualan hari ini, **cuaca vs pendapatan** (untuk tiap order 30 hari terakhir, dicari status cuaca terakhir yang berlaku sebelum `created_at`-nya dari `weather_logs`, dikelompokkan & dirata-rata — bukan query SQL tunggal, tapi loop PHP karena volume data pilot kecil), rekap setoran kas per status, dan pantau pipeline SCM (jumlah item per status di tiap tahap: PO/batch produksi/packing/pengiriman).

**Polling client-side** — pola disalin persis dari `Antrian.jsx` yang sudah ada (`useEffect` + `setInterval` + `router.reload({ only: [...] })`), interval 10 detik.

**Verifikasi paling teliti sejauh ini untuk logika agregasi**: skenario cuaca-vs-pendapatan disusun terkontrol (2 weather_log + 3 order di jam berbeda), lalu **hasil silang-dicocokkan manual lewat query SQL langsung** — ternyata rata-rata bucket "normal" (28.500) itu benar mencakup 5 order riil lama dari sesi POS 13 September (id 8,9,10,11,14 — order yang sama yang sempat dicatat di memory project sebagai "bukan dari script test manapun") ditambah 1 order uji baru, sementara bucket "hujan" (rata-rata 25.000, 2 order) persis cocok dengan perhitungan manual dari 2 order uji yang sengaja ditaruh setelah weather_log kedua. Ini mengonfirmasi logika pencarian "status cuaca terakhir sebelum order dibuat" bekerja benar, bukan cuma kebetulan angkanya masuk akal. `npm run build` sukses. Data uji dibersihkan; 5 order riil lama (id 8,9,10,11,14) dan seluruh data pilot lain tidak disentuh.

---

## 🎉 ROADMAP 12 FASE SELESAI (2026-09-21)

Seluruh rencana besar yang disusun di awal sesi ini — STK (Fase 1), SCM (Fase 2-6), Login Staf Non-Kasir (Fase 8), SDM (Fase 7+9), KAS (Fase 10), KEU (Fase 11), DSH (Fase 12) — sudah lengkap dan terverifikasi end-to-end satu per satu. Digabung dengan modul POS yang sudah selesai sebelumnya (12 fase POS tersendiri), ini artinya **seluruh 10 modul Fase 1 ERP sesuai Rancangan Sistem** (POS, STK, SCM, KAS, ABS, Penggajian Dasar, KEU, SDM, DSH, Notifikasi — yang terakhir sudah disesuaikan jadi manual via dashboard di rancangan final) **sudah bisa dites utuh oleh klien**, sesuai target yang disepakati di awal sesi perencanaan.

Yang masih tersisa sebagai keterbatasan/gap yang disengaja (bukan bug, sudah dicatat di masing-masing entri fase di atas): admin_pusat/manajer_holding/owner belum punya login sungguhan (semua modul mereka tetap dev-tool tanpa auth), tidak ada HPP/COGS bahan baku di KEU, retur "kelebihan_stok" tidak ada tracking detail sebagai `shipments`, `qc_gagal` tidak ada alur rework, dan beberapa Fase 2 ERP item (Penggajian Lanjutan, Laporan Keuangan Lanjutan, Audit Trail, Analisa Cuaca Lanjutan, GEO) belum digarap sama sekali.

## Fase 11 KEU — Laporan Keuangan (2026-09-21)

Sesuai keputusan sesi perencanaan besar ("laporan sederhana, bukan sistem akuntansi debit-kredit") — **tidak ada tabel baru sama sekali**, murni agregasi read-only dari tabel modul lain (`orders`, `expenses`, `payslips`, `cash_handovers`). Dev-tool tanpa auth (`/keu/dev/report`), sama pola dengan SDM/KAS.

**Keterbatasan yang disengaja dibiarkan terbuka**: tidak ada HPP/COGS — `ingredients` tidak punya kolom biaya per satuan sama sekali di skema manapun sejauh ini, jadi PT Produksi/Packing/Pengiriman di laporan ini cuma tampil biaya payroll-nya, bukan biaya bahan baku/produksi riil. Menambah costing penuh butuh perluasan skema tersendiri (di luar cakupan "laporan sederhana" yang disepakati) — dicatat sebagai gap terbuka, bukan diselesaikan sekarang.

**`App\Services\Keu\KeuReportService`**: `buildForCompany()` (pendapatan dari `orders` khusus PT Penjualan — PT lain tidak generate pendapatan langsung dalam skema saat ini — beban operasional dari `expenses`, beban payroll dari `payslips` PT manapun, kas dikonfirmasi lunas dari `cash_handovers`), `buildConsolidated()` (jumlah semua PT non-Holding, supaya PT Holding tidak dobel-hitung dirinya sendiri).

**Verifikasi**: end-to-end lewat data uji terkontrol di bulan sintetis (Januari 2020, jauh dari data pilot asli supaya tidak bentrok) — 1 order (Rp50.000), 1 expense (Rp10.000), 1 payslip (Rp20.000), 1 cash handover lunas (Rp40.000) disisipkan, laporan dikonfirmasi menghitung tepat: pendapatan 50.000, beban operasional 10.000, beban payroll 20.000, laba bersih 20.000, kas terkonfirmasi 40.000 — dan rekap konsolidasi Holding cocok (karena cuma PT Penjualan yang punya data). Date-scoping dites eksplisit: bulan lain (Februari 2020) dikonfirmasi menunjukkan nol, tidak ada kebocoran data lintas periode. `npm run build` sukses. Data uji dibersihkan.

## Fase 10 KAS — Setoran Kas (2026-09-21)

Modul baru, skema dirancang saat implementasi (belum ada di ERD_Skema_Database_STK_SCM_SDM_v1.md — KAS memang belum dirancang detail sebelumnya, cuma disepakati garis besarnya di sesi perencanaan: 1 handover bisa mencakup banyak shift, Admin Pusat yang menandai Lunas).

**Tabel baru**: `cash_handovers` (outlet_id, spv_id, total_kas_fisik, status enum `diambil`→`disetor`→`lunas`, taken_at/deposited_at/confirmed_at) + pivot `cash_handover_shifts` (1 handover bisa cakup banyak shift, 1 shift cuma boleh masuk 1 handover — dijaga `unique` di kolom shift_id pivot).

**3 tahap sesuai alur nyata di dokumen Rancangan** (beda dari asumsi awal 2 status): `diambil` (SPV hitung fisik di outlet, pilih shift-shift tertutup yang belum diambil) → `disetor` (SPV setor ke bank, aksi terpisah karena secara nyata ini kunjungan/momen berbeda) → `lunas` (Admin Pusat konfirmasi MANUAL, bukan webhook otomatis — sesuai penyesuaian rancangan final 08 Agustus).

**Terintegrasi ke SPV Regional yang sudah ada** (bukan dev-tool baru) — 2 aksi baru di `SpvController` (`takeHandover`, `markHandoverDeposited`) di bawah `spv.active`, data baru (`closedShiftsAwaitingHandover`, `myHandovers`) ditambahkan ke `SpvPanelData` yang sudah ada. **Sengaja cuma ditaruh di `SpvDashboard.jsx` (halaman penuh), TIDAK di `SpvOverlay.jsx`** (dialog ringkas) — beda dari pola PO/Retur approval Fase 2/6 yang dimirror ke kedua tempat, karena form pilih-shift + input nominal ini lebih kompleks daripada tombol setuju/tolak sederhana. Konfirmasi "Lunas" tetap dev-tool (`/kas/dev/handovers`) karena admin_pusat masih belum punya login sungguhan (temuan yang sama dari Fase 7).

**Catatan**: aksi lama `SpvController::takeSetoran` ("Ambil Total Setoran" — pesan info untuk shift yang MASIH BERJALAN, tidak menulis apa pun ke DB) dibiarkan tidak disentuh — beda scope dari cash_handovers yang baru (yang beroperasi di shift yang SUDAH ditutup). Kedua fitur ini tumpang tindih secara konsep tapi tidak konflik data; potensi pembersihan/konsolidasi UI di masa depan, tidak mendesak untuk MVP.

**Verifikasi**: end-to-end penuh — shift tertutup dummy dibuat, SPV Regional (login sungguhan) mengambil handover darinya, percobaan ambil ulang shift yang sama ditolak (constraint unique + query check bekerja), tandai disetor, dev-tool Admin menampilkan & mengonfirmasi lunas, dan 1 guard eksplisit lagi (coba konfirmasi handover yang MASIH `diambil`, belum `disetor`) dikonfirmasi ditolak tanpa mengubah status. `npm run build` sukses. Semua data uji dibersihkan; shift id=1 asli (`berjalan`) dikonfirmasi tidak tersentuh.

## Fase 9 SDM — Penggajian Dasar (2026-09-21)

Penutup modul SDM (Fase 7+9). Sama seperti Fase 7, tetap dev-tool tanpa auth (`admin_pusat` belum punya login sungguhan — lihat koreksi roadmap di Fase 7).

**Penggajian Dasar sengaja sederhana** — gaji pokok flat dari `employees.base_salary`, TIDAK ada proration/lembur/potongan (itu baru "Penggajian Lanjutan" Fase 2 ERP nanti). `total_shift_hadir` tetap dihitung & disimpan untuk keperluan laporan/referensi, tapi belum mempengaruhi `total_gaji` — keputusan diambil karena `employees` tidak punya kolom tarif harian/jam sebagai dasar proration yang defensif.

**`App\Services\Sdm\PayrollService`**: `generate()` idempoten selama periode masih `draft` — bisa dijalankan ulang untuk refresh angka kalau ada data kehadiran baru (pakai `updateOrCreate` per employee), ditolak begitu periode `final`. Kehadiran dihitung sebagai **jumlah HARI unik** dengan minimal 1 `attendance_logs` dalam bulan itu (bukan jumlah baris log mentah — 1 orang bisa absen berkali-kali sehari), dicocokkan ke company lewat `attendance_logs.company_id` ATAU `outlet.company_id` (supaya kasir yang juga terdaftar sebagai employee ikut terhitung benar).

**Bug ditemukan & diperbaiki saat verifikasi**: `count()` setelah `distinct()` dikombinasi dengan `selectRaw('DATE(verified_at) as attended_date')` gagal dengan SQL error "Unknown column 'attended_date'" — count() aggregate Laravel membuat query terpisah yang tidak mengenal alias dari select yang dibuang, bukan referensi ke situ. Diperbaiki dengan `->distinct()->count(DB::raw('DATE(verified_at)'))` langsung (tanpa selectRaw terpisah).

**Verifikasi**: end-to-end via curl — 3 attendance_logs disisipkan (2 hari unik + 1 baris duplikat di hari yang sama) → generate menghasilkan `total_shift_hadir=2` (bukan 3, bug di atas ketahuan justru dari sini), tambah 1 hari lagi → re-generate refresh jadi 3 (idempotensi terkonfirmasi), finalize → status `final`, lalu 2 guard eksplisit dikonfirmasi menolak (generate ulang pada periode final, finalize ulang pada periode yang sudah final) — keduanya tidak mengubah apa pun di DB. `npm run build` sukses. Data uji dibersihkan.

**Modul SDM (Fase 7+9) selesai.**

## Fase 8 — Login + absensi sungguhan staf non-kasir, retrofit Fase 3-6 (2026-09-21)

Fase terbesar sejauh ini di luar POS awal — mengganti semua dropdown pilih-user di dev-tool SCM (Fase 3-6) dengan sesi login sungguhan, sekaligus bikin infrastruktur absensi untuk staf non-kasir (PT Produksi/Packing/Pengiriman) yang belum pernah ada sebelumnya.

**Login staf, 2 langkah (bukan 4 seperti kasir POS)** — kredensial personal (bukan shared-daily seperti kasir, karena identitas sudah pasti dari usernamenya sendiri, sama seperti pola SPV Regional) → verifikasi wajah (reuse penuh infrastruktur `FaceCapture`/`FaceRecognitionService`/`FaceEnrollment` dari POS, tidak ada kode baru untuk face recognition itu sendiri) → `Auth::login()` + catat `AttendanceLog` (`company_id` terisi, bukan `outlet_id`). **Sengaja pakai guard Auth yang SAMA dengan kasir** (bukan sesi terpisah seperti `spv_session.*`) — beda dari SPV Regional yang butuh sesi terpisah supaya oversight tidak mengganggu kasir aktif di device outlet yang SAMA; staf PT lain beroperasi dari device fisik yang benar-benar berbeda (fasilitas produksi/packing/pengiriman, bukan booth outlet), jadi risiko tabrakan sesi itu tidak relevan.

**Device provisioning per-PT**: `device_provisionings` diperluas sama seperti `attendance_logs` dulu (`outlet_id` jadi nullable, tambah `company_id` nullable, validasi "salah satu wajib" di level model `booted()`/`creating`, BUKAN CHECK constraint — pelajaran dari migration Fase 0). Command baru `pos:provision-company-device {company}`.

**Middleware baru**: `company.device.provisioned` (varian `device.provisioned` — beda penting: versi outlet bisa hardcode ke outlet pilot tunggal via `ResolvesCurrentOutlet`, versi company BENERAN perlu membedakan PT mana lewat `request->attributes`, karena ada banyak PT sekaligus), `company.auth` (varian `pos.auth`, cukup `Auth::check()`). Trait baru `AuthorizesCompanyRole::ensureCompanyRole()` dipakai tiap controller SCM untuk memastikan user yang login benar-benar punya role yang sesuai (dites: SPV Produksi mencoba aksi Packing → 403, packing order TIDAK ikut terbuat).

**Retrofit Fase 3-6**: `ProductionBatchController`/`PackingOrderController`/`ShipmentController`/`ReturnRequestController` — parameter `produced_by`/`packed_by`/`qc_by`/`shipped_by` yang dulu dropdown dihapus semua, diganti `Auth::user()`. Halaman React terkait juga dibersihkan dari UI dropdown-nya. Path & nama route (`scm.dev.*`) SENGAJA dipertahankan (cuma middleware yang berubah) untuk menghindari churn. Halaman baru `Staff/Home.jsx` jadi landing page setelah login, menampilkan link ke modul sesuai role user (Produksi/Packing/Pengiriman).

**Koreksi kecil**: Manajemen Pegawai (Fase 7) SENGAJA tidak ikut di-retrofit — scope Fase 8 dari awal cuma SPV Produksi/Packing/Pengiriman, admin_pusat/manajer_holding/owner belum masuk cakupan ini.

**Verifikasi paling menyeluruh sejauh ini**: akses tanpa device token → 404; device token valid tapi belum login → redirect ke `staff.login`; login penuh (kredensial + wajah sintetis yang di-enroll sendiri) → `AttendanceLog` tercatat dengan `company_id` benar (bukan `outlet_id`); aksi produksi (start/finish) dikonfirmasi memakai `Auth::user()` sungguhan (`produced_by` di DB cocok dengan user yang login, TANPA parameter dikirim dari client); role guard dites eksplisit — SPV Produksi mencoba route Packing dapat 403 dan tidak ada row yang ke-create; logout dikonfirmasi benar-benar mengakhiri sesi. Regresi: login kasir POS (4-step, guard lama) dan `pos:provision-device` (outlet) dikonfirmasi tetap jalan normal, tidak kena efek samping. `npm run build` sukses. Data uji dibersihkan.

## Fase 7 SDM — Manajemen data pegawai (2026-09-21)

**Koreksi terhadap roadmap awal**: waktu roadmap 12 fase disusun, Fase 7 ditulis "Role Pusat/Admin sudah ada, real" (beda dari dev-tool tanpa auth di Fase 3-6). Ternyata keliru — dicek ulang, role `admin_pusat` di POS TIDAK PERNAH punya jalur login sungguhan sama sekali (`AuthController::verifyCredential` cuma punya 2 cabang: SPV Regional & kasir); `admin_pusat` selama ini cuma dipakai sebagai lookup role untuk stamp `approved_by` (lihat `DeliveryInvoiceController::approve()`), bukan sesi login nyata. Jadi Fase 7 ini **tetap dev-tool tanpa auth**, sama pola dengan Fase 3-6 SCM — bukan penyimpangan dari rencana, tapi koreksi fakta yang baru ketahuan pas mau implementasi.

Modul baru dengan namespace routing sendiri (`routes/sdm.php`, `App\Http\Controllers\Sdm\EmployeeController`) — bukan ditumpuk ke `Scm`, karena SDM memang modul terpisah sesuai roadmap besar (KAS/KEU/DSH nanti juga dapat namespace routing sendiri-sendiri).

**Dev tool** (`/sdm/dev/employees`): tambah pegawai (assign user yang sudah ada + PT + jenis kepegawaian + gaji pokok + tanggal bergabung — satu user cuma bisa jadi 1 employee, dijaga `unique:employees,user_id`), dan edit inline (jenis kepegawaian/gaji/status aktif-nonaktif) per baris pegawai.

**Verifikasi**: end-to-end via curl — tambah pegawai berhasil, percobaan duplikat user yang sama ditolak validasi (422), update gaji+status tersimpan benar, dan user yang sudah jadi pegawai otomatis hilang dari daftar "availableUsers" di request berikutnya. `npm run build` sukses. Data uji dibersihkan.

## Fase 6 SCM — Retur (barang rusak / kelebihan stok) (2026-09-21)

Penutup modul SCM (Fase 1-6 selesai semua). Beda dari Fase 3-5 (semua dev-tool, tanpa auth) — retur **dimulai dari kasir** yang login sungguhan, jadi terintegrasi ke 3 permukaan yang sudah ada sekaligus: tab baru "Retur" di Dashboard kasir (POS), approval SPV Regional lewat infrastruktur yang sudah ada (`SpvPanelData`/`SpvDashboard`/`SpvOverlay`, pola sama Fase 2), dan dev-tool baru `/scm/dev/retur` untuk penyelesaian oleh PT Pengiriman/Produksi (belum ada login, pola sama Fase 3-5).

**2 gap ditemukan & diperbaiki di skema sebelum implementasi** (migration kecil, pola sama seperti gap `masuk_manual` yang ditemukan pas Fase 6 POS dulu): skema awal `return_requests` (ERD Bagian 4.6) tidak punya kolom `note` (kasir tidak bisa jelaskan APA yang diretur) dan tidak punya status `ditolak` (padahal klaim retur yang keliru dari outlet itu skenario wajar, dan `cancellation_requests`/`purchase_orders` lain di sistem ini sudah punya jalur tolak). Dua-duanya ditambahkan.

**2 tipe retur, 2 alur penyelesaian beda** (`App\Services\Scm\ReturnRequestService`) — `kelebihan_stok`: diajukan → disetujui_spv → **diambil_pengiriman** (PT Pengiriman ambil fisik) → selesai. `barang_rusak`: diajukan → disetujui_spv → **selesai langsung** (PT Produksi proses, tanpa tahap pengambilan — dokumen sumber tidak menyebut PT Pengiriman terlibat untuk kasus ini). `complete()` di service punya guard status yang beda tergantung type — dites eksplisit lewat curl bahwa mencoba `pickup()` pada retur `barang_rusak` ditolak (tahap itu memang tidak berlaku untuk tipe itu).

**Verifikasi**: end-to-end penuh — 3 retur diajukan sebagai kasir sungguhan (reuse chain login Fase 5: kredensial+face+checklist), SPV Regional approve 2 & reject 1, lalu dev-tool SCM: kelebihan_stok lewat pickup→complete, barang_rusak langsung complete (skip pickup), dan 2 guard eksplisit dikonfirmasi menolak aksi yang salah (pickup pada tipe barang_rusak, complete pada retur yang sudah ditolak) — status DB tidak berubah di kedua kasus itu. `npm run build` sukses. Data uji dibersihkan.

**Dengan ini, modul SCM (STK Fase 1 + SCM Fase 2-6) selesai penuh** — siap lanjut ke SDM (Fase 7).

## Fase 5 SCM — Pengiriman + link ke delivery invoice outlet (2026-09-21)

Penutup rantai SCM Fase 1-5: packing order yang lolos QC sekarang bisa dikirim (dev-tool `/scm/dev/shipment`, pola sama Fase 3/4), dan begitu sampai outlet, kasir bisa konfirmasi lewat form invoice pengiriman yang **sudah ada dari modul POS** — bukan bikin form baru, form lama diperluas.

**Backend SCM**: `App\Services\Scm\ShipmentService` — `dispatch()` (dari packing order `qc_lolos`, langsung mulai berstatus `dalam_perjalanan` — status `menunggu_pickup` sengaja tidak dipakai jalur dev-tool ini karena pengambilan & pencatatan terjadi di momen yang sama, tapi tetap ada di enum untuk kebutuhan tracking lebih detail nanti), `markDelivered()` (→ `terkirim`). Packing order induk ditandai `handover_pengiriman` saat dispatch.

**Sambungan ke POS (bukan modul baru)**: `delivery_invoices` (POS, sudah ada) sekarang punya `shipment_id` terisi. `DashboardController` POS nambah `incomingShipments` (shipment `terkirim` ke outlet ini, belum ada invoice) — dipakai form Invoice Pengiriman di Dashboard kasir untuk **isi-otomatis opsional** (pilih dari dropdown → invoice_no & qty per bahan otomatis terisi dari packing order, tetap bisa diedit staf, mengikuti pola lama "staf hitung ulang stok real"). Titik akhir SELURUH pipeline SCM: `DeliveryInvoiceController::approve()` — kalau invoice ini tertaut shipment, PO induk (lewat shipment→packingOrder→productionBatch→purchaseOrder) ditandai **`diterima`**, status akhir dari siklus draft→...→diterima yang dimulai sejak Fase 1.

**Verifikasi**: end-to-end paling lengkap sejauh ini — bukan cuma dev-tool SCM, tapi nyambung ke **login kasir sungguhan** (kredensial harian + pilih kasir + face recognition pakai embedding asli Rangga yang sudah ter-enroll dari POS + checklist), lalu store+approve delivery invoice dengan shipment_id terisi, dikonfirmasi PO maju ke `diterima` dan stok outlet bertambah benar. Regresi dicek juga: invoice manual TANPA shipment_id (jalur lama sebelum SCM ada) dikonfirmasi tetap jalan normal, tidak kena efek samping dari kode baru. `npm run build` sukses. Semua data uji (PO, batch, packing order, shipment, delivery invoice, attendance log kasir) dibersihkan; shift id=1 asli & data pilot lain tidak disentuh.

**Dengan ini, seluruh pipeline SCM (Fase 1-5) sudah utuh dan bisa dites end-to-end: stok menipis → auto PO → approval SPV Regional → produksi → packing+QC → pengiriman → konfirmasi outlet.**

## Fase 4 SCM — Packing & QC, dev-tool SPV Packing (2026-09-21)

Menyusul Fase 3 — batch produksi yang sudah `selesai` sekarang bisa dikemas dan lolos QC lewat dev-tool `/scm/dev/packing` (pola sama persis dengan Fase 3: publik tanpa auth, SPV Packing belum punya login sungguhan).

**3 aksi (bukan 2 seperti Fase 3)** — dipecah lebih detail karena QC memang tanggung jawab yang beda momen dari packing fisik, bukan sekadar penyederhanaan berlebihan: `start()` (klaim batch, `packing_orders` status `menunggu`), `pack()` (isi qty hasil kemas per bahan — boleh beda dari qty hasil produksi, mis. ada packaging loss — status → `dikemas`), `qc()` (lolos/gagal + catatan opsional). **PO induk baru maju ke status `dikemas` kalau QC lolos** — QC gagal berhenti di situ, tidak ada alur rework otomatis (belum diminta dokumen manapun, dicatat sebagai keterbatasan yang disengaja, sama seperti pola "belum ada alur reject/revisi" di delivery invoice POS).

**Verifikasi**: end-to-end via curl — start→pack (dengan qty sengaja dikurangi dari hasil produksi, simulasi packaging loss 17500→17000)→QC lolos, dikonfirmasi lewat query DB: status packing_order berubah tepat di tiap tahap, PO induk baru berubah ke `dikemas` SETELAH QC lolos (bukan saat packing selesai), dan percobaan QC ulang pada packing order yang sudah di-QC dikonfirmasi ditolak (status tidak berubah lagi). `npm run build` sukses. Data uji dibersihkan; struktur permanen (companies, user_company_roles dari Fase 3) tidak disentuh.

## Fase 3 SCM — Production batch, dev-tool SPV Produksi (2026-09-21)

**Struktur 4 PT non-Penjualan akhirnya dibuat permanen** — sebelumnya cuma dibuat sementara untuk verifikasi Fase 1/2 lalu dihapus lagi. `CompanyStructureSeeder` baru (didaftarkan di `DatabaseSeeder`) membuat PT Holding/Produksi/Packing/Pengiriman + 1 user placeholder per PT (SPV Produksi/Packing/Pengiriman, password `password`, mengikuti pola `PilotOutletSeeder`) — dipakai lintas Fase 3-5 SCM sampai login sungguhan dibangun di Fase 8. Juga: `pos:assign-company-role` artisan command baru (pengganti sementara panel admin, pola sama seperti `pos:provision-device`/`stk:set-threshold`).

**Backend**: `App\Services\Scm\ProductionBatchService` — `start()` bikin `production_batches` dari PO `disetujui_spv` (menolak kalau PO belum disetujui atau sudah punya batch), set PO → `diproses_produksi`; `finish()` catat `production_batch_items`, tambah `warehouse_stocks` PT Produksi + `warehouse_stock_movements` (type `produksi_masuk`) — qty hasil produksi BOLEH beda dari qty yang diminta/disetujui (operator input manual saat selesai, bukan auto-copy dari PO). PO tetap di status `diproses_produksi` setelah batch selesai — belum maju ke `dikemas` karena itu baru terjadi di Fase 4 (packing_order dibuat).

**Dev tool** (`/scm/dev/production`, publik tanpa auth — sama pola dengan `pos/dev/enroll-face`, karena SPV Produksi belum punya login): 3 seksi — PO siap diproduksi (pilih SPV + mulai), batch sedang diproses (isi qty hasil produksi per bahan, form pre-filled dari qty PO tapi editable), riwayat 10 batch selesai terakhir.

**Verifikasi**: end-to-end lewat curl (GET halaman, POST start, POST finish dengan qty sengaja berbeda dari yang diminta 20000/disetujui 18000→17500), dikonfirmasi lewat query DB langsung: PO status berubah tepat waktu, batch status siklus diproses→selesai, `warehouse_stocks`/`warehouse_stock_movements` bertambah sesuai qty aktual (bukan qty PO), dan percobaan finish batch yang sudah selesai dikonfirmasi ditolak (RuntimeException tertangkap, stok TIDAK dobel-tambah). `npm run build` sukses. Data uji (PO, batch, item, warehouse stock) dibersihkan; struktur permanen (5 companies, 3 user_company_roles) dibiarkan.

## Fase 2 SCM — Approval PO oleh SPV Regional (2026-09-21)

Menyusul Fase 1 (job auto-order STK) — PO yang dibuat sistem sekarang bisa disetujui/ditolak SPV Regional, memakai infrastruktur SPV yang sudah ada dari POS (sesi terpisah `spv_session.*`, bukan `Auth::login()`).

**Perubahan status PO otomatis**: `AutoOrderGenerator` (Fase 1) diperbaiki — PO hasil auto-order sekarang langsung berstatus `menunggu_approval_spv` (bukan `draft`), karena jalur otomatis tidak punya langkah "submit" manusia terpisah; `draft` direservasi untuk PO manual yang SPV susun sendiri (belum dibangun).

**Backend**: `SpvPanelData::build()` (dipakai bersama oleh halaman `SpvDashboard.jsx` dan overlay `SpvOverlay.jsx` lewat Inertia shared props — pola yang sama persis dengan `pendingCancellations`) diperluas dengan `pendingPurchaseOrders` (PO `menunggu_approval_spv` milik outlet, di-eager-load dengan nama & satuan bahan). `PurchaseOrderController::approve()`/`reject()` baru, mengikuti pola `QueueController::approveCancellation()` — approve menerima `items[]` opsional untuk merevisi `qty_disetujui` per item (default ke `qty_diminta` kalau tidak direvisi, sesuai kemampuan "SPV bisa merevisi jumlah" di ERD), `approved_by` diisi dari sesi SPV aktif. Route baru di bawah middleware `spv.active`.

**Frontend**: komponen baru `PurchaseOrderApprovalList.jsx` (dipakai di kedua tempat — halaman & overlay — beda dari pola duplikasi section pendingCancellations yang lama, karena section ini butuh state lokal per-item untuk input qty revisi, jadi diekstrak jadi komponen bersama alih-alih disalin dua kali).

**Verifikasi**: end-to-end lewat curl asli (bukan cuma cek command jalan) — login SPV penuh (kredensial + face recognition pakai descriptor sintetis yang di-enroll sendiri untuk sesi tes, pola yang sama seperti Fase 4/5 POS), GET halaman SPV dashboard dikonfirmasi menampilkan 2 PO test dengan nama & satuan bahan yang benar, approve dengan revisi qty (18000 dari 20000 diminta) dikonfirmasi tersimpan benar di DB dan item lain yang tidak direvisi default ke qty_diminta, reject dikonfirmasi mengubah status tanpa mengisi qty_disetujui, dan re-approve PO yang sudah resolved dikonfirmasi no-op (idempotent). Build frontend (`npm run build`) sukses tanpa error, mengonfirmasi komponen baru ter-bundle benar. Data uji (PO, item, face enrollment sintetis) dibersihkan; shift id=1 (real, `berjalan`) dan data pilot lain tidak disentuh.

## Fase 1 STK — Job scheduler auto-order (2026-09-21)

Modul pertama menyusul POS: dimulai setelah sesi perencanaan menyeluruh (roadmap 12 fase untuk STK+SCM+SDM+Penggajian+KAS+KEU+DSH, lihat `docs/ERD_Skema_Database_STK_SCM_SDM_v1.md` untuk skema lengkapnya, dibuat & diverifikasi sebelum fase ini dimulai).

`App\Services\Stk\AutoOrderGenerator` — bandingkan `ingredient_stocks.current_stock` tiap outlet terhadap `stock_thresholds.min_qty`; kalau di bawah batas dan belum ada PO aktif untuk kombinasi outlet+ingredient itu (status bukan `diterima`/`ditolak_spv`), buat/tambahkan item ke draft `purchase_orders` (`source=auto`) dengan `qty_diminta = par_qty - current_stock` (pola par-level, bukan jumlah tetap — sesuai keputusan yang diambil saat perancangan skema). PO number format `PO-YYYYMMDD-NNNN`, urut per hari.

Dua artisan command baru (pola sama seperti `pos:generate-daily-credential`/`pos:provision-device` — command sebagai pengganti sementara panel admin Pusat yang belum dibangun):
- `stk:check-auto-order` — jalankan pengecekan, dipanggil scheduler tiap 15 menit (`routes/console.php`, `Schedule::command(...)->everyFifteenMinutes()`).
- `stk:set-threshold {outlet} {ingredient} {min} {par}` — set batas minimum & target par-level per outlet+bahan; menolak kalau `par <= min` (auto-order tidak akan pernah mengisi di atas batas minimum kalau dibiarkan).

Diverifikasi end-to-end lewat kombinasi artisan command + query DB langsung (bukan cuma smoke test): stok di bawah minimum → PO dibuat dengan qty benar (par−current); jalan lagi selagi PO masih aktif → tidak duplikat; PO ditandai `diterima` → trigger baru berhasil muncul lagi; stok di atas minimum → di-skip; stok sebagian (bukan nol) → qty_diminta dihitung benar dari sisa ke par-level. Data uji dibersihkan setelahnya (kembali ke 0 baris `purchase_orders`/`stock_thresholds`/`ingredient_stocks`).

## Restrukturisasi login: SPV bisa masuk dari depan (2026-09-13)

User mengamati Login SPV cuma bisa diakses lewat overlay di dalam Transaksi (setelah kasir login duluan) dan mengusulkan SPV bisa login dari layar depan langsung. Didiskusikan dulu sebelum eksekusi — dicek fakta bahwa ini memang **batasan arsitektur nyata**: route `spv/credential`, `spv/face`, dll ternyata ada di dalam grup middleware `pos.auth`, jadi secara teknis SPV memang tidak bisa login sebelum ada kasir yang Auth login. Backup diambil dulu (`_backups/2026-09-13-login-restructure/`).

**Flow baru** — urutan step Login dibalik total:
1. **Step "credential" jadi yang PERTAMA** (bukan lagi "Pilih Kasir") — cuma form username+password, tanpa tahu role-nya dulu.
2. **Backend deteksi role dari kredensial itu sendiri** (`AuthController::verifyCredential`): dicek dulu apakah cocok akun personal SPV (`users.password` + `UserOutletRole` role=`spv_regional` di outlet ini) — kalau cocok, identitas sudah pasti, LANGSUNG ke step "Verifikasi Wajah" (skip pilih nama). Kalau tidak, dicek sebagai kredensial harian kasir (shared satu outlet) — kalau cocok, lanjut ke step "Pilih Kasir" (baru di sini nama-nama kasir ditampilkan, setelah kredensial terverifikasi — bukan sebelum, alasan keamanan: staff roster tidak lagi terekspos ke publik sebelum ada yang login).
3. Step "Pilih Kasir" & "Verifikasi Wajah" & "Checklist" tetap ada persis seperti sebelumnya untuk role kasir, cuma urutannya sekarang setelah credential, bukan sebelum.
4. **SPV yang berhasil verifikasi wajah TIDAK lewat Auth::login()** — tetap pakai sesi terpisah `spv_session.*` (konsisten dengan yang sudah ada), lalu diarahkan ke **halaman baru `Pos/SpvDashboard.jsx`** (`GET /pos/spv`, route baru `pos.spv.dashboard`) — halaman mandiri (bukan modal) yang menampilkan hal yang sama dengan panel overlay lama (rekap shift, ambil setoran, setujui/tolak pembatalan).
5. **Tombol "Login SPV" di dalam Transaksi (overlay) TETAP ADA, tidak dihapus** — skenario itu beda (supervisor numpang cek sebentar di sesi kasir yang aktif), dua pintu ini sama-sama berujung ke session key `spv_session.*` yang sama sehingga tidak saling konflik.

**Perubahan route** (`routes/pos.php`): `spv/credential`, `spv/face`, `spv/logout`, `spv/setoran`, dan approve/reject pembatalan dipindah **keluar** dari grup `pos.auth` — cuma butuh `device.provisioned` (+ `spv.active` khusus untuk setoran/approve/reject). Ini aman untuk flow overlay lama karena middleware grouping tidak mengubah apa pun untuk request yang kebetulan sudah Auth-login sebagai kasir. Route baru: `GET /pos/spv/restart` untuk `AuthController::restart()` (reset total ke step credential — dipakai dari step "Pilih Kasir" atau step wajah versi SPV yang tidak punya step "pilih" untuk kembali).

Verifikasi lewat Playwright: (1) kasir front-door — credential→pilih Rangga→wajah→checklist→sampai Transaksi, semua step heading terkonfirmasi benar; (2) SPV front-door — credential terdeteksi role SPV, langsung ke step wajah (skip Pilih Kasir), pesan error "wajah belum terdaftar" muncul dengan baik (spv1 belum py enrollment wajah, expected); (3) direct visit `/pos/spv` tanpa sesi SPV aktif redirect ke login (bukan crash); (4) overlay "Login SPV" yang lama di dalam Transaksi tetap berfungsi identik seperti sebelumnya. Nol error console di semua pengujian. Data uji (attendance_logs) dibersihkan; order lama (id 8,9,10,11,14) dikonfirmasi bukan dari sesi tes ini, dibiarkan.

## Audit desain menyeluruh (skill `frontend-design`) + perbaikan 4 temuan (2026-09-13)

Sesuai permintaan user, dijalankan audit menyeluruh semua halaman (19 screenshot) pakai skill resmi `frontend-design` sebagai kerangka kritik — dikonfigurasi eksplisit sebagai audit atas app yang SUDAH production-ready dengan palet/token yang sudah disetujui klien (bukan proposal desain baru dari nol). Backup diambil dulu (`_backups/2026-09-13-design-audit-fixes/`) sebelum eksekusi. 4 temuan, semua diperbaiki:

1. **Label "KONDISI SAAT INI" di Cuaca** — pola huruf-kapital-berjarak yang jadi salah satu ciri khas tampilan generik/template menurut skill. Dihapus `uppercase tracking-wide`, jadi "Kondisi saat ini" biasa.
2. **Tinggi kartu Antrian tidak konsisten** — pesanan multi-item bikin `itemsSummary` wrap 2 baris, kartu jadi lebih tinggi dari yang lain. Diperbaiki dengan `truncate` (+ `min-w-0` di parent flex-nya, wajib supaya truncate bekerja di dalam flex row) — sekarang semua kartu antrian tingginya konsisten (diverifikasi: 90px semua) walau ada pesanan 3 item.
3. **Ruang kosong berlebihan di Dashboard/Closing Stock/Tutup Shift** — kontainer konten dilebarkan (`max-w-xl→2xl` di Dashboard & Closing Stock, `max-w-3xl→4xl` di Tutup Shift). Verifikasi visual lewat fork menemukan ini baru **separuh selesai** — ruang kosong vertikal masih besar. Tutup Shift (konten tetap/tidak bertambah tiap shift) ditambah `justify-center` supaya konten center vertikal. Dashboard & Closing Stock **sengaja TIDAK** diberi vertical-center — keduanya menampilkan list yang terus bertambah sepanjang shift (pengeluaran, invoice, stok bahan); vertical-center di situ justru bikin posisi list "lompat" tiap kali ada item baru ditambahkan, UX lebih buruk daripada dibiarkan top-anchored. Ini trade-off yang disengaja, bukan belum selesai.
4. **Hierarki tipografi datar** — judul section (Ringkasan Shift, Rincian Metode Bayar, Serah Terima Kas Tunai, Catat Pengeluaran Baru, Input Invoice Pengiriman Baru, Riwayat Invoice, Pengeluaran Hari Ini, Sedang Diproses, Siap Diambil, Menunggu Persetujuan Pembatalan, Riwayat Hari Ini) dinaikkan dari `text-sm` ke `text-base` — 11 section title di 3 halaman, konsisten, tidak menyentuh label field biasa (`<Label>`) atau nama item dalam list.

Verifikasi via Playwright: computed `text-transform` label Cuaca (none, bukan uppercase), computed `font-size` judul section (16px, sebelumnya 14px), tinggi 4 kartu Antrian dengan pesanan 3-item (semua 90px, konsisten). Review visual 2 putaran lewat fork terpisah — 2 dari 4 temuan dikonfirmasi PASS penuh (label, truncate), 2 lainnya (lebar kontainer) dikonfirmasi "lebih baik tapi belum genap" sebelum ditambah `justify-center` di Tutup Shift. Data uji dibersihkan tiap putaran; order asli user (id 8-11, bukan dari script manapun di sesi ini) tetap dibiarkan utuh.

## Header contrast fix + tile ikon kategori produk (2026-09-13)

User menyadari tombol outline di header semua halaman terlihat "transparan", dan grid produk di Transaksi tidak ada gambar sama sekali. Didiskusikan dulu (termasuk konsultasi skill `frontend-design` untuk arahan) sebelum eksekusi:

- **Root cause tombol transparan**: `<header>` di semua halaman tidak punya background sendiri (cuma `border-b`), jadi mewarisi `--background` (abu muda) — persis sama dengan `bg-background` milik tombol `variant="outline"`. Diperbaiki dengan menambah `bg-card` (putih, token yang sudah ada) ke SEMUA 6 header (Transaksi, Antrian, Dashboard, Cuaca, ClosingStock, TutupShift) — satu perubahan per halaman, otomatis semua tombol outline di dalamnya langsung kontras.
- **Gambar produk**: diputuskan TIDAK pakai foto dummy/stock acak (klien belum kirim foto asli, foto acak berisiko salah-kesan & terasa aneh nanti pas foto asli masuk). Sebagai gantinya: tile ikon per kategori — Kopi=`CoffeeIcon` (amber, token warna yang sudah dipakai di tempat lain), Non-Kopi=`CupSodaIcon` (primary blue), Snack=`SandwichIcon` (success green). Fallback kategori tak dikenal → `UtensilsIcon` + muted. Ini jujur soal statusnya sebagai placeholder, ringan, dan gampang diganti ke foto asli nanti (tinggal cek `product.imageUrl` kalau suatu saat kolom itu ditambahkan — belum ditambahkan sekarang, masih spekulatif).
- **Bug ditemukan saat verifikasi visual** (lewat fork terpisah): ikon `CookieIcon` untuk Snack tidak legible di ukuran kecil (titik choco-chip-nya hilang, malah mirip stopwatch) — diganti `SandwichIcon`, siluetnya lebih jelas.

Verifikasi via Playwright: `getComputedStyle` header vs body background dikonfirmasi beda (putih vs abu), 3 kategori produk dicek satu-satu icon+warnanya benar tampil, nol error console. Review visual lewat fork terpisah dua kali (sebelum & sesudah fix icon Snack) — dikonfirmasi kontras tombol berhasil di 2 halaman berbeda, dan pendekatan tile-icon dinilai "bukan generic AI placeholder", reuse token warna yang sudah ada (bukan warna baru sembarangan).

## Emoji → lucide-react icons + icon di tombol yang masih polos (2026-09-13)

User menyadari beberapa halaman masih pakai emoji sebagai "ikon" dan beberapa tombol nav sama sekali tanpa ikon. Didiskusikan dulu sebelum eksekusi, disepakati 3 aturan scope:
1. Semua emoji yang berfungsi sebagai ikon UI (bukan konten ekspresif) diganti lucide-react icon, konsisten dengan ikon yang sudah dipakai di app (`TriangleAlertIcon`, `EyeIcon`, dll).
2. Emoji yang sifatnya pesan motivasi/ekspresif (🔥+💪 di overlay checklist Login, ☔ di overlay mulai-hujan Cuaca) **sengaja dibiarkan** — bukan ikon UI, mengubahnya jadi icon formal akan menghilangkan nuansa casual yang memang disengaja sesuai catatan meeting.
3. Tombol kosongan (tanpa ikon sama sekali) **tidak semua** dikasih ikon — cuma yang sering dipakai (nav header, aksi penting) supaya tidak terlalu ramai secara visual.

Emoji fungsional yang diganti: 📺 TV (Antrian + TV Board) → `TvIcon`, 📷 Scan Invoice → `ScanLineIcon`, 📎 foto terlampir → `PaperclipIcon`, 🖨️ Cetak Struk → `PrinterIcon`, 🌧️/☀️ cuaca (Transaksi + Cuaca) → `CloudRainIcon`/`SunIcon`, 🔒 Panel SPV/modal terkunci → `ShieldIcon`/`ShieldCheckIcon`/`LockIcon`, ✓ Tutup Shift → `CheckIcon`, ⚠️ peringatan closing stock → `TriangleAlertIcon`.

Icon baru ditambahkan ke tombol yang sebelumnya polos teks (prioritas nav + aksi sering dipakai, TIDAK semua tombol di app): 7 tombol header Transaksi (Antrian=`ClipboardListIcon`, Dashboard Kasir=`LayoutDashboardIcon`, Closing Stock=`ArchiveIcon`, Tutup Shift=`DoorClosedIcon`, Logout=`LogOutIcon`), tombol "Kembali ke Transaksi" di 5 halaman (`ArrowLeftIcon`, konsisten di semua sub-halaman), aksi Antrian (Tandai Siap=`CheckIcon`, Batalkan=`XIcon`, Sudah Diambil=`CheckCheckIcon`), Bayar (`BanknoteIcon`), Selesaikan Pembayaran (`CircleCheckIcon`), Konfirmasi Tutup Shift (`DoorClosedIcon`). Tombol form yang jelas dari konteksnya (Batal, Masuk, Simpan Pengeluaran, Simpan Closing Stock, Verifikasi Wajah, dll) sengaja dibiarkan teks-only.

Verifikasi via Playwright (8 screenshot lintas halaman) + review visual lewat subagent terpisah: semua icon render proporsional, tidak ada yang pecah/salah ukuran/tumpang tindih teks, alur toggle cuaca & motivasi tetap berfungsi normal, nol error console. Data uji (order/weather_logs/attendance_logs) dibersihkan; ditemukan juga 3 order (id 8-10) yang BUKAN dari script tes sendiri — diverifikasi dulu sebelum diputuskan untuk dibiarkan (kemungkinan aktivitas manual user sendiri di device asli).

## Posisi toast dipindah lagi ke bottom-left + richColors (2026-09-13)

User melaporkan toast top-center kadang masih menutupi nav header di device asli. Root cause: header Transaksi punya 7 tombol dalam satu baris (Cuaca/Antrian/Dashboard/Closing Stock/Tutup Shift/SPV/Logout) — di tablet yang lebih sempit dari viewport 1100px yang dipakai untuk tes, baris tombol itu kemungkinan wrap jadi 2 baris, bikin tinggi header sesungguhnya melebihi offset 92px yang dihitung sebelumnya. Didiskusikan dulu dengan user sebelum eksekusi:
- Dipindah ke `position="bottom-left"` — aman dari tombol "Bayar" (kanan-bawah panel keranjang) dan aman dari nav header (atas), di semua halaman, TIDAK bergantung lebar layar device (beda dengan top-center yang rawan kalau nav wrap).
- Ditambahkan `richColors` (background toast jadi berwarna sesuai jenis — hijau utuh untuk sukses, bukan cuma ikon hijau di atas putih) untuk mengkompensasi posisi pojok yang secara alami kurang "kena mata" dibanding tengah-atas.
- User eksplisit skip saran getar (`navigator.vibrate`) — dianggap berlebihan untuk kebutuhan sekarang.

Verifikasi via Playwright: toast bounding box (x=24,y=822 di viewport 1100×900) dikonfirmasi tidak overlap header maupun tombol Bayar, background color toast sukses terkonfirmasi berubah jadi hijau muda (richColors aktif), nol error console.

## Optimasi performa frontend (2026-09-13)

User membandingkan "kenapa POS Wak Plong (Node.js/vanilla JS lama) terasa lebih smooth" — dicek kodenya (`~/Downloads/wakplong/wakplong-pos`): vanilla JS + manipulasi DOM langsung tanpa framework, satu file HTML statis, backend Express+mysql2 tanpa ORM. Dijelaskan ke user bahwa gap terbesar adalah arsitektur (React+Inertia+Base UI vs vanilla JS), tapi dicek juga apakah ada optimasi murah di KBMS tanpa migrasi besar. Backup 3 file diambil dulu ke `_backups/2026-09-13-perf-opt/` sebelum eksekusi. Ditemukan & diperbaiki:

- **Bundle JS 1,19MB jadi satu chunk, tidak ter-split per halaman** — `app.jsx` sebelumnya pakai `import.meta.glob('./Pages/**/*.jsx', { eager: true })`, memaksa Vite menggabung SEMUA halaman (termasuk `face-api.js`/TensorFlow.js yang cuma dipakai Login, ~650KB) jadi satu bundle yang ikut ter-load di halaman apa pun. Diganti ke pola resolve standar Inertia yang lazy, pakai `resolvePageComponent` dari `laravel-vite-plugin/inertia-helpers` (sudah tersedia, tanpa dependency baru). Hasil: tiap halaman sekarang chunk sendiri (Antrian 5.8KB, Dashboard 7.7KB, dst — dibanding 1,19MB sebelumnya untuk SEMUA halaman).
- **Temuan tambahan saat verifikasi**: `SpvOverlay.jsx` (selalu dirender di header Transaksi) ternyata masih static-import `FaceCapture`, jadi chunk face-api.js tetap ikut ter-load di halaman Transaksi walau dialog SPV jarang dibuka. Diperbaiki dengan `React.lazy()` + `Suspense` — FaceCapture cuma di-fetch waktu step wajah SPV benar-benar dirender.
- **Bug font ganda ditemukan**: `resources/css/app.css` punya dua blok `@theme` yang sama-sama mendefinisikan `--font-sans` — satu ke `'Instrument Sans'` (font yang sengaja disiapkan lewat plugin `bunny()` supaya sesuai wireframe), satu lagi (sisa starter-kit template) ke `'Geist Variable'` yang menang karena didefinisikan belakangan. Selama ini app sebenarnya render pakai Geist Variable, bukan Instrument Sans yang dimaksud. **Root cause lebih dalam**: `resources/views/app.blade.php` ternyata dari awal TIDAK PERNAH memanggil `{{ Vite::fonts() }}` — jadi bahkan setelah collision `--font-sans` diperbaiki, font Instrument Sans tetap tidak akan ter-load (tidak ada `@font-face`/preload sama sekali di `<head>`) sampai baris itu ditambahkan. Diperbaiki: hapus `@import "@fontsource-variable/geist"` + baris `--font-sans: 'Geist Variable'...` yang menimpa, tambahkan `{{ Vite::fonts() }}` ke `app.blade.php`. Diverifikasi lewat Playwright: `getComputedStyle(document.body).fontFamily` sekarang benar mengembalikan `"Instrument Sans", ui-sans-serif, ...` dan preload link Instrument Sans muncul di `<head>`.
- **Backdrop-blur di overlay dialog dihapus** — `bg-black/10 backdrop-blur-xs` → `bg-black/20` polos (tanpa blur). Biaya compositing GPU blur (walau tipis) tidak sepadan di tablet Android murah, dan dialog dibuka/ditutup berkali-kali tiap transaksi.

Verifikasi lewat Playwright (login API-bypass pakai descriptor wajah asli Rangga + login SPV via UI sungguhan untuk cek lazy-loading FaceCapture): chunk `FaceCapture` (646KB) sekarang HANYA ter-load saat mengunjungi halaman Login atau saat step wajah SPV benar-benar dibuka — dikonfirmasi TIDAK lagi ter-load di Transaksi/Antrian/Dashboard. Font `Instrument Sans` terkonfirmasi jadi computed font-family yang sungguhan dipakai. Login SPV end-to-end tetap berfungsi normal (kredensial → step wajah muncul dengan fallback "Memuat kamera..." lalu tombol verifikasi wajah, sesuai pola Suspense). Nol error console/JS di semua pengujian. Data uji (order + attendance_logs) dibersihkan dari DB sesudahnya, shift id=1 dan attendance_logs id=1 milik user tidak tersentuh.

## Audit UI/UX menyeluruh + perbaikan (2026-09-13)

User eksplisit meminta audit UI/UX independen — bukan cuma diff ke wireframe lama, karena wireframe revisi sesuai `catatan review wireframe.txt` ternyata tidak pernah dibuat filenya. Dijalankan dua audit paralel (screenshot Playwright, direview lewat subagent terpisah agar token gambar tidak membengkak di context utama):
1. Diff visual APP vs wireframe lama (20 pasang layar)
2. Penilaian independen berbasis heuristik UX standar (Nielsen's heuristics, ukuran target sentuh, kontras, konsistensi) atas 22 screenshot APP saja, tanpa acuan wireframe sama sekali

Kedua audit dilaporkan ke user dulu (tanpa perbaikan) sesuai instruksi eksplisit "informasikan hasilnya sebelum kita perbaiki". Setelah direview, user minta "perbaiki semua sekaligus". Perbaikan yang diterapkan:

- **Toast menimpa nav bar** — `<Toaster offset={{ top: 92 }} />` di `app.jsx`, digeser turun dari header (sebelumnya top-center polos, y=0, menimpa baris navigasi Antrian/Dashboard/dst)
- **Tombol "Ajukan ke SPV" kontras lemah** — di `Antrian.jsx`, diganti dari `variant="destructive"` (merah muda pucat, by-design shadcn) jadi solid merah + ikon `TriangleAlertIcon`, khusus untuk aksi kritikal ini (variant global tidak diubah, cuma dipakai di 1 tempat)
- **Kartu Antrian tampilkan invoice, bukan nama produk** — `QueueController::todayOrders()` sekarang eager-load `items.product` dan kirim `itemsSummary` (mis. "1× Kopi Hitam"); `Antrian.jsx` tampilkan itu sebagai teks utama, invoice+total jadi info sekunder. TV board sengaja TIDAK diubah (layar publik pelanggan, memang tidak perlu detail item)
- **Password kredensial harian tanpa toggle show/hide** — ditambahkan toggle mata (lucide `EyeIcon`/`EyeOffIcon`) di `CredentialStep`, plus link "← Ganti kasir" ditambahkan juga di `FaceStep` untuk konsistensi navigasi antar-step
- **Tombol stepper +/- terlalu kecil** — size baru `icon-touch` (44×44px) ditambahkan ke `button.jsx`, dipakai di 4 tempat (dialog konfirmasi tambah item ×2, keranjang ×2); sebelumnya `icon-sm` (28px)
- **Ruang kosong berlebihan di Transaksi** — tab kategori jadi `size="lg"` + `flex-1` (mengisi lebar), kartu produk `min-h-28` dengan padding lebih besar
- **State disabled kurang kontras** — base class `button.jsx` diubah dari `disabled:opacity-50` jadi `disabled:opacity-40 disabled:grayscale-[60%]`, berlaku global ke semua varian
- **Nomor Antrian di struk kurang menonjol** — di `ReceiptDialog`, sekarang badge besar (bg primary/10, teks 3xl bold) terpisah dari deskripsi, bukan teks abu-abu sebaris dengan invoice
- **Input file bukti nota tidak ter-style** — `input.jsx` bagian `file:` diperkuat (bg-secondary, rounded, cursor-pointer) — berlaku ke semua `<Input type="file">` di app
- **Nice-to-have**: numpad custom (grid 1-9/C/0/⌫) ditambahkan di dialog Pembayaran Tunai (`Transaksi.jsx`) khusus field nominal, field jadi `readOnly` untuk OS keyboard; tombol "Scan" invoice di Dashboard diubah jadi variant solid (bukan outline, aksi utama); TV board kolom diberi `justify-center` supaya tidak mengambang di pojok saat item sedikit

Verifikasi: `npm run build` sukses, dites ulang lewat Playwright (login API-bypass pakai descriptor wajah asli Rangga) — toast tidak lagi tumpang tindih header (toast y=88 vs header bottom=77), stepper terkonfirmasi 44×44px, kartu antrian terkonfirmasi tampilkan "1× Kopi Hitam", nol error console/JS. Screenshot hasil verifikasi direview lewat subagent terpisah: 8/9 checklist PASS penuh, 1 PARTIAL (ruang kosong di Transaksi berkurang tapi belum sepenuhnya terisi — perbaikan lanjutan butuh redesain grid produk yang lebih besar, di luar scope perbaikan minimal kali ini). Data uji (order/order_items/payment) dibersihkan dari DB setelah tiap sesi tes, shift & attendance_logs asli milik user tidak tersentuh.

## Verifikasi Manual di Browser Sungguhan (2026-09-13)

- User berhasil login penuh lewat browser sungguhan di device sendiri: aktivasi device token → pilih kasir → kredensial harian → **verifikasi wajah pakai kamera sungguhan (self-enroll lalu self-verify)** → checklist buka booth
- Ini konfirmasi pertama bahwa integrasi `face-api.js` (capture kamera + pencocokan) benar-benar berfungsi end-to-end di browser nyata — sebelumnya cuma tervalidasi lewat simulasi curl dengan deskriptor sintetis (lihat catatan caveat di Fase 4 & 5)
- Belum dikonfirmasi: interaksi dialog shadcn di halaman-halaman lain (Transaksi, Antrian, Dashboard, dst.) dan instalasi PWA — masih perlu dites manual juga

### Bug ditemukan & diperbaiki: pesan motivasi setelah checklist hilang

- User melaporkan tidak ada pesan motivasi muncul setelah klik "Semua Siap" di checklist buka booth
- Dicek ulang `docs/wireframe/catatan review wireframe.txt` dan Spesifikasi Fungsional Bagian 5.1.4 — keduanya eksplisit menyebutkan pesan motivasi + emoji harus muncul di titik ini, dan wireframe asli memang punya `showMotivationOverlay()` untuk itu
- Ternyata memang kelupaan waktu Fase 3 — logic backend kredensial/checklist yang sungguhan dibangun, tapi detail UX kecil ini tidak ikut dipindahkan dari wireframe
- Diperbaiki: klik "Semua Siap" sekarang menampilkan overlay penuh layar ("🔥 Semangat pagi, {kasir}! Booth siap melayani pelanggan hari ini 💪") selama 1,75 detik sebelum benar-benar submit ke server, meniru timing & copy wireframe aslinya
- Ini contoh nyata kenapa pengujian curl-only tidak cukup — logic-nya benar, tapi detail visual/UX murni cuma ketahuan pas dites di browser sungguhan

## Audit penuh vs `catatan review wireframe.txt` (2026-09-13)

Ditelusuri satu per satu isi catatan meeting, dibandingkan langsung dengan kode. Temuan & perbaikan:

- **Toast global akhirnya benar-benar dipasang** — paket `sonner` sudah terpasang sejak Fase 1 tapi `<Toaster/>` tidak pernah dipasang; selama ini semua "notif berhasil" cuma teks banner statis. Dibuat `Components/FlashToast.jsx` (pantau `flash.success` → `toast.success`), dipasang global di `app.jsx`; banner statis lama di Dashboard/Antrian/Closing Stock/Tutup Shift/EnrollFace dihapus (sekarang jadi toast otomatis)
- **Buka Shift** — sebelumnya tidak ada notifikasi berhasil sama sekali; ditambahkan flash "Shift dibuka, modal awal Rp... tersimpan."
- **Tambah ke keranjang** — sebelumnya tidak ada feedback; sekarang toast "X ditambahkan ke keranjang"
- **Perubahan perilaku atas instruksi user** (bukan bug, keputusan produk): dialog konfirmasi tambah item sekarang cuma muncul kalau produk **sudah ada** di keranjang; produk baru langsung masuk + toast. Wireframe/spek asli menampilkan dialog untuk setiap penambahan — user secara eksplisit memilih UX yang berbeda ini
- **Struk pembayaran** — nama kasir & jam transaksi sudah dikirim dari server sejak awal tapi tidak pernah dirender; ditambahkan di `ReceiptDialog`
- **Cuaca** — pesan motivasi ☔ saat mulai hujan (bug sejenis dengan checklist); toggle balik ke normal sekarang toast biasa "Kondisi kembali normal" (sesuai wireframe: motivasi cuma saat mulai hujan, bukan saat berhenti)
- **Invoice Pengiriman** — ditambahkan tombol simulasi "📷 Scan" (scan di wireframe asli juga cuma angka acak, jadi ini cuma soal kesejajaran visual)
- **Sesi kasir** — `SESSION_LIFETIME` masih default Laravel (120 menit), padahal catatan eksplisit minta "tidak logout-logout agar tidak menyulitkan kasir". Dinaikkan ke 525600 (1 tahun, efektif tidak pernah expired untuk pemakaian normal)
- **Dikonfirmasi sudah benar** (tidak ada gap): Tutup Shift, Login SPV, Closing Stock, durasi tunggu di TV board, alur pembatalan→SPV, dan poin-poin soal kupon (memang sengaja ditunda, bukan gap)

## Bug ditemukan & diperbaiki: layar putih polos setelah refresh

- User melaporkan layar jadi blank putih setelah refresh, tepat setelah perubahan toast di atas
- **Akar masalah**: `FlashToast.jsx` (komponen baru untuk toast) memanggil `usePage()` tapi dirender sebagai *sibling* dari `<App {...props} />` di `app.jsx`, bukan di dalamnya. `usePage()` Inertia melempar error kalau dipanggil di luar tree yang dibungkus `<App>` sendiri (dikonfirmasi langsung dari source `@inertiajs/react` di `node_modules`) — error ini bikin seluruh React tree crash, makanya layar jadi putih polos total
- **Perbaikan**: `<App>` milik Inertia ternyata menerima prop `children` berupa render-function yang dieksekusi DI DALAM context provider-nya sendiri — `<Toaster/>` dan `<FlashToast/>` dipindah ke situ, bukan lagi jadi sibling
- **Verifikasi kali ini pakai browser sungguhan (headless Chromium via Playwright)**, bukan cuma curl — dicoba reload berkali-kali di halaman Login & TV board, nol error console/JS, dan dikonfirmasi komponen Toaster benar-benar ter-mount di DOM
- Playwright + Chromium ternyata sudah tersedia di mesin ini — jadi ke depannya perubahan frontend bisa diverifikasi pakai browser sungguhan, bukan cuma tebak-tebakan dari build sukses + curl

## Posisi toast dipindah ke top-center

- User melaporkan toast (posisi default `bottom-right` dari sonner) menutupi tombol "Bayar" di panel keranjang (yang juga ada di kanan bawah layar)
- Dipindah ke `top-center` — jauh dari tombol aksi utama yang kebanyakan ada di kanan/bawah di app ini
- Diverifikasi pakai Playwright: login penuh via API call (pakai descriptor wajah asli milik Rangga yang sudah tersimpan, supaya tidak perlu kamera), klik produk di halaman Transaksi sungguhan, dan konfirmasi posisi toast (koordinat tengah-atas layar), nol error

## Fase 12 — PWA & Persiapan Deploy (2026-09-12)

**Semua 12 fase yang direncanakan kini selesai.**

- `manifest.webmanifest` + `sw.js` ditulis tangan (bukan pakai `vite-plugin-pwa`) — service worker cuma untuk installability & cache aset statis (network-first untuk halaman, cache-first untuk `/build`, `/icons`, `/models`, `/fonts`; cuma menangani GET, tidak menyentuh POST/XHR transaksi), sesuai online-only per Keputusan Arsitektur
- Ikon PWA (192px & 512px) di-generate pakai GD PHP — **kualitas placeholder** (kotak biru + teks "KB" font bitmap kecil), bukan aset final, perlu diganti desain sungguhan nanti
- **Device provisioning akhirnya benar-benar dipakai** (tabel `device_provisionings` sejak Fase 2 belum pernah terpakai): command `pos:provision-device` generate token + URL aktivasi sekali-pakai; middleware baru `EnsureDeviceProvisioned` cek cookie atau `?device_token=` terhadap tabel itu, balikin 404 polos (bukan halaman login) kalau tidak ada/tidak valid
- Ini pengganti "blokir di level proxy Nginx" dari dokumen arsitektur asli — dipindah ke middleware Laravel sesuai keputusan Cloud Hosting (bukan VPS) yang dibahas sebelumnya di sesi ini
- Gate device token membungkus login + semua yang di balik `pos.auth`; **sengaja tidak** membungkus `/pos/tv-board` (layar publik pelanggan) atau `/pos/dev/enroll-face` (dev tool internal)
- Verifikasi end-to-end via curl: 404 tanpa token, TV board tetap publik, aktivasi via query param menyimpan cookie, request berikutnya jalan cuma modal cookie, token salah tetap 404, dan seluruh alur login kasir tetap berfungsi normal di balik gate baru ini

## Fase 11 — Login SPV Regional (2026-09-12)

- Login terpisah SPV (username/password + verifikasi wajah) — **keputusan arsitektur penting**: sesi SPV disimpan di namespace session terpisah (`spv_session.*`), sengaja TIDAK pakai `Auth::login()`. Ini overlay/oversight di atas sesi kasir yang sedang aktif, bukan navigasi halaman yang menggantikan kasir — persis seperti modal "Login SPV" di wireframe. Diverifikasi sesi kasir sama sekali tidak terganggu saat SPV login/logout
- Panel SPV: rekap shift (modal awal ditandai 🔒), ambil setoran (tanpa approval tambahan), daftar permintaan pembatalan menunggu dengan tombol setuju/tolak
- **Tombol dev-tool approve/reject dari Fase 7 sekarang benar-benar butuh sesi SPV aktif** (middleware baru `spv.active`) dan mengisi `approved_by` dengan SPV yang sungguhan login — bukan lagi placeholder "SPV pertama yang ditemukan"
- Tombol approve/reject inline di halaman Antrian (Fase 7) dihapus karena sekarang akan 403 tanpa sesi SPV — approval cuma bisa lewat Panel SPV
- Refactor: logic rekap shift dipindah dari `TutupShiftController` ke trait `ComputesShiftSummary`, dipakai bareng service baru `SpvPanelData`
- Verifikasi end-to-end via curl: kredensial SPV salah/benar, wajah SPV salah/benar, approve dengan identitas SPV asli tercatat benar, ambil setoran (angka ikut menyesuaikan setelah pembatalan), logout, dan konfirmasi 403 saat approve/reject dicoba tanpa sesi SPV aktif

## Fase 10 — Tutup Shift (2026-09-12)

- Rekap shift (jumlah transaksi, dibatalkan, total penjualan, rincian metode bayar) + rekonsiliasi kas fisik vs kas sistem (modal awal + penjualan tunai)
- **Bug desain ditemukan & diperbaiki sebelum sempat dites**: `index()` awalnya cuma mencari shift berstatus `berjalan`, jadi begitu shift ditutup (status jadi `ditutup`), halaman konfirmasi "Shift Ditutup" malah langsung terlempar balik ke Transaksi. Diperbaiki dengan mengambil shift **terbaru** milik kasir tsb, apa pun statusnya
- Gate "Closing Stock harus selesai dulu" ditegakkan di server (bukan cuma UI) — percobaan tutup shift lewat request langsung tetap ditolak kalau closing stock belum ada
- Selisih kas (berapa pun, tanpa toleransi) **tidak menghalangi** shift ditutup — cuma tercatat untuk ditinjau Pusat, sesuai spek
- Kupon & QRIS selalu tampil Rp0 di rincian (keduanya belum aktif di Fase 1)
- Verifikasi end-to-end via curl: blocked sebelum closing stock, penolakan store saat closing stock belum ada, lalu tutup shift sukses dengan selisih kurang Rp3.000 tercatat benar, dan halaman Transaksi kembali minta Buka Shift baru sesudahnya

## Fase 9 — Closing Stock (2026-09-12)

- "Stok sistem" yang ditampilkan = nilai `ingredient_stocks.current_stock` saat ini (sudah otomatis ter-update dari penjualan/stock kecil/invoice), bukan angka turunan terpisah
- Menyimpan closing stock akan **merekonsiliasi** `ingredient_stocks` ke angka `stok_real` yang dihitung staf, dan mencatat `stock_movements` tipe `penyesuaian_closing` — tapi **hanya kalau ada selisih** (item yang pas tidak menghasilkan movement, sesuai logika ledger)
- Ini pemakaian pertama tipe `penyesuaian_closing` yang sejak Fase 2 belum pernah dipakai
- 1 closing stock per shift ditegakkan — percobaan simpan kedua untuk shift yang sama ditolak, tidak ada baris dobel
- Kerugian (selisih negatif, tanpa ambang toleransi) memicu pesan "notifikasi otomatis ke Pusat" — sama seperti fitur Pusat lainnya, ini masih sekadar flash message lokal karena belum ada kanal Pusat sungguhan
- Verifikasi end-to-end via curl: skenario dengan 1 item defisit (kerugian terdeteksi, stok & ledger benar) dan percobaan submit ganda (ditolak, tidak dobel)

## Fase 8 — Cuaca (2026-09-12)

- Toggle Normal/Hujan sederhana, tercatat di `weather_logs` dengan `changed_by` + `changed_at`
- Riwayat perubahan sengaja tidak ditampilkan di outlet (sesuai spek — cuma boleh dilihat dashboard Pusat)
- **Kode mati dari Fase 5 diperbaiki sekalian**: `OrderController::index` sudah menghitung `$latestWeather` tapi tidak pernah benar-benar dikirim ke props Inertia — sekarang tersambung dan tampil sebagai badge cuaca yang bisa diklik di header halaman Transaksi (menuju `/pos/cuaca`)
- Verifikasi end-to-end via curl: toggle dua arah, prop `weather` di halaman Transaksi ikut berubah, riwayat tercatat lengkap di `weather_logs`

## Fase 7 — Antrian (2026-09-12)

- 4 seksi: Sedang Diproses, Siap Diambil, Menunggu Persetujuan Pembatalan, Riwayat Hari Ini — polling tiap 7 detik (sesuai keputusan arsitektur: polling, bukan WebSocket, untuk Fase 1)
- **Keputusan desain**: status "menunggu pembatalan" TIDAK mengubah `orders.status` — cukup lewat baris `cancellation_requests` terpisah (status `menunggu`). Status asli order (diproses/siap) tetap utuh sampai benar-benar disetujui (→ `dibatalkan`) atau ditolak (order otomatis kembali normal, tidak perlu simpan "status sebelumnya" seperti pendekatan client-side di wireframe)
- `Order::cancellationRequest()` pakai `latestOfMany()` supaya tidak salah ambil request lama yang sudah ditolak
- Layar TV (`/pos/tv-board`) sengaja publik tanpa login — cuma nomor antrian & status, tanpa detail item, sesuai spek
- Approve/reject pembatalan pakai pola dev-tool yang sama seperti Fase 4/6 (mengisi `approved_by` dengan SPV Regional yang di-seed, id=4) — menunggu Login SPV sungguhan di Fase 11
- Verifikasi end-to-end via curl: siap→diambil→riwayat, ajukan batal→pending→approve→dibatalkan, ajukan batal→pending→reject→kembali ke diproses, dan TV board publik menampilkan data tanpa detail item

## Fase 6 — Dashboard Kasir (2026-09-12)

- 3 tab: **Pengeluaran** (nominal + keterangan + upload foto nota sungguhan via `storage:link`, wajib shift aktif), **Stock Kecil** (input manual penambahan stok, tidak perlu approval), **Invoice Pengiriman** (input invoice → status "Menunggu Approval" → simulasi approve Pusat → stok bertambah otomatis)
- **Gap skema lain ditemukan & diperbaiki**: ERD Dokumen 3 cuma definisikan 3 jenis `stock_movements.type` (masuk_invoice/keluar_penjualan/penyesuaian_closing) — fitur "Stock Kecil" butuh jenis pemasukan manual tersendiri di luar alur invoice resmi. Ditambahkan `masuk_manual` lewat migration `ALTER TABLE ... MODIFY type ENUM(...)`
- Approve invoice pengiriman pakai pola dev-tool yang sama seperti enrollment wajah (Fase 4) — tombol simulasi mengisi `approved_by` dengan user "Admin Pusat" yang sudah di-seed (id=5), karena dashboard Pusat/Admin sungguhan memang belum dibangun (di luar scope modul POS ini per Matriks Peran doc)
- Halaman `Pos/Dashboard.jsx` bisa diakses tanpa shift aktif (Stock Kecil & Invoice Pengiriman tidak terikat shift), tapi form Pengeluaran otomatis nonaktif kalau belum ada shift berjalan
- Verifikasi end-to-end via curl: pengeluaran tersimpan, stok manual bertambah + tercatat di ledger `stock_movements`, invoice pending → approve → stok ikut bertambah + `approved_by` benar

## Fase 5 — Buka Shift & Transaksi, inti POS (2026-09-12)

- `ShiftController::store` — buka shift (modal awal), sekaligus mencatat 4 `shift_checklists` sebagai audit trail (checklist sudah divalidasi lengkap saat login di Fase 3, jadi tinggal dicatat begitu `shift_id` tersedia)
- `OrderController` — index (render halaman Transaksi + katalog produk per kategori) & store (buat order). Keranjang belanja murni state React di client (sesuai UX wireframe); server baru dipanggil sekali saat checkout dengan payload keranjang lengkap. **Total selalu dihitung ulang di server dari `products.price`, tidak pernah dipercaya dari client**
- `StockDeductionService` — pengurangan stok otomatis dari resep (`product_ingredients`) + catat `stock_movements`; aman berjalan meski resep masih kosong (loop tidak menemukan apa-apa, tidak error)
- Nomor invoice (`INV-YYYYMMDD-XXXX`) & nomor antrian per-hari-per-outlet
- Metode bayar: **Tunai aktif**, QRIS ditampilkan nonaktif ("menunggu Fase 2"), Kupon tidak ditampilkan sama sekali (sesuai kesepakatan penundaan)
- Cetak struk masih simulasi (tombol lokal, belum ada integrasi printer USB/Bluetooth — menyusul di Fase 12)
- Halaman `Pos/Transaksi.jsx`: dialog Buka Shift (gate wajib kalau shift belum dibuka), dialog konfirmasi tambah item, dialog pembayaran tunai (kembalian real-time), dialog struk (cetak → baru bisa transaksi baru)
- **Bug ditemukan & diperbaiki**: 4 model (`Order`, `ClosingStock`, `Expense`, `StockMovement`) pakai kolom `created_at` tunggal dengan `$timestamps=false`, tapi `created_at` tidak masuk daftar `#[Fillable]`-nya — mass-assignment jadi diam-diam mengabaikan field itu (record tetap tersimpan lewat default DB, tapi objek in-memory langsung sesudah `create()` punya `created_at` null, bikin kode yang baca `$order->created_at` di respons crash). Sudah diperbaiki di keempat model
- Verifikasi end-to-end via curl (multi-item order, total & kembalian benar, nomor antrian reset per hari mulai dari 1, tunai kurang ditolak tanpa membuat order) — sama seperti Fase 4, interaksi visual dialog React (shadcn Dialog) belum bisa dites di browser sungguhan di environment ini

## Fase 4 — Face Recognition, add-on (2026-09-12)

- `face-api.js` dipasang (npm) — model weight (tiny_face_detector, face_landmark_68, face_recognition_model, total ~7MB) didownload dari repo resmi `justadudewhohacks/face-api.js` ke `public/models/` (tidak ikut ter-bundle di paket npm-nya)
- `App\Services\Pos\FaceRecognitionService` — hitung Euclidean distance antar deskriptor 128-dimensi, ambang batas `0.6` (standar face-api.js)
- Pencocokan wajah dilakukan **di server**, bukan di client — deskriptor hasil komputasi browser (bukan foto mentah) dikirim ke `POST /pos/login/face`, dicocokkan terhadap `face_enrollments` milik kasir yang sedang login. Ini supaya klien tidak bisa memalsukan "wajah cocok" begitu saja
- `FaceStep` di `Login.jsx` diganti dari tombol simulasi (Fase 3) jadi kamera sungguhan (`FaceCapture.jsx`, komponen reusable)
- Dev tool sementara `/pos/dev/enroll-face` untuk mendaftarkan wajah kasir/SPV secara manual — pengganti alur enrollment resmi di dashboard Pusat/Admin yang belum dibangun
- **Batasan pengujian**: logic server (penyimpanan embedding, perbandingan jarak, endpoint enrollment, integrasi ke alur login Fase 3) sudah diverifikasi penuh lewat curl memakai deskriptor sintetis (kasus cocok/tidak cocok/belum-terdaftar semua benar). **Kamera & inferensi face-api.js di browser TIDAK bisa diuji di environment ini** (tidak ada browser+webcam nyata) — bagian ini wajib dites manual di device sungguhan sebelum dianggap siap produksi
- Trade-off yang perlu diketahui: bundle JS bertambah signifikan (~1MB / gzip ~292KB) karena face-api.js + TensorFlow.js — akan ter-cache oleh service worker PWA nanti (Fase 12), jadi cuma berat di load pertama

## Fase 3 — Login & Absensi (2026-09-12)

- Alur login **server-authoritative** (state disimpan di session, bukan cuma di React): Pilih Kasir → Kredensial Harian Outlet → Verifikasi Wajah (placeholder) → Checklist Buka Booth → `Auth::login()`
- Kredensial yang divalidasi adalah **kredensial harian per-outlet** (`daily_credentials`, dibagi bersama antar kasir outlet tsb, diacak tiap hari) — bukan PIN per-kasir seperti demo di wireframe; pemilihan kasir di awal murni untuk atribusi identitas
- `App\Services\Pos\DailyCredentialGenerator` + command `php artisan pos:generate-daily-credential {outlet?}` — pengganti sementara fitur "generate otomatis tiap pagi di dashboard Pusat" yang belum dibangun
- Verifikasi wajah masih **placeholder** (tombol "Simulasikan: Wajah Terverifikasi", mencatat `attendance_logs`) — implementasi asli menyusul di Fase 4 (add-on, ditagih terpisah)
- Checklist buka booth (4 item, sama seperti wireframe) divalidasi lengkap di server sebelum sesi bisa login
- Middleware `EnsurePosAuthenticated` (`pos.auth`) melindungi route setelah login; halaman `Pos/Home.jsx` jadi stub sementara pengganti Transaksi (Fase 5)
- Dipasang: `shadcn` input/label/checkbox, `tightenco/ziggy` + `ziggy-js` (helper `route()` di React)
- Verifikasi end-to-end via curl (simulasi sesi browser dengan cookie jar + XSRF token): kredensial salah tertahan, kredensial benar lanjut, checklist tidak lengkap tertahan, checklist lengkap → login sukses → akses `/pos` menampilkan kasir yang benar; akses `/pos` tanpa login ter-redirect ke halaman login

## Fase 2 — Skema Database POS Lengkap (2026-09-12)

- 22 migration baru sesuai ERD Dokumen 3 (kupon/`coupon_transactions` dilewati sesuai kesepakatan menunda fitur Kupon WA):
  - Akses & absensi: `daily_credentials`, `device_provisionings`, `face_enrollments`, `attendance_logs`
  - Shift & kas: `shifts`, `shift_checklists`
  - Produk & stok: `product_categories`, `products`, `ingredients`, `product_ingredients`, `ingredient_stocks`, `stock_movements`
  - Invoice pengiriman & closing stock: `delivery_invoices`, `delivery_invoice_items`, `closing_stocks`, `closing_stock_items`
  - Transaksi: `orders`, `order_items`, `payments`, `cancellation_requests`
  - Operasional lain: `expenses`, `weather_logs`
- 22 model Eloquent dibuat sepasang dengan migration-nya, relasi `belongsTo`/`hasMany` sesuai diagram ERD; model `Outlet` dilengkapi relasi turunan (shifts, ingredientStocks, deliveryInvoices, dst.)
- Tabel tanpa kolom `updated_at` (mayoritas tabel transaksional/log) diberi `public $timestamps = false;` agar cocok dengan skema yang cuma punya satu kolom timestamp custom (mis. `paid_at`, `verified_at`)
- Seeder `ProductCatalogSeeder`: 3 kategori (Kopi/Non-Kopi/Snack), 9 produk, 4 bahan baku — persis data dummy yang dipakai wireframe. Resep (`product_ingredients`) sengaja dikosongkan, masih menunggu sesi pemetaan bahan baku dengan klien (lihat ERD Dokumen 3 Bagian 4)
- Verifikasi: `migrate:fresh` + `db:seed` sukses (34 tabel total), relasi model dicek lewat `tinker` (kategori produk, company outlet, hasMany kosong tanpa error)

## Fase 1 — Design System (2026-09-12)

- Setup shadcn/ui (template Vite, library Base UI, alias `@/*` → `resources/js/*`)
- Tambah komponen dasar: `button`, `card`, `dialog`, `sonner` (toast)
- Override token warna & radius di `resources/css/app.css` mengikuti palet wireframe yang sudah disetujui klien:
  - `--background:#eef1f5`, `--primary:#2f6feb`, `--destructive:#c1443c`
  - Token tambahan non-standar shadcn: `--success:#2f8f5b`, `--border-strong:#b6bfc9`, `--surface-dark:#1e2530`, `--surface-dark-alt:#2a3341`
  - `--radius` disesuaikan ke `0.75rem` agar dekat dengan radius card di wireframe
- Verifikasi: `npm run build` sukses, halaman percobaan (`Welcome.jsx`) memakai `Card` + `Button` + toast `sonner`, dicek lewat `php artisan serve` — warna custom terkonfirmasi masuk ke CSS hasil build

## Fase 0 — Environment & Fondasi (2026-09-12)

- Laragon: diperbaiki `php.ini` (belum pernah dibuat sama sekali) — enable openssl/mbstring/curl/pdo_mysql/zip/fileinfo
- MySQL 8.4.3: diinisialisasi dari nol (`mysqld --initialize-insecure`), dijalankan manual di port 3306, database `erpkopibooth` dibuat
- Laravel 13.31 + Inertia.js + React 19 di-scaffold di `C:\laragon\www\erpkopibooth` (folder `docs/` yang sudah ada tetap dipertahankan)
- `.env` dikonfigurasi ke MySQL, `APP_URL` → `http://erpkopibooth.test`
- Migration & model fondasi: `companies`, `outlets`, `user_outlet_roles` (role: kasir/spv_regional/admin_pusat), `users` dimodifikasi (tambah `username`+`is_active`, `email`/`password` nullable)
- Seeder pilot: 1 PT ("PT Penjualan"), 1 outlet ("Jl. Merdeka No. 12" — sesuai wireframe), 3 kasir (Rangga/Dewi/Yusuf), 1 SPV, 1 Admin Pusat
