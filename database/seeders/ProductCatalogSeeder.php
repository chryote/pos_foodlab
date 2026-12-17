<?php

namespace Database\Seeders;

use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class ProductCatalogSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $categories = collect([
            'Kopi' => ProductCategory::create(['name' => 'Kopi']),
            'Non-Kopi' => ProductCategory::create(['name' => 'Non-Kopi']),
        ]);

        $products = [
            ['name' => 'Kopi Hitam', 'price' => 8000, 'category' => 'Kopi'],
            ['name' => 'Kopi Susu Gula Aren', 'price' => 13000, 'category' => 'Kopi'],
            ['name' => 'Cappuccino', 'price' => 15000, 'category' => 'Kopi'],
            ['name' => 'Kopi Susu Original', 'price' => 12000, 'category' => 'Kopi'],
            ['name' => 'Teh Manis', 'price' => 7000, 'category' => 'Non-Kopi'],
            ['name' => 'Coklat Susu', 'price' => 13000, 'category' => 'Non-Kopi'],
            ['name' => 'Matcha Latte', 'price' => 16000, 'category' => 'Non-Kopi'],
        ];

        foreach ($products as $p) {
            Product::create([
                'category_id' => $categories[$p['category']]->id,
                'name' => $p['name'],
                'price' => $p['price'],
            ]);
        }

        // Master item (bahan baku, kemasan) dimuat ItemMasterSeeder lewat RecipeDummySeeder.
    }
}
