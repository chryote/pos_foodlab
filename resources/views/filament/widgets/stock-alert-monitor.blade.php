<div class="hidden" wire:poll.60s="checkLowStock">
    @assets
        <script src="{{ asset('js/stock-alerts.js') }}"></script>
    @endassets

    @script
        <script>
            window.posFoodlabStockAlerts.handleLowStock(@js($this->getLowStockAlerts()));
            $wire.on('stock-alerts-checked', (event) => {
                window.posFoodlabStockAlerts.handleLowStock(event.detail?.items ?? event.items ?? []);
            });
        </script>
    @endscript
</div>
