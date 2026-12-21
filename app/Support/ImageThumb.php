<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/** Thumbnail foto (disk privat QC, atau `public` untuk foto lama) sebagai data-URI JPEG kecil untuk disematkan di PDF — foto asli bisa berukuran besar. */
class ImageThumb
{
    public static function dataUri(?string $path, int $max = 220): ?string
    {
        if (! $path) {
            return null;
        }

        // Foto QC kini di disk privat; foto lama (sebelum dipindah) / foto modul lain masih di `public`.
        $disks = array_unique(array_filter([config('documents.disk'), QcPhotos::DISK, config('documents.public_disk', 'public')]));
        $disk = collect($disks)->map(fn ($d) => Storage::disk($d))->first(fn ($d) => $d->exists($path));

        if (! $disk) {
            return null;
        }

        try {
            $img = @imagecreatefromstring($disk->get($path));

            if (! $img) {
                return null;
            }

            $w = imagesx($img);
            $h = imagesy($img);
            $scale = min(1, $max / max($w, $h));
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $out = imagecreatetruecolor($nw, $nh);
            imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);

            ob_start();
            imagejpeg($out, null, 72);

            return 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, string>|null  $paths
     * @return list<string>
     */
    public static function many(?array $paths, int $max = 220): array
    {
        return collect($paths ?? [])->map(fn ($p) => self::dataUri($p, $max))->filter()->values()->all();
    }
}
