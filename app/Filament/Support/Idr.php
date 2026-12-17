<?php

namespace App\Filament\Support;

/**
 * Format Rupiah konsisten dengan sisi Inertia/React aplikasi ini
 * (`'Rp' + Math.round(n).toLocaleString('id-ID')` — bulat, tanpa desimal,
 * pemisah ribuan titik). `Table/Infolist ->money('IDR')` bawaan Filament
 * menghasilkan format generik "IDR 500,000.00" (ikut APP_LOCALE=en) yang beda
 * dari kebiasaan tampilan aplikasi ini — dipakai bareng `formatStateUsing()`
 * sebagai gantinya, ditemukan lewat verifikasi Playwright Fase 4.
 */
class Idr
{
    public static function format(int|float|string|null $value): string
    {
        return 'Rp'.number_format((float) $value, 0, ',', '.');
    }
}
