<?php

namespace App\Filament\Support;

final class FileUploadCopy
{
    public static function placeholder(string $documentType): string
    {
        return 'Drag n drop atau <span class="filepond--label-action">Unggah '.e($documentType).'</span>';
    }
}
