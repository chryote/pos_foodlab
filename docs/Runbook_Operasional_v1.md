# Runbook Operasional — KBMS Kopi Booth

**Status:** v1 — disusun setelah audit menyeluruh pra-review klien
**Tanggal:** 22 September 2026
**Tujuan:** panduan operasional untuk tim non-teknis/developer lain yang meneruskan project ini — sebelumnya pengetahuan ini cuma ada di CHANGELOG.md dan riwayat percakapan development.

---

## 1. Menjalankan aplikasi (lokal, Laragon)

Urutan start setiap kali laptop/development environment baru dinyalakan:

1. **MySQL** (tidak dikelola via Laragon GUI — kalau klik "Start All" di Laragon bisa bentrok port 3306):
   ```
   /c/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysqld.exe --defaults-file=/c/laragon/bin/mysql/mysql-8.4.3-winx64/my.ini
   ```
2. **Web server**:
   ```
   php artisan serve --host=127.0.0.1 --port=8123
   ```
3. **Scheduler** (WAJIB berjalan terus — tanpa ini, auto-order stok (Fase 1) dan generate kredensial harian (Bagian 3) tidak akan pernah jalan sendiri):
   ```
   php artisan schedule:work
   ```
   Di server produksi nanti (bukan Laragon lokal), proses nomor 3 ini diganti 1 baris crontab (lihat Bagian 5), bukan proses `schedule:work` yang berjalan terus-menerus.

Ketiga proses ini **tidak otomatis restart** kalau laptop reboot — harus dijalankan ulang manual tiap sesi kerja baru.

---

## 2. Onboarding staf baru (SPV Produksi/Packing/Pengiriman, Admin Pusat, Manajer Holding, Owner)

Berlaku untuk semua role yang login lewat `/staff/login` (bukan kasir/SPV Regional — itu prosesnya beda, lihat Bagian 3).

1. **Assign role ke user** (kalau user belum ada, buat dulu — belum ada UI untuk ini, minta developer buat via tinker/seeder):
   ```
   php artisan pos:assign-company-role {user_id} {company_id} {role}
   ```
   Role valid: `spv_produksi`, `spv_packing`, `spv_pengiriman`, `manajer_holding`, `owner`, `admin_pusat`.

2. **Provision device** untuk PT tempat dia bekerja (1x per PT, bukan per orang — device_token dipakai bersama untuk semua staf di PT yang sama):
   ```
   php artisan pos:provision-company-device {company_id}
   ```
   Simpan URL aktivasi yang muncul (`.../staff/login?device_token=...`).

3. **Set password** untuk user tersebut:
   ```
   php artisan pos:set-password {username}
   ```
   Catat password yang muncul, sampaikan ke orangnya lewat jalur aman (bukan chat/email biasa).

4. **Aktivasi device**: buka URL dari langkah 2 SEKALI di perangkat/tablet yang akan dipakai staf tersebut — device_token tersimpan otomatis sebagai cookie 1 tahun, tidak perlu diulang tiap login.

5. **Enrollment wajah**: buka `/pos/dev/enroll-face` (bisa dari device manapun yang ada kamera, tidak harus device staf itu sendiri), pilih nama orangnya dari dropdown (sudah menampilkan role+PT supaya tidak salah pilih), rekam wajah asli.

6. **Login**: staf buka `/staff/login` di device yang sudah diaktivasi (langkah 4), masukkan username+password (langkah 3), lalu verifikasi wajah (langkah 5).

**Catatan**: langkah 2 (provision device) TIDAK boleh diulang tanpa alasan — token lama akan tetap valid selamanya sampai dinonaktifkan manual. Jangan generate token baru untuk PT yang sama kecuali token lama benar-benar perlu dicabut (device hilang/dicuri).

---

## 3. Kasir & SPV Regional (outlet) — beda alur dari Bagian 2

Kasir dan SPV Regional login lewat `/pos/login`, bukan `/staff/login`, dan pakai mekanisme berbeda:

- **Kredensial harian kasir** — di-generate OTOMATIS tiap tengah malam (`routes/console.php`, dijadwalkan 2026-09-22 — sebelumnya manual). Kalau perlu generate manual di luar jadwal (mis. testing):
  ```
  php artisan pos:generate-daily-credential {outlet_id}
  ```
- **SPV Regional** pakai password personal (`pos:set-password {username}`), bukan kredensial harian.
- **Device provisioning outlet** (beda dari device company di Bagian 2):
  ```
  php artisan pos:provision-device {outlet_id}
  ```
- **Enrollment wajah** kasir/SPV Regional sama-sama lewat `/pos/dev/enroll-face` (tool yang sama seperti Bagian 2 langkah 5, sudah mencakup semua role sejak 2026-09-22).

---

## 4. Mengganti password yang bocor/lupa

```
php artisan pos:set-password {username_atau_id} {password_baru_opsional}
```
Kalau `{password_baru_opsional}` dikosongkan, sistem generate password acak 12 karakter dan menampilkannya sekali di terminal — tidak disimpan di mana pun selain hash di database, jadi catat saat itu juga.

---

## 5. Setup di server produksi (belum dilakukan — checklist saat deploy nanti)

- [ ] Tambahkan 1 baris crontab di server (bukan `schedule:work` seperti lokal):
  ```
  * * * * * cd /path/ke/project && php artisan schedule:run >> /dev/null 2>&1
  ```
- [ ] Jalankan `pos:set-password` ulang untuk semua user — password di Bagian 4 dokumen ini/CHANGELOG dibuat untuk lingkungan development, ganti lagi sebelum dipakai sungguhan.
- [ ] Pastikan `APP_URL` di `.env` production sudah benar (dipakai command `pos:provision-device`/`pos:provision-company-device` untuk generate URL aktivasi).
- [ ] Provision ulang semua device (Bagian 2 & 3) dari server production — token yang di-generate di lokal tidak otomatis pindah ke database production.

---

## 6. Cek cepat kesehatan sistem

```
php artisan migrate:status      # pastikan tidak ada migration pending
php artisan schedule:list       # pastikan 2 job (auto-order, kredensial harian) terdaftar
```

---

## 7. Referensi

Detail teknis & keputusan desain tiap fitur ada di `CHANGELOG.md` (satu entri per fase pengembangan). Dokumen ini cuma memandu *cara pakai*, bukan *cara kerja internal*.
