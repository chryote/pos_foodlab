<?php

namespace App\Filament\Resources\CancellationRequests\Pages;

use App\Filament\Resources\CancellationRequests\CancellationRequestResource;
use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\Idr;
use App\Models\Order;
use App\Services\Pos\OrderCancellationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class ListCancellationRequests extends ListRecords
{
    protected static string $resource = CancellationRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('cancelOrder')
                ->label('Batalkan Pesanan')
                ->icon(Heroicon::OutlinedNoSymbol)
                ->color('danger')
                ->visible(fn (): bool => AdminPusatAccess::check())
                ->modalHeading('Batalkan Pesanan Aktif')
                ->modalDescription('Hanya pesanan yang masih berstatus Diproses atau Siap Diambil yang dapat dibatalkan. Alasan pembatalan wajib diisi.')
                ->modalSubmitActionLabel('Ya, Batalkan Pesanan')
                ->modalCancelActionLabel('Batal')
                ->schema([
                    Select::make('order_id')
                        ->label('Pesanan aktif (Diproses / Siap)')
                        ->options(fn (): array => Order::with('outlet')
                            ->whereIn('status', OrderCancellationService::CANCELLABLE_STATUSES)
                            ->orderByDesc('id')
                            ->limit(200)
                            ->get()
                            ->mapWithKeys(fn (Order $o): array => [$o->id => self::orderOptionLabel($o)])
                            ->all())
                        ->searchable()
                        ->native(false)
                        ->required(),
                    Textarea::make('decision_note')
                        ->label('Alasan pembatalan')
                        ->required()
                        ->maxLength(500)
                        ->rows(3),
                ])
                ->action(function (array $data, OrderCancellationService $service): void {
                    $order = Order::find($data['order_id']);

                    if (! $order) {
                        Notification::make()->title('Pesanan tidak ditemukan.')->danger()->send();

                        return;
                    }

                    try {
                        $service->cancelOrderDirectly($order, Auth::user(), $data['decision_note']);
                    } catch (RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()
                        ->title("Pesanan #{$order->queue_no} ({$order->invoice_no}) dibatalkan.")
                        ->success()
                        ->send();
                }),
        ];
    }

    private static function orderOptionLabel(Order $order): string
    {
        $queue = '#'.str_pad((string) $order->queue_no, 3, '0', STR_PAD_LEFT);
        $status = $order->status === 'siap' ? 'Siap' : 'Diproses';
        $outlet = $order->outlet?->name ?? '—';

        return "{$queue} · {$order->invoice_no} · {$outlet} ({$status} · ".Idr::format($order->total).')';
    }
}
