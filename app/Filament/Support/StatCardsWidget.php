<?php

namespace App\Filament\Support;

use Filament\Widgets\Widget;

/**
 * Dasar widget "deretan kartu angka" (ikon + angka + keterangan), gaya sama
 * dengan SalesTodayWidget. Turunannya cukup mengisi cards() dan canView().
 *
 * accent: primary | success | warning | danger | gray
 */
abstract class StatCardsWidget extends Widget
{
    protected string $view = 'filament.widgets.stat-cards-widget';

    protected ?string $pollingInterval = '10s';

    protected int|string|array $columnSpan = 'full';

    /** @return list<array{label:string, value:string|int, description:string, icon:string, accent:string}> */
    abstract public function cards(): array;
}
