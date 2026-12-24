<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Catatan kegagalan koneksi atau cetak printer thermal (Bluetooth/USB) untuk investigasi teknis di sisi server.
 */
#[Fillable([
    'outlet_id',
    'user_id',
    'mode',
    'operation',
    'printer_name',
    'device_label',
    'error_name',
    'error_message',
    'duration_ms',
    'bytes_total',
    'bytes_sent',
    'device_info',
    'handshake',
    'metrics',
    'user_agent',
    'ip_address',
    'created_at',
])]
class PrinterConnectionLog extends Model
{
    public $timestamps = false;

    public const MODE_LABELS = [
        'bluetooth' => 'Bluetooth',
        'usb' => 'USB',
        'browser' => 'Dialog Peramban',
    ];

    public const OPERATION_LABELS = [
        'pair' => 'Hubungkan Printer',
        'test_print' => 'Uji Cetak',
        'print' => 'Cetak Struk',
        'open_drawer' => 'Buka Laci Kas',
    ];

    protected function casts(): array
    {
        return [
            'duration_ms' => 'integer',
            'bytes_total' => 'integer',
            'bytes_sent' => 'integer',
            'device_info' => 'array',
            'handshake' => 'array',
            'metrics' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
