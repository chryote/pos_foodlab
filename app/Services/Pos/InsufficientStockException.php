<?php

namespace App\Services\Pos;

use RuntimeException;

/** Stok bahan outlet tidak cukup untuk pesanan (mode blokir). Pesan sudah siap ditampilkan ke kasir. */
class InsufficientStockException extends RuntimeException
{
}
