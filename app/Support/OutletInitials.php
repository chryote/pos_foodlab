<?php

namespace App\Support;

/**
 * Inisial dua huruf untuk lencana outlet di header kasir.
 *   - Nama satu kata: huruf pertama + konsonan pertama setelah vokal pertama (Caturtunggal -> CT, Terban -> TR).
 *   - Nama banyak kata: huruf pertama dua kata pertama (Kotabaru Selatan -> KS).
 */
class OutletInitials
{
    public static function for(string $name): string
    {
        $words = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $letters = fn (string $s) => preg_replace('/[^A-Za-z]/', '', $s);

        if (count($words) >= 2) {
            return strtoupper(mb_substr($letters($words[0]), 0, 1).mb_substr($letters($words[1]), 0, 1));
        }

        $word = $letters($words[0] ?? '');

        if ($word === '') {
            return '?';
        }

        if (preg_match('/^(.)[aeiou]+([^aeiou])/i', $word, $m)) {
            return strtoupper($m[1].$m[2]);
        }

        return strtoupper(substr($word, 0, 2));
    }
}
