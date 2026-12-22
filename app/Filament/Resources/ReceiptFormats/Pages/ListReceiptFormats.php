<?php

namespace App\Filament\Resources\ReceiptFormats\Pages;

use App\Filament\Resources\ReceiptFormats\ReceiptFormatResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReceiptFormats extends ListRecords
{
    protected static string $resource = ReceiptFormatResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Tambah Format Nota'),
        ];
    }
}
