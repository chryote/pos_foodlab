<?php

namespace Database\Seeders;

use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use Illuminate\Database\Seeder;

/**
 * Menu & resep AWAL (2026-10-04), dibentuk dari master item bisnis kopi (ItemMasterSeeder): 20 menu yang memakai 35 dari 42
 * bahan. Takaran per 1 cup dan harga jual adalah ASUMSI (klien belum punya daftar menu resmi) — harga dihitung dari biaya
 * bahan (harga serah) dengan target margin sekitar 45%; menu lama tidak diturunkan harganya. Setelah ada daftar resmi, ubah lewat
 * layar Admin "Menu & Resep" (bukan lewat seeder). Satuan resep = satuan stok (g / ml / pcs).
 *
 * Idempoten: nama menu sebagai kunci; resep disinkronkan penuh (baris yang tidak ada di sini dihapus).
 */
class RecipeDummySeeder extends Seeder
{
    /** [nama, kategori, harga, [kode item => takaran per 1 cup]] */
    private const MENU = [
        ['Kopi Hitam', 'Kopi', 8000, ['RM-COF-002' => 3, 'RM-SUG-001' => 8, 'RM-WAT-001' => 150, 'PK-CUP-008' => 1, 'PK-LID-008' => 1, 'PK-NAP-001' => 1]],
        ['Americano', 'Kopi', 12000, ['RM-COF-003' => 6, 'RM-WAT-001' => 150, 'RM-ICE-001' => 120, 'PK-CUP-012' => 1, 'PK-LID-012' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
        ['Cappuccino', 'Kopi', 15000, ['RM-COF-003' => 6, 'RM-DAI-001' => 150, 'RM-SUG-001' => 8, 'PK-CUP-012' => 1, 'PK-LID-012' => 1, 'PK-NAP-001' => 1]],
        ['Kopi Susu Original', 'Kopi', 12000, ['RM-COF-002' => 4, 'RM-DAI-001' => 100, 'RM-SUG-001' => 12, 'RM-ICE-001' => 100, 'PK-CUP-012' => 1, 'PK-LID-012' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
        ['Kopi Susu Gula Aren', 'Kopi', 16000, ['RM-COF-003' => 6, 'RM-DAI-001' => 120, 'RM-SUG-003' => 25, 'RM-ICE-001' => 130, 'PK-CUP-016' => 1, 'PK-SEAL-001' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
        ['Latte', 'Kopi', 11000, ['RM-MIX-001' => 25, 'RM-WAT-001' => 150, 'PK-CUP-012' => 1, 'PK-LID-012' => 1, 'PK-NAP-001' => 1]],
        ['Vanilla Latte', 'Kopi', 11000, ['RM-MIX-002' => 25, 'RM-WAT-001' => 150, 'PK-CUP-012' => 1, 'PK-LID-012' => 1, 'PK-NAP-001' => 1]],
        ['Cappuccino Caramel', 'Kopi', 11000, ['RM-MIX-003' => 25, 'RM-WAT-001' => 150, 'PK-CUP-012' => 1, 'PK-LID-012' => 1, 'PK-NAP-001' => 1]],
        ['Caramel Latte', 'Kopi', 22000, ['RM-COF-003' => 6, 'RM-DAI-001' => 120, 'RM-SYR-001' => 20, 'RM-TOP-003' => 8, 'RM-ICE-001' => 120, 'PK-CUP-016' => 1, 'PK-SEAL-001' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
        ['Hazelnut Latte', 'Kopi', 20000, ['RM-COF-003' => 6, 'RM-DAI-001' => 120, 'RM-SYR-003' => 20, 'RM-ICE-001' => 120, 'PK-CUP-016' => 1, 'PK-SEAL-001' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
        ['Kopi Kelapa', 'Kopi', 17000, ['RM-COF-003' => 6, 'RM-DAI-001' => 100, 'RM-SYR-004' => 15, 'RM-SUG-001' => 8, 'RM-ICE-001' => 120, 'PK-CUP-016' => 1, 'PK-SEAL-001' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
        ['Teh Manis', 'Non-Kopi', 7000, ['RM-TEA-001' => 3, 'RM-SUG-001' => 15, 'RM-WAT-001' => 200, 'RM-ICE-001' => 130, 'PK-CUP-016' => 1, 'PK-LID-016' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
        ['Teh Tarik', 'Non-Kopi', 10000, ['RM-TEA-001' => 3, 'RM-DAI-002' => 60, 'RM-SUG-001' => 12, 'RM-WAT-001' => 150, 'PK-CUP-012' => 1, 'PK-LID-012' => 1, 'PK-NAP-001' => 1]],
        ['Teh Susu Boba', 'Non-Kopi', 12000, ['RM-TEA-001' => 3, 'RM-DAI-001' => 100, 'RM-SUG-001' => 12, 'RM-TOP-013' => 40, 'RM-WAT-001' => 80, 'RM-ICE-001' => 100, 'PK-CUP-016' => 1, 'PK-SEAL-001' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
        ['Coklat Susu', 'Non-Kopi', 17000, ['RM-CHO-001' => 25, 'RM-DAI-001' => 150, 'RM-ICE-001' => 130, 'PK-CUP-016' => 1, 'PK-LID-016' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
        ['Milo', 'Non-Kopi', 15000, ['RM-CHO-002' => 25, 'RM-DAI-001' => 120, 'RM-WAT-001' => 30, 'RM-ICE-001' => 120, 'PK-CUP-016' => 1, 'PK-SEAL-001' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
        ['Coklat Cookies', 'Non-Kopi', 26000, ['RM-CHO-001' => 25, 'RM-DAI-001' => 120, 'RM-TOP-012' => 15, 'RM-TOP-001' => 20, 'RM-TOP-014' => 5, 'RM-ICE-001' => 100, 'PK-CUP-016' => 1, 'PK-SEAL-001' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
        ['Matcha Latte', 'Non-Kopi', 17000, ['RM-FLV-001' => 8, 'RM-DAI-001' => 150, 'RM-SUG-001' => 10, 'RM-ICE-001' => 130, 'PK-CUP-016' => 1, 'PK-LID-016' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
        ['Matcha Oat', 'Non-Kopi', 23000, ['RM-FLV-001' => 8, 'RM-DAI-003' => 120, 'RM-SUG-001' => 8, 'RM-ICE-001' => 120, 'PK-CUP-016' => 1, 'PK-SEAL-001' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
        ['Es Kelapa Susu', 'Non-Kopi', 14000, ['RM-TOP-011' => 20, 'RM-TOP-010' => 15, 'RM-DAI-001' => 100, 'RM-SUG-001' => 10, 'RM-ICE-001' => 120, 'PK-CUP-016' => 1, 'PK-SEAL-001' => 1, 'PK-STR-001' => 1, 'PK-NAP-001' => 1]],
    ];

    public function run(): void
    {
        $this->call(ItemMasterSeeder::class);

        $ingredients = Ingredient::pluck('id', 'code');

        foreach (self::MENU as [$name, $category, $price, $recipe]) {
            $categoryId = ProductCategory::firstOrCreate(['name' => $category])->id;
            $product = Product::updateOrCreate(['name' => $name], ['category_id' => $categoryId, 'price' => $price, 'is_active' => true]);

            foreach ($recipe as $code => $qty) {
                ProductIngredient::updateOrCreate(
                    ['product_id' => $product->id, 'ingredient_id' => $ingredients[$code]],
                    ['qty_per_unit' => $qty]
                );
            }

            ProductIngredient::where('product_id', $product->id)->whereNotIn('ingredient_id', collect($recipe)->keys()->map(fn ($c) => $ingredients[$c]))->delete();
        }
    }
}
