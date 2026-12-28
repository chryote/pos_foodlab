<?php

namespace App\Models;

use App\Models\Concerns\HasDocuments;
use App\Services\DocumentService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['category_id', 'name', 'price', 'is_active', 'photo_path'])]
class Product extends Model
{
    use HasDocuments;

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function category()
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    public function ingredients()
    {
        return $this->hasMany(ProductIngredient::class);
    }

    public function schedules()
    {
        return $this->hasMany(MenuSchedule::class);
    }

    /**
     * Biaya bahan per 1 porsi: resep x harga serah (jatuh ke biaya produksi bila harga serah kosong). Memuat `ingredients.ingredient`
     * bila belum (daftar sebaiknya eager load agar tidak N+1).
     */
    public function recipeCost(): float
    {
        $this->loadMissing('ingredients.ingredient');

        return (float) $this->ingredients->sum(function ($line) {
            $i = $line->ingredient;
            $price = (float) $i->transfer_price > 0 ? (float) $i->transfer_price : (float) $i->cost_per_unit;

            return (float) $line->qty_per_unit * $price;
        });
    }

    public function ledgerRecipeCostSnapshot(): ?float
    {
        $this->loadMissing('ingredients.ingredient');

        if ($this->ingredients->isEmpty()) {
            return null;
        }

        foreach ($this->ingredients as $line) {
            $ingredient = $line->ingredient;
            $unitCost = (float) $ingredient?->transfer_price > 0
                ? (float) $ingredient->transfer_price
                : (float) $ingredient?->cost_per_unit;

            if (! $ingredient || $unitCost <= 0) {
                return null;
            }
        }

        return round($this->recipeCost(), 4);
    }

    /** Margin (persen) terhadap harga jual; null bila harga 0. */
    public function marginPercent(): ?float
    {
        $price = (float) $this->price;

        return $price > 0 ? round(($price - $this->recipeCost()) / $price * 100, 1) : null;
    }

    /**
     * URL akses foto menu lewat DocumentService (publik langsung atau tautan sementara bertanda tangan).
     */
    public function photoUrl(?int $ttlMinutes = null): ?string
    {
        $document = $this->relationLoaded('documents')
            ? $this->documents->sortByDesc('id')->first()
            : $this->documents()->latest('id')->first();

        if ($document) {
            return $document->url($ttlMinutes);
        }

        if (! filled($this->photo_path)) {
            return null;
        }

        return app(DocumentService::class)->url($this->photo_path, $ttlMinutes);
    }

    /**
     * Sinkronkan kolom `photo_path` dengan catatan `Document` dan bersihkan berkas lama saat foto diganti/dihapus.
     */
    public function syncPhotoDocument(?string $previousPath = null, ?User $uploadedBy = null): void
    {
        $documents = app(DocumentService::class);
        $currentPath = filled($this->photo_path) ? (string) $this->photo_path : null;
        $existingDocs = $this->documents()->where('collection', 'products')->get();
        $targetDisk = $existingDocs->sortByDesc('id')->first()?->disk ?? $documents->defaultDisk();

        foreach ($existingDocs as $doc) {
            if ($doc->path !== $currentPath) {
                $documents->delete($doc);
            }
        }

        if (filled($previousPath) && $previousPath !== $currentPath && ! $existingDocs->contains('path', $previousPath)) {
            $documents->delete($previousPath, $targetDisk);
        }

        if ($currentPath === null) {
            return;
        }

        if ($existingDocs->contains('path', $currentPath)) {
            return;
        }

        $doc = $documents->registerExisting(
            path: $currentPath,
            disk: $targetDisk,
            visibility: $documents->resolveVisibility($targetDisk),
            documentable: $this,
            uploadedBy: $uploadedBy,
            collection: 'products',
            compressImage: true,
        );

        if ($doc->path !== $currentPath) {
            $this->updateQuietly(['photo_path' => $doc->path]);
        }
    }
}
