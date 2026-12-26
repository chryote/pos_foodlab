<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['scope', 'key', 'request_hash', 'status', 'resource_type', 'resource_id', 'response_data', 'expires_at'])]
class IdempotencyKey extends Model
{
    protected function casts(): array
    {
        return [
            'response_data' => 'array',
            'expires_at' => 'datetime',
        ];
    }
}
