<?php

namespace App\Filament\Resources\ProductionSettings\Pages;

use App\Filament\Resources\ProductionSettings\ProductionSettingResource;
use App\Models\Ingredient;
use App\Models\ProductionSetting;
use Filament\Resources\Pages\ListRecords;

class ListProductionSettings extends ListRecords
{
    protected static string $resource = ProductionSettingResource::class;

    public function mount(): void
    {
        // Pastikan setiap bahan punya baris (bahan baru otomatis muncul, nilai 0 = tidak dipantau).
        Ingredient::whereDoesntHave('productionSetting')->get()->each(
            fn (Ingredient $i) => ProductionSetting::create(['ingredient_id' => $i->id])
        );

        parent::mount();
    }
}
