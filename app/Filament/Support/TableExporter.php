<?php

namespace App\Filament\Support;

use App\Services\ActivityLogger;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\CSV\Options as CsvOptions;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Ekspor isi tabel Filament apa adanya ke Excel (.xlsx) atau CSV: kolom yang
 * sedang TAMPIL (kolom yang disembunyikan pengguna tidak ikut), data sesuai
 * filter, pencarian, dan urutan yang sedang aktif. Karena hanya memakai
 * kolom tabel yang sudah dibatasi per role, ekspor tidak pernah memuat data
 * yang tidak boleh dilihat pengguna. Setiap ekspor dicatat di log aktivitas.
 */
class TableExporter
{
    /** Batas baris per ekspor — mencegah ekspor tak sengaja menghabiskan memori. */
    public const MAX_ROWS = 20000;

    public static function download(HasTable $livewire, string $format): StreamedResponse
    {
        $table = $livewire->getTable();
        $columns = collect($table->getVisibleColumns())->values();
        $records = $livewire->getTableQueryForExport()->limit(self::MAX_ROWS)->get();

        $headers = $columns->map(fn (Column $c) => strip_tags((string) $c->getLabel()))->all();
        $rows = $records->map(fn ($record) => $columns->map(fn (Column $c) => self::cell($c, $record))->all());

        $title = method_exists($livewire, 'getTitle') ? strip_tags((string) $livewire->getTitle()) : 'Data';
        $filename = Str::slug($title ?: 'data').'-'.now()->format('Ymd-His').'.'.($format === 'csv' ? 'csv' : 'xlsx');

        ActivityLogger::log('export.table', "Mengekspor \"{$title}\" ({$records->count()} baris, ".strtoupper($format).')', null, [
            'format' => $format,
            'baris' => $records->count(),
            'kolom' => $headers,
        ]);

        return response()->streamDownload(function () use ($format, $headers, $rows) {
            self::write($format, $headers, $rows);
        }, $filename, [
            'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** @param  Collection<int, array<int, mixed>>  $rows */
    public static function write(string $format, array $headers, Collection $rows): void
    {
        if ($format === 'csv') {
            $options = new CsvOptions;
            $options->FIELD_DELIMITER = ',';
            $options->SHOULD_ADD_BOM = true;      // Excel membaca UTF-8 (nama berhuruf non-ASCII) dengan benar
            $writer = new CsvWriter($options);
        } else {
            $writer = new XlsxWriter;
        }

        $writer->openToFile('php://output');
        $writer->addRow(Row::fromValues(
            array_map(fn ($h) => self::sanitizeFormula($h), $headers),
            (new Style)->setFontBold(),
        ));

        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues(
                array_map(fn ($cell) => self::sanitizeFormula($cell), $row),
            ));
        }

        $writer->close();
    }

    /** Neutralize spreadsheet formula injection (`=`, `+`, `-`, `@`, tab, CR) on string cells. */
    public static function sanitizeFormula(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        $first = $value[0];

        if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    /** Nilai sel dari sebuah kolom — teks yang sama seperti yang dilihat di layar. */
    public static function cell(Column $column, $record): string|int|float|null
    {
        $column->record($record);
        $state = $column->getState();

        // Kolom berisi daftar (mis. beberapa peran): gabung dengan titik koma.
        if (is_array($state) || $state instanceof Collection) {
            return self::sanitizeFormula(
                collect($state)->map(fn ($s) => self::scalar($column->formatState($s)))->filter(fn ($v) => $v !== '' && $v !== null)->implode('; ')
            );
        }

        $formatted = $column->formatState($state);

        // Uang tampil "Rp1.234.000" di layar, tetapi di Excel lebih berguna sebagai ANGKA (bisa dijumlah).
        if (is_numeric($state) && is_string($formatted) && str_starts_with($formatted, 'Rp')) {
            return $state + 0;
        }

        if ($column instanceof IconColumn && is_bool($state)) {
            return $state ? 'Ya' : 'Tidak';
        }

        return self::sanitizeFormula(self::scalar($formatted));
    }

    private static function scalar(mixed $value): string|int|float|null
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'Ya' : 'Tidak',
            $value instanceof Htmlable => trim(strip_tags($value->toHtml())),
            $value instanceof \BackedEnum => (string) $value->value,
            $value instanceof \DateTimeInterface => $value->format('d M Y H:i'),
            is_scalar($value) => $value,
            default => (string) json_encode($value),
        };
    }
}
