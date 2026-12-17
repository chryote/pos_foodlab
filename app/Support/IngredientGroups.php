<?php

namespace App\Support;

/**
 * Kelompok tampil bahan di layar kasir (Closing Stock, Penerimaan Barang): 35+ bahan dibagi per jenis agar mudah dihitung dan
 * dicari. Dikelompokkan dari awalan kode master item (RM-COF-001 -> COF); kode di luar daftar masuk "Lainnya".
 */
class IngredientGroups
{
    /** awalan => [label, urutan] */
    private const MAP = [
        'RM-COF' => ['Kopi & premix', 10],
        'RM-MIX' => ['Kopi & premix', 10],
        'RM-DAI' => ['Susu & krimer', 20],
        'RM-CRM' => ['Susu & krimer', 20],
        'RM-SUG' => ['Gula & sirup', 30],
        'RM-SYR' => ['Gula & sirup', 30],
        'RM-CHO' => ['Cokelat, teh & matcha', 40],
        'RM-TEA' => ['Cokelat, teh & matcha', 40],
        'RM-FLV' => ['Cokelat, teh & matcha', 40],
        'RM-TOP' => ['Topping', 50],
        'RM-WAT' => ['Air & es', 60],
        'RM-ICE' => ['Air & es', 60],
        'PK-CUP' => ['Cup, tutup & sedotan', 70],
        'PK-LID' => ['Cup, tutup & sedotan', 70],
        'PK-SEAL' => ['Cup, tutup & sedotan', 70],
        'PK-STR' => ['Cup, tutup & sedotan', 70],
        'PK-BAG' => ['Kantong & tisu', 80],
        'PK-NAP' => ['Kantong & tisu', 80],
    ];

    /** @return array{label: string, order: int} */
    public static function for(?string $code): array
    {
        $prefix = implode('-', array_slice(explode('-', (string) $code), 0, 2));
        [$label, $order] = self::MAP[$prefix] ?? ['Lainnya', 99];

        return ['label' => $label, 'order' => $order];
    }
}
