<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/** Foto bukti QC dipindah dari disk publik ke disk privat (path relatif di database tidak berubah). */
return new class extends Migration
{
    public function up(): void
    {
        $public = Storage::disk('public');
        $private = Storage::disk('local');

        foreach ($public->files('qc') as $file) {
            $private->put($file, $public->get($file));
            $public->delete($file);
        }
    }

    public function down(): void
    {
        $public = Storage::disk('public');
        $private = Storage::disk('local');

        foreach ($private->files('qc') as $file) {
            $public->put($file, $private->get($file));
            $private->delete($file);
        }
    }
};
