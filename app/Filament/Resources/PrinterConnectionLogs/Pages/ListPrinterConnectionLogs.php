<?php

namespace App\Filament\Resources\PrinterConnectionLogs\Pages;

use App\Filament\Resources\PrinterConnectionLogs\PrinterConnectionLogResource;
use Filament\Resources\Pages\ListRecords;

class ListPrinterConnectionLogs extends ListRecords
{
    protected static string $resource = PrinterConnectionLogResource::class;
}
