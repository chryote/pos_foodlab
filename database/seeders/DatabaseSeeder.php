<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(PilotOutletSeeder::class);
        $this->call(ProductCatalogSeeder::class);
        $this->call(CompanyStructureSeeder::class);
        $this->call(RecipeDummySeeder::class);
    }
}
