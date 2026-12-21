<?php

namespace App\Models;

use App\Models\Concerns\HasDocuments;
use App\Services\DocumentService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'embedding_data', 'photo_path', 'enrolled_at'])]
class FaceEnrollment extends Model
{
    use HasDocuments;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'enrolled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function photoUrl(): ?string
    {
        return app(DocumentService::class)->url($this->photo_path);
    }
}
