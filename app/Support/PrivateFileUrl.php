<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Tautan sementara untuk file di disk PRIVAT (`local`).
 *
 * Bawaan Laravel memakai `/storage/qc/xxx.jpg?expires=…&signature=…`. Di hosting yang CDN-nya membuang query string
 * untuk URL berekstensi gambar (Hostinger/hcdn, terbukti 2026-10-05), tanda tangan hilang sebelum sampai ke aplikasi
 * sehingga semua foto privat ditolak 403. Di sini nama file dipindah ke query (`/foto?p=qc/xxx.jpg&…`), jadi path
 * URL-nya tidak berakhiran ekstensi gambar. Dipasang di SATU titik (disk) agar Filament (`ImageEntry`),
 * `DocumentService`, `QcPhotos::url()` dan `ImageThumb` ikut berubah tanpa mengubah masing-masing halaman.
 */
class PrivateFileUrl
{
    public static function install(): void
    {
        $disks = array_unique(array_filter([
            QcPhotos::DISK,
            config('documents.disk'),
        ]));

        foreach ($disks as $disk) {
            if (config("filesystems.disks.{$disk}.driver") !== 'local') {
                continue;
            }

            if (config("filesystems.disks.{$disk}.visibility") === 'public') {
                continue;
            }

            Storage::disk($disk)->buildTemporaryUrlsUsing(
                function (string $path, \DateTimeInterface $expiration, array $options = []) {
                    $params = ['p' => $path];

                    if (! empty($options['download'])) {
                        $params['download'] = 1;
                    }

                    return URL::temporarySignedRoute('foto', $expiration, $params);
                },
            );
        }
    }
}
