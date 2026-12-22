<?php

namespace App\Services;

use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use RuntimeException;

/**
 * Layanan terpusat untuk unggah berkas (server lokal privat/publik maupun bucket S3),
 * pencatatan metadata di tabel `documents`, dan pembuatan tautan akses untuk Blade.
 */
class DocumentService
{
    public function defaultDisk(): string
    {
        return (string) config('documents.disk', config('filesystems.default', 'local'));
    }

    public function publicDisk(): string
    {
        return (string) config('documents.public_disk', 'public');
    }

    public function resolveVisibility(string $disk, ?string $visibility = null): string
    {
        if ($visibility !== null) {
            return $visibility;
        }

        return config("filesystems.disks.{$disk}.visibility") === 'public' ? 'public' : 'private';
    }

    /**
     * Unggah satu berkas ke disk yang ditentukan dan catat di tabel `documents`.
     */
    public function upload(
        UploadedFile $file,
        string $directory = 'documents',
        ?string $disk = null,
        ?string $visibility = null,
        ?Model $documentable = null,
        ?User $uploadedBy = null,
        ?string $collection = null,
        bool $compressImage = false,
    ): Document {
        $disk = $disk ?: $this->defaultDisk();
        $visibility = $this->resolveVisibility($disk, $visibility);
        $directory = trim($directory, '/');
        $originalName = $file->getClientOriginalName() ?: basename((string) $file->getFilename());

        $realPath = $file->getRealPath();

        if (is_string($realPath) && $realPath !== '') {
            $path = $file->store($directory, [
                'disk' => $disk,
                'visibility' => $visibility,
            ]);
        } else {
            $path = $this->storeFromPathname($file, $directory, $disk, $visibility);
        }

        if (! is_string($path) || $path === '') {
            throw new RuntimeException('Gagal menyimpan berkas yang diunggah.');
        }

        if ($compressImage) {
            $path = $this->compressImage($path, $disk);
        }

        return $this->createRecord(
            disk: $disk,
            path: $path,
            originalName: $originalName,
            visibility: $visibility,
            documentable: $documentable,
            uploadedBy: $uploadedBy,
            collection: $collection ?? $this->inferCollection($directory),
            fallbackMime: $file->getMimeType(),
        );
    }

    /**
     * Unggah banyak berkas sekaligus; bila ada yang gagal, berkas yang sudah terunggah ikut dihapus.
     *
     * @param  iterable<int|string, UploadedFile|null>  $files
     * @return Collection<int, Document>
     */
    public function uploadMany(
        iterable $files,
        string $directory = 'documents',
        ?string $disk = null,
        ?string $visibility = null,
        ?Model $documentable = null,
        ?User $uploadedBy = null,
        ?string $collection = null,
        bool $compressImage = false,
    ): Collection {
        $uploaded = collect();

        try {
            foreach ($files as $file) {
                if (! $file instanceof UploadedFile) {
                    continue;
                }

                $uploaded->push($this->upload(
                    file: $file,
                    directory: $directory,
                    disk: $disk,
                    visibility: $visibility,
                    documentable: $documentable,
                    uploadedBy: $uploadedBy,
                    collection: $collection,
                    compressImage: $compressImage,
                ));
            }
        } catch (\Throwable $e) {
            $this->delete($uploaded);

            throw $e;
        }

        return $uploaded;
    }

    /**
     * Daftarkan berkas yang sudah tersimpan di disk (misalnya dari komponen FileUpload Filament).
     */
    public function registerExisting(
        string $path,
        ?string $disk = null,
        ?string $visibility = null,
        ?Model $documentable = null,
        ?User $uploadedBy = null,
        ?string $collection = null,
        ?string $originalName = null,
        bool $compressImage = false,
    ): Document {
        $disk = $disk ?: $this->defaultDisk();
        $visibility = $this->resolveVisibility($disk, $visibility);

        if ($compressImage) {
            $path = $this->compressImage($path, $disk);
        }

        return $this->createRecord(
            disk: $disk,
            path: $path,
            originalName: $originalName ?: basename($path),
            visibility: $visibility,
            documentable: $documentable,
            uploadedBy: $uploadedBy,
            collection: $collection ?? $this->inferCollection(dirname($path)),
        );
    }

    /**
     * Daftarkan banyak path berkas yang sudah ada di disk.
     *
     * @param  array<int, string|null>  $paths
     * @return Collection<int, Document>
     */
    public function registerManyExisting(
        array $paths,
        ?string $disk = null,
        ?string $visibility = null,
        ?Model $documentable = null,
        ?User $uploadedBy = null,
        ?string $collection = null,
        bool $compressImage = false,
    ): Collection {
        return collect($paths)
            ->filter(fn ($p) => is_string($p) && $p !== '')
            ->values()
            ->map(fn (string $path) => $this->registerExisting(
                path: $path,
                disk: $disk,
                visibility: $visibility,
                documentable: $documentable,
                uploadedBy: $uploadedBy,
                collection: $collection,
                compressImage: $compressImage,
            ));
    }

