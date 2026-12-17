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
        $this->call([
            PilotOutletSeeder::class,
            CompanyStructureSeeder::class,
            ProductCatalogSeeder::class,
            RecipeDummySeeder::class,
        ]);

        if (! app()->isProduction()) {
            $scale = (int) config('seeding.scale', 0);

            if ($scale > 0) {
                $seeder = app(DevelopmentSeeder::class)->withScale($scale);

                if ($this->container) {
                    $seeder->setContainer($this->container);
                }

                if ($this->command) {
                    $seeder->setCommand($this->command);
                }

                $seeder->run();
            }
        }
    }
}
