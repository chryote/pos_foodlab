<?php

namespace App\Support;

use App\Services\DocumentService;

/**
 * Wrapper kompatibilitas untuk foto bukti QC di disk privat; implementasi utama ada di `App\Services\DocumentService`.
 */
class QcPhotos
{
    public const DISK = 'local';

    public const DIRECTORY = 'qc';

    public const MAX_SIDE = 1600;

    public const QUALITY = 80;

    /**
     * @param  array<int, string>  $paths
     * @return list<string>
     */
    public static function compress(array $paths): array
    {
        return app(DocumentService::class)->compressImages($paths, self::DISK);
    }

    public static function url(?string $path): ?string
    {
        return app(DocumentService::class)->url($path);
    }

    /** @param  array<int, string>  $paths */
    public static function delete(array $paths): void
    {
        app(DocumentService::class)->delete($paths, self::DISK);
    }
}
