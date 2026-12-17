<?php

namespace App\Filament\Support;

use App\Support\Documents;
use Closure;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Livewire\Component;

/**
 * Pasangan tombol dokumen PDF yang seragam di seluruh panel:
 *  - Cetak : buka PDF di tab baru (viewer browser punya tombol cetak) lewat `App\Support\Documents::printUrl`.
 *  - Unduh : simpan file PDF.
 * Dokumen yang butuh isian (mis. jumlah dus) membuka modal dulu; cetak membuka tab setelah modal dikirim.
 *
 * `$params`: fn ($record, array $data, $livewire): array — parameter tambahan dokumen (dus, periode, dst).
 */
class DocumentActions
{
    public static function print(string $name, string $doc, string $label = 'Cetak', ?Closure $params = null, array $schema = []): Action
    {
        $action = Action::make($name)->label($label)->icon(Heroicon::OutlinedPrinter);

        if ($schema === []) {
            return $action->url(fn ($record = null, $livewire = null) => Documents::printUrl($doc, $record, $params ? $params($record, [], $livewire) : []))
                ->openUrlInNewTab();
        }

        return $action
            ->schema($schema)
            ->modalSubmitActionLabel('Cetak')
            ->action(function (array $data, $record, Component $livewire) use ($doc, $params) {
                $url = Documents::printUrl($doc, $record, $params ? $params($record, $data, $livewire) : []);
                $livewire->js('window.open('.json_encode($url).', "_blank")');
            });
    }

    public static function download(string $name, string $doc, string $label = 'Unduh', ?Closure $params = null, array $schema = []): Action
    {
        $action = Action::make($name)->label($label)->icon(Heroicon::OutlinedArrowDownTray);

        if ($schema !== []) {
            $action->schema($schema)->modalSubmitActionLabel('Unduh');
        }

        return $action->action(fn (array $data, $record = null, $livewire = null) => Documents::render($doc, $record, $params ? $params($record, $data, $livewire) : []));
    }
}
