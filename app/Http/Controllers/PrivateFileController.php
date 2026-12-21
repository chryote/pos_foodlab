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
        $diskName = (string) config('documents.disk', QcPhotos::DISK);

        if (config("filesystems.disks.{$diskName}.driver") !== 'local' || config("filesystems.disks.{$diskName}.visibility") === 'public') {
            $diskName = QcPhotos::DISK;
        }

        $disk = Storage::disk($diskName);

        abort_if($path === '' || str_contains($path, '..') || ! $disk->exists($path), 404);

        if ($request->boolean('download')) {
            return $disk->download($path, basename($path), [
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            ]);
        }

        $mime = (string) ($disk->mimeType($path) ?? '');
        $headers = [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($mime !== 'application/pdf') {
            $headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'; sandbox";
        }

        return $disk->response($path, null, $headers, 'inline');
    }
}
