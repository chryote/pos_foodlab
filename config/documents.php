<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default Document Storage Disk
    |--------------------------------------------------------------------------
    |
    | Disk default untuk menyimpan berkas unggahan (`local` = privat di server,
    | `public` = publik di server, atau `s3` / bucket object storage lainnya).
    |
    */
    'disk' => env('DOCUMENTS_DISK', env('FILESYSTEM_DISK', 'local')),

    /*
    |--------------------------------------------------------------------------
    | Public Disk Fallback
    |--------------------------------------------------------------------------
    |
    | Dipakai untuk berkas publik eksplisit dan fallback URL berkas lama di
    | disk `public`.
    |
    */
    'public_disk' => env('DOCUMENTS_PUBLIC_DISK', 'public'),

    /*
    |--------------------------------------------------------------------------
    | Signed URL TTL (Minutes)
    |--------------------------------------------------------------------------
    |
    | Umur tautan bertanda tangan / temporaryUrl untuk berkas privat.
    |
    */
    'url_ttl_minutes' => (int) env('DOCUMENTS_URL_TTL', 20),

    /*
    |--------------------------------------------------------------------------
    | Image Compression Defaults
    |--------------------------------------------------------------------------
    |
    | Ukuran sisi terpanjang maksimum dan kualitas JPEG saat kompresi gambar
    | diaktifkan.
    |
    */
    'image_max_side' => (int) env('DOCUMENTS_IMAGE_MAX_SIDE', 1600),
    'image_quality' => (int) env('DOCUMENTS_IMAGE_QUALITY', 80),
];
