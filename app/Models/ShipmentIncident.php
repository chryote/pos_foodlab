<?php

namespace App\Models;

use App\Models\Concerns\HasDocuments;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Kendala pengiriman yang dilaporkan SPV Pengiriman (rusak, hilang, ditunda, ditolak outlet, ...). Hanya menambah. */
#[Fillable(['shipment_id', 'type', 'note', 'photo_paths', 'reported_by'])]
class ShipmentIncident extends Model
{
    use HasDocuments;

    protected function casts(): array
    {
        return ['photo_paths' => 'array'];
    }

    public function shipment()
    {
        return $this->belongsTo(Shipment::class);
    }

    public function reportedBy()
    {
        return $this->belongsTo(User::class, 'reported_by');
    }
}
