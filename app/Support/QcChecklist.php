<?php

namespace App\Support;

/** Daftar periksa QC paket (`config/qc.php`). */
class QcChecklist
{
    /** @return array<string, string> kunci => label */
    public static function items(): array
    {
        return config('qc.checklist');
    }

    /** @return list<string> semua kunci — "semua poin dicentang". */
    public static function allChecked(): array
    {
        return array_keys(self::items());
    }

    /** @param  array<int, string>  $checked @return list<string> poin yang belum dicentang */
    public static function missing(array $checked): array
    {
        return array_values(array_diff(self::allChecked(), $checked));
    }
}
