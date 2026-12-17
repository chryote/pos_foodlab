<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Tagihan selisih penerimaan: nilai kekurangan barang yang ditagihkan ke PT penanggung (lihat migrasi
 * `create_receiving_claims`). Dibuat oleh `DeliveryInvoiceService::approve`, diselesaikan lewat `settleClaim`.
 */
#[Fillable(['delivery_invoice_id', 'responsible', 'company_id', 'amount', 'status', 'created_by', 'settled_by', 'settled_at', 'settle_note'])]
class ReceivingClaim extends Model
{
    public const STATUS_LABELS = [
        'ditagihkan' => 'Ditagihkan',
        'diselesaikan' => 'Diselesaikan',
        'ditanggung_outlet' => 'Ditanggung outlet',
    ];

    public const STATUS_COLORS = [
        'ditagihkan' => 'warning',
        'diselesaikan' => 'success',
        'ditanggung_outlet' => 'gray',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'settled_at' => 'datetime',
        ];
    }

    public function deliveryInvoice()
    {
        return $this->belongsTo(DeliveryInvoice::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function settledBy()
    {
        return $this->belongsTo(User::class, 'settled_by');
    }
}
