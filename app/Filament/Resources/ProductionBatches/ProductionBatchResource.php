<?php

namespace App\Filament\Resources\ProductionBatches;

use App\Filament\Resources\ProductionBatches\Pages\ListProductionBatches;
use App\Filament\Resources\ProductionBatches\Pages\ViewProductionBatch;
use App\Filament\Resources\ProductionBatches\Schemas\ProductionBatchInfolist;
use App\Filament\Resources\ProductionBatches\Tables\ProductionBatchesTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\ProductionBatch;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Migrasi SCM ke Filament (2026-09-23) — SPV Produksi. Batch produksi TIDAK
 * dibuat lewat form Create standar, cuma lewat aksi header "Mulai Produksi"
 * (pilih PO yang sudah disetujui SPV Regional) yang memanggil
 * ProductionBatchService::start() apa adanya; "Selesaikan Produksi" (row
 * action) memanggil ProductionBatchService::finish() apa adanya. Logic
 * bisnis TIDAK ditulis ulang — Filament cuma lapisan UI baru menggantikan
 * `Scm/Dev/Production.jsx` (Inertia).
 */
class ProductionBatchResource extends Resource
{
    protected static ?string $model = ProductionBatch::class;

    protected static ?string $recordTitleAttribute = 'batch_no';

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        return ['PO' => $record->purchaseOrder?->po_no ?? '—', 'Status' => $record->status];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?string $navigationLabel = 'Batch Produksi';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return 'Produksi';
    }

    protected static ?string $modelLabel = 'Batch Produksi';

    protected static ?string $pluralModelLabel = 'Batch Produksi';

    public static function shouldRegisterNavigation(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ProductionBatchInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProductionBatchesTable::configure($table);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProductionBatches::route('/'),
            'view' => ViewProductionBatch::route('/{record}'),
        ];
    }
}
