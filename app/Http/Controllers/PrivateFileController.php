<?php

namespace App\Http\Controllers;

use App\Support\QcPhotos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Melayani file disk privat lewat tautan bertanda tangan (middleware `signed`, dipasang di rute). Lihat
 * `App\Support\PrivateFileUrl` untuk alasan rute ini ada.
 */
class PrivateFileController extends Controller
{
    public function __invoke(Request $request)
    {
        $path = (string) $request->query('p', '');
        $disk = Storage::disk(QcPhotos::DISK);

        abort_if($path === '' || str_contains($path, '..') || ! $disk->exists($path), 404);

        return $disk->response($path, null, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ], 'inline');
    }
}
