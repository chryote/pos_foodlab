<?php

namespace App\Models;

use App\Services\DocumentService;
use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Metadata berkas unggahan (server lokal maupun bucket object storage seperti S3).
 */
#[Fillable([
    'uuid',
    'disk',
    'path',
    'original_name',
    'mime_type',
    'size',
    'visibility',
    'collection',
    'documentable_type',
    'documentable_id',
    'uploaded_by',
])]
class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (self $document): void {
            if (! $document->uuid) {
                $document->uuid = (string) Str::uuid();
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
        ];
    }

    public function documentable(): MorphTo
    {
        return $this->morphTo();
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function url(?int $ttlMinutes = null): ?string
    {
        return app(DocumentService::class)->url($this, $ttlMinutes);
    }

    public function downloadUrl(?int $ttlMinutes = null): ?string
    {
        return app(DocumentService::class)->downloadUrl($this, $ttlMinutes);
    }

    public function exists(): bool
    {
        return Storage::disk($this->disk)->exists($this->path);
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime_type, 'image/');
    }
}
