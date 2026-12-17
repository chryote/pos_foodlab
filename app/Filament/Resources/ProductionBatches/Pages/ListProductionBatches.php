<?php

namespace App\Filament\Resources\ProductionBatches\Pages;

use App\Filament\Resources\ProductionBatches\ProductionBatchResource;
use App\Filament\Resources\ProductionOrders\ProductionOrderResource;
use App\Models\Ingredient;
use App\Services\Scm\ProductionBatchService;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class ListProductionBatches extends ListRecords
{
    protected static string $resource = ProductionBatchResource::class;

    /**
     * Produksi pesanan dimulai dari menu Order Masuk (ProductionBatchService::start);
     * produksi stok (di luar pesanan, untuk mengisi gudang) dimulai dari sini.
     */
    protected function getHeaderActions(): array
    {
        $waiting = ProductionOrderResource::getEloquentQuery()->count();

        return [
            Action::make('orderMasuk')
                ->label($waiting > 0 ? "Order Masuk ({$waiting})" : 'Order Masuk')
                ->icon(Heroicon::OutlinedInboxArrowDown)
                ->color('gray')
                ->url(ProductionOrderResource::getUrl('index')),
            Action::make('produksiStok')
                ->label('Produksi Stok')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->modalHeading('Produksi Stok (di luar pesanan)')
                ->modalDescription(fn () => 'Mengisi stok gudang tanpa menunggu PO. Baris awal adalah saran dari stok minimum: target harian × '.config('production.stock_days').' hari dikurangi stok layak kemas. Boleh diubah, dihapus, atau ditambah.')
                ->modalWidth('3xl')
                ->modalSubmitActionLabel('Mulai Produksi Stok')
                ->modalCancelActionLabel('Batal')
                ->schema([
                    Repeater::make('plan')
                        ->label('Bahan yang diproduksi')
                        ->schema([
                            Select::make('ingredient_id')
                                ->label('Bahan')
                                ->options(fn () => Ingredient::where('is_active', true)->orderBy('name')->get()->mapWithKeys(fn ($i) => [$i->id => "{$i->name} ({$i->unit})"]))
                                ->searchable()
                                ->required()
                                ->distinct()
                                ->native(false),
                            TextInput::make('qty')->label('Jumlah')->numeric()->minValue(0.01)->step(0.01)->required(),
                        ])
                        ->columns(2)
                        ->minItems(1)
                        ->addActionLabel('Tambah bahan')
                        ->default(fn () => collect(app(ProductionBatchService::class)->stockSuggestions())
                            ->map(fn ($r) => ['ingredient_id' => $r['ingredient_id'], 'qty' => $r['qty']])->all()),
                ])
                ->action(function (array $data, ProductionBatchService $service) {
                    try {
                        $batch = $service->startStock(Auth::user(), $data['plan']);
                    } catch (RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()->title("Produksi stok {$batch->batch_no} dimulai.")->success()->send();
                }),
        ];
    }
}