    /**
     * Tautkan sekumpulan `Document` ke model induk setelah model selesai dibuat.
     *
     * @param  iterable<int, Document>  $documents
     */
    public function attachTo(iterable $documents, Model $documentable): void
    {
        $ids = collect($documents)->pluck('id')->filter()->values()->all();

        if ($ids === []) {
            return;
        }

        Document::whereIn('id', $ids)->update([
            'documentable_type' => $documentable->getMorphClass(),
            'documentable_id' => $documentable->getKey(),
        ]);
    }

    /**
     * Buat URL akses berkas untuk Blade (tautan publik langsung atau tautan sementara bertanda tangan).
     */
    public function url(Document|string|null $target, ?int $ttlMinutes = null, ?string $disk = null): ?string
    {
        $resolved = $this->resolveTarget($target, $disk);

        if ($resolved === null) {
            return null;
        }

        [$targetDisk, $path, $visibility] = $resolved;

        try {
            $storage = Storage::disk($targetDisk);

            if ($this->isLocalDriver($targetDisk) && ! $storage->exists($path)) {
                return null;
            }

            if ($visibility === 'public') {
                return $storage->url($path);
            }

            $expiresAt = now()->addMinutes($ttlMinutes ?? (int) config('documents.url_ttl_minutes', 20));

            return $storage->temporaryUrl($path, $expiresAt);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Buat URL unduh berkas (`attachment`).
     */
    public function downloadUrl(Document|string|null $target, ?int $ttlMinutes = null, ?string $disk = null): ?string
    {
        $resolved = $this->resolveTarget($target, $disk);

        if ($resolved === null) {
            return null;
        }

        [$targetDisk, $path, $visibility, $filename] = $resolved;

        try {
            $storage = Storage::disk($targetDisk);

            if ($this->isLocalDriver($targetDisk) && ! $storage->exists($path)) {
                return null;
            }

            if ($visibility === 'public') {
                return $storage->url($path);
            }

            $expiresAt = now()->addMinutes($ttlMinutes ?? (int) config('documents.url_ttl_minutes', 20));

            if ($this->isLocalDriver($targetDisk)) {
                return URL::temporarySignedRoute('foto', $expiresAt, ['p' => $path, 'download' => 1]);
            }

            return $storage->temporaryUrl($path, $expiresAt, [
                'ResponseContentDisposition' => 'attachment; filename="'.str_replace('"', '', $filename).'"',
            ]);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, Document|string|null>|null  $targets
     * @return list<string>
     */
    public function urls(?array $targets, ?int $ttlMinutes = null, ?string $disk = null): array
    {
        return collect($targets ?? [])
            ->map(fn ($target) => $this->url($target, $ttlMinutes, $disk))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Hapus berkas dari disk beserta catatan `Document`-nya.
     *
     * @param  Document|string|iterable<int, Document|string|null>|null  $targets
     */
    public function delete(Document|string|iterable|null $targets, ?string $disk = null): void
    {
        if ($targets === null) {
            return;
        }

        $items = ($targets instanceof Document || is_string($targets)) ? [$targets] : $targets;

        foreach ($items as $item) {
            if ($item instanceof Document) {
                if ($item->path !== '') {
                    Storage::disk($item->disk)->delete($item->path);
                }
                $item->delete();

                continue;
            }

            if (! is_string($item) || $item === '') {
                continue;
            }

            $targetDisk = $disk ?: $this->defaultDisk();
            Storage::disk($targetDisk)->delete($item);
            Document::where('disk', $targetDisk)->where('path', $item)->delete();
        }
    }

    /**
     * Kecilkan foto yang baru diunggah (sisi terpanjang maks. MAX_SIDE, JPEG kualitas QUALITY).
     * Mengembalikan path baru (ekstensi .jpg); foto yang tak bisa diproses dibiarkan apa adanya.
     */
    public function compressImage(string $path, ?string $disk = null, ?int $maxSide = null, ?int $quality = null): string
    {
        $disk = $disk ?: $this->defaultDisk();
        $maxSide = $maxSide ?? (int) config('documents.image_max_side', 1600);
        $quality = $quality ?? (int) config('documents.image_quality', 80);
        $storage = Storage::disk($disk);

        try {
            $contents = $storage->get($path);

            if (! is_string($contents)) {
                return $path;
            }

            $img = @imagecreatefromstring($contents);

            if (! $img) {
                return $path;
            }

            $w = imagesx($img);
            $h = imagesy($img);
            $scale = min(1, $maxSide / max($w, $h));
            $out = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
            imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
            imagecopyresampled($out, $img, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);

            ob_start();
            imagejpeg($out, null, $quality);
            $jpeg = (string) ob_get_clean();

            $new = preg_replace('/\.[A-Za-z0-9]+$/', '', $path).'.jpg';
            $storage->put($new, $jpeg);

            if ($new !== $path) {
                $storage->delete($path);
            }

            return $new;
        } catch (\Throwable) {
            return $path;
        }
    }

    /**
     * @param  array<int, string|null>  $paths
     * @return list<string>
     */
    public function compressImages(array $paths, ?string $disk = null): array
    {
        $disk = $disk ?: $this->defaultDisk();

        return collect($paths)
            ->filter(fn ($p) => is_string($p) && $p !== '')
            ->map(fn (string $path) => $this->compressImage($path, $disk))
            ->values()
            ->all();
    }

    private function createRecord(
        string $disk,
        string $path,
        string $originalName,
        string $visibility,
        ?Model $documentable,
        ?User $uploadedBy,
        ?string $collection,
        ?string $fallbackMime = null,
    ): Document {
        $storage = Storage::disk($disk);

        try {
            $size = (int) $storage->size($path);
        } catch (\Throwable) {
            $size = 0;
        }

        try {
            $mimeType = $storage->mimeType($path) ?: $fallbackMime;
        } catch (\Throwable) {
            $mimeType = $fallbackMime;
        }

        return Document::create([
            'disk' => $disk,
            'path' => $path,
            'original_name' => mb_substr($originalName, 0, 255),
            'mime_type' => $mimeType ? mb_substr($mimeType, 0, 120) : null,
            'size' => $size,
            'visibility' => $visibility,
            'collection' => $collection ? mb_substr($collection, 0, 80) : null,
            'documentable_type' => $documentable?->getMorphClass(),
            'documentable_id' => $documentable?->getKey(),
            'uploaded_by' => $uploadedBy?->getKey() ?? Auth::id(),
        ]);
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string}|null
     */
    private function resolveTarget(Document|string|null $target, ?string $explicitDisk): ?array
    {
        if ($target === null || $target === '') {
            return null;
        }

        if ($target instanceof Document) {
            return [$target->disk, $target->path, $target->visibility, $target->original_name];
        }

        $path = $target;

        if ($explicitDisk !== null) {
            return [$explicitDisk, $path, $this->resolveVisibility($explicitDisk), basename($path)];
        }

        $defaultDisk = $this->defaultDisk();
        $publicDisk = $this->publicDisk();

        if ($this->isLocalDriver($defaultDisk)) {
            if (Storage::disk($defaultDisk)->exists($path)) {
                return [$defaultDisk, $path, $this->resolveVisibility($defaultDisk), basename($path)];
            }

            if ($publicDisk !== $defaultDisk && Storage::disk($publicDisk)->exists($path)) {
                return [$publicDisk, $path, 'public', basename($path)];
            }

            $record = Document::where('path', $path)->first();

            if ($record) {
                return [$record->disk, $record->path, $record->visibility, $record->original_name];
            }

            return null;
        }

        $record = Document::where('path', $path)->first();

        if ($record) {
            return [$record->disk, $record->path, $record->visibility, $record->original_name];
        }

        if ($publicDisk !== $defaultDisk && Storage::disk($publicDisk)->exists($path)) {
            return [$publicDisk, $path, 'public', basename($path)];
        }

        return [$defaultDisk, $path, $this->resolveVisibility($defaultDisk), basename($path)];
    }

    private function isLocalDriver(string $disk): bool
    {
        return config("filesystems.disks.{$disk}.driver") === 'local';
    }

    private function inferCollection(string $directory): ?string
    {
        $clean = trim($directory, './');

        if ($clean === '') {
            return null;
        }

        return explode('/', $clean)[0];
    }

    private function storeFromPathname(UploadedFile $file, string $directory, string $disk, string $visibility): string
    {
        $sourcePath = $file->getPathname();

        if ($sourcePath === '' || ! is_file($sourcePath) || ! is_readable($sourcePath)) {
            throw new RuntimeException('Berkas unggahan tidak memiliki lokasi sementara yang dapat dibaca.');
        }

        $path = trim($directory.'/'.$file->hashName(), '/');

        if ($path === '') {
            throw new RuntimeException('Lokasi tujuan berkas unggahan tidak boleh kosong.');
        }

        $stream = fopen($sourcePath, 'r');

        if (! is_resource($stream)) {
            throw new RuntimeException('Berkas unggahan tidak dapat dibuka dari lokasi sementaranya.');
        }

        try {
            $stored = Storage::disk($disk)->put($path, $stream, [
                'visibility' => $visibility,
            ]);
        } finally {
            fclose($stream);
        }

        if (! $stored) {
            throw new RuntimeException('Gagal menyimpan berkas yang diunggah.');
        }

        return $path;
    }
}
