<?php

namespace App\Models;

use App\Models\Concerns\HasDocuments;
use App\Services\DocumentService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['outlet_id', 'header_image_path', 'qris_image_path', 'header_subtitle', 'footer_text', 'is_active', 'updated_by'])]
class ReceiptFormat extends Model
{
    use HasDocuments;

    public const DEFAULT_SUBTITLE = 'Kopi Booth';

    public const DEFAULT_FOOTER = "Terima kasih!\nSelamat menikmati";

    protected static function booted(): void
    {
        static::deleting(function (ReceiptFormat $format): void {
            $format->deleteAllDocuments();
        });
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Susun konfigurasi nota efektif untuk satu outlet (override outlet + fallback bawaan global).
     *
     * @return array{headerImageUrl:?string, qrisImageUrl:?string, headerSubtitle:string, footerLines:list<string>}
     */
    public static function forOutlet(?int $outletId = null): array
    {
        $global = static::with('documents')
            ->whereNull('outlet_id')
            ->where('is_active', true)
            ->first();

        $override = $outletId !== null
            ? static::with('documents')
                ->where('outlet_id', $outletId)
                ->where('is_active', true)
                ->first()
            : null;

        $headerSubtitle = filled($override?->header_subtitle)
            ? (string) $override->header_subtitle
            : (filled($global?->header_subtitle) ? (string) $global->header_subtitle : self::DEFAULT_SUBTITLE);

        $footerRaw = filled($override?->footer_text)
            ? (string) $override->footer_text
            : (filled($global?->footer_text) ? (string) $global->footer_text : self::DEFAULT_FOOTER);

        $footerLines = collect(preg_split('/\r\n|\r|\n/', $footerRaw) ?: [])
            ->map(fn (string $line): string => trim($line))
            ->filter()
            ->values()
            ->all();

        return [
            'headerImageUrl' => $override?->headerImageUrl(60 * 24) ?? $global?->headerImageUrl(60 * 24),
            'qrisImageUrl' => $override?->qrisImageUrl(60 * 24) ?? $global?->qrisImageUrl(60 * 24),
            'headerSubtitle' => $headerSubtitle,
            'footerLines' => $footerLines,
        ];
    }

    public function headerImageUrl(?int $ttlMinutes = null): ?string
    {
        return $this->resolveImageUrl($this->header_image_path, 'receipt-headers', $ttlMinutes);
    }

    public function qrisImageUrl(?int $ttlMinutes = null): ?string
    {
        return $this->resolveImageUrl($this->qris_image_path, 'receipt-qris', $ttlMinutes);
    }

    public function syncImageDocuments(?string $previousHeaderPath = null, ?string $previousQrisPath = null, ?User $uploadedBy = null): void
    {
        $this->syncSingleCollection($this->header_image_path, $previousHeaderPath, 'receipt-headers', $uploadedBy);
        $this->syncSingleCollection($this->qris_image_path, $previousQrisPath, 'receipt-qris', $uploadedBy);
    }

    public function deleteAllDocuments(): void
    {
        $documents = app(DocumentService::class);
        $docs = $this->documents()->get();

        if ($docs->isNotEmpty()) {
            $documents->delete($docs);
        }

        foreach ([$this->header_image_path, $this->qris_image_path] as $path) {
            if (filled($path) && ! $docs->contains('path', $path)) {
                $documents->delete($path);
            }
        }
    }

    private function resolveImageUrl(?string $path, string $collection, ?int $ttlMinutes = null): ?string
    {
        $document = $this->relationLoaded('documents')
            ? $this->documents->where('collection', $collection)->sortByDesc('id')->first()
            : $this->documents()->where('collection', $collection)->latest('id')->first();

        if ($document) {
            return $document->url($ttlMinutes);
        }

        if (! filled($path)) {
            return null;
        }

        return app(DocumentService::class)->url($path, $ttlMinutes);
    }

    private function syncSingleCollection(?string $currentPath, ?string $previousPath, string $collection, ?User $uploadedBy): void
    {
        $documents = app(DocumentService::class);
        $current = filled($currentPath) ? (string) $currentPath : null;
        $existingDocs = $this->documents()->where('collection', $collection)->get();
        $targetDisk = $existingDocs->sortByDesc('id')->first()?->disk ?? $documents->defaultDisk();

        foreach ($existingDocs as $doc) {
            if ($doc->path !== $current) {
                $documents->delete($doc);
            }
        }

        if (filled($previousPath) && $previousPath !== $current && ! $existingDocs->contains('path', $previousPath)) {
            $documents->delete($previousPath, $targetDisk);
        }

        if ($current === null || $existingDocs->contains('path', $current)) {
            return;
        }

        $documents->registerExisting(
            path: $current,
            disk: $targetDisk,
            visibility: $documents->resolveVisibility($targetDisk),
            documentable: $this,
            uploadedBy: $uploadedBy,
            collection: $collection,
            compressImage: false,
        );
    }
}
