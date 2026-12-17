<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Foto bukti QC disimpan di disk PRIVAT (`local`, storage/app/private/qc) — tidak ada URL publik; tampil lewat
 * tautan bertanda tangan berumur pendek (Filament `visibility('private')`). Foto dikecilkan saat diunggah.
 */
class QcPhotos
{
    public const DISK = 'local';

    public const DIRECTORY = 'qc';

    public const MAX_SIDE = 1600;

    public const QUALITY = 80;

    /**
     * Kecilkan foto yang baru diunggah (sisi terpanjang maks. MAX_SIDE, JPEG kualitas QUALITY).
     * Mengembalikan path baru (ekstensi menjadi .jpg); foto yang tak bisa diproses dibiarkan apa adanya.
     *
     * @param  array<int, string>  $paths
     * @return list<string>
     */
    public static function compress(array $paths): array
    {
        $disk = Storage::disk(self::DISK);

        return collect($paths)->filter()->map(function (string $path) use ($disk) {
            try {
                $img = @imagecreatefromstring($disk->get($path));

                if (! $img) {
                    return $path;
                }

                $w = imagesx($img);
                $h = imagesy($img);
                $scale = min(1, self::MAX_SIDE / max($w, $h));
                $out = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
                imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));   // PNG transparan → latar putih
                imagecopyresampled($out, $img, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);

                ob_start();
                imagejpeg($out, null, self::QUALITY);
                $jpeg = (string) ob_get_clean();

                $new = preg_replace('/\.[A-Za-z0-9]+$/', '', $path).'.jpg';
                $disk->put($new, $jpeg);

                if ($new !== $path) {
                    $disk->delete($path);
                }

                return $new;
            } catch (\Throwable) {
                return $path;
            }
        })->values()->all();
    }

    /** URL tampil sebuah foto: tautan bertanda tangan 20 menit (disk privat); foto lama di disk publik memakai URL publiknya. */
    public static function url(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        try {
            if (Storage::disk(self::DISK)->exists($path)) {
                return Storage::disk(self::DISK)->temporaryUrl($path, now()->addMinutes(20));
            }

            return Storage::disk('public')->exists($path) ? Storage::disk('public')->url($path) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param  array<int, string>  $paths */
    public static function delete(array $paths): void
    {
        Storage::disk(self::DISK)->delete(array_values(array_filter($paths)));
    }
}
