<?php

namespace Database\Seeders;

use App\Models\Ingredient;
use Illuminate\Database\Seeder;

/**
 * Master item bisnis kopi dari riset klien (database/seeders/data/master_item.csv,
 * salinan docs/produksi/master_item_stok_produksi_outlet.csv). Idempoten:
 * dicocokkan lewat `code`; kolom dari CSV selalu diperbarui, sedangkan masa
 * simpan / biaya / "boleh dibeli outlet" hanya diisi saat item BARU dibuat
 * supaya perubahan admin tidak tertimpa.
 *
 * Masa simpan, biaya per satuan, dan daftar item yang boleh dibeli outlet di
 * bawah ini ASUMSI untuk demo — belum dikonfirmasi klien.
 */
class ItemMasterSeeder extends Seeder
{
    /** Masa simpan default (hari) — asumsi, belum dikonfirmasi klien. Kosong = tidak kedaluwarsa. */
    private const SHELF_LIFE = [
        'RM-COF-001' => 540, 'RM-COF-002' => 540, 'RM-COF-003' => 180,
        'RM-MIX-001' => 365, 'RM-MIX-002' => 365, 'RM-MIX-003' => 365,
        'RM-DAI-001' => 270, 'RM-DAI-002' => 365, 'RM-DAI-003' => 270,
        'RM-CRM-001' => 365, 'RM-CRM-002' => 365,
        'RM-SUG-001' => 730, 'RM-SUG-002' => 365, 'RM-SUG-003' => 180,
        'RM-SYR-001' => 365, 'RM-SYR-002' => 365, 'RM-SYR-003' => 365, 'RM-SYR-004' => 365,
        'RM-CHO-001' => 365, 'RM-CHO-002' => 365, 'RM-TEA-001' => 365, 'RM-FLV-001' => 365,
        'RM-TOP-001' => 180, 'RM-TOP-002' => 2, 'RM-TOP-003' => 365,
        'RM-TOP-010' => 3, 'RM-TOP-011' => 365, 'RM-TOP-012' => 180, 'RM-TOP-013' => 7, 'RM-TOP-014' => 365,
    ];

    /** Biaya per 1 unit stok (Rp) — PERKIRAAN untuk HPP demo berbasis 1 unit per sajian, belum dikonfirmasi klien (lihat docs/Asumsi_Sementara.md). */
    public const COST = [
        'RM-COF-002' => 1500, 'RM-COF-003' => 2160, 'RM-DAI-001' => 2200, 'RM-DAI-002' => 2280,
        'RM-SUG-001' => 200, 'RM-SUG-003' => 1000, 'RM-TEA-001' => 255, 'RM-CHO-001' => 3000,
        'RM-FLV-001' => 3200, 'RM-WAT-001' => 75, 'RM-ICE-001' => 360,
        'PK-CUP-008' => 450, 'PK-CUP-012' => 600, 'PK-CUP-016' => 800,
        'PK-LID-008' => 200, 'PK-LID-012' => 250, 'PK-LID-016' => 300,
        'PK-STR-001' => 100, 'PK-NAP-001' => 50, 'PK-SEAL-001' => 250,
        // Perkiraan per unit sajian — revisi bila klien memberi angka.
        'PK-BAG-001' => 300,
        'RM-CHO-002' => 3125, 'RM-COF-001' => 900, 'RM-CRM-001' => 800, 'RM-CRM-002' => 700, 'RM-DAI-003' => 5400,
        'RM-MIX-001' => 3750, 'RM-MIX-002' => 4000, 'RM-MIX-003' => 4000, 'RM-SUG-002' => 600,
        'RM-SYR-001' => 3000, 'RM-SYR-002' => 3000, 'RM-SYR-003' => 3000, 'RM-SYR-004' => 1950,
        'RM-TOP-001' => 3000, 'RM-TOP-002' => 1000, 'RM-TOP-003' => 760, 'RM-TOP-010' => 600, 'RM-TOP-011' => 2200,
        'RM-TOP-012' => 1200, 'RM-TOP-013' => 1400, 'RM-TOP-014' => 600,
    ];

    /** Contoh item yang boleh dibeli outlet sendiri saat stok habis/darurat. */
    private const OUTLET_PURCHASABLE = ['RM-ICE-001', 'RM-WAT-001', 'RM-SUG-001', 'PK-NAP-001', 'PK-STR-001'];

    /** Item yang dikelompokkan ke Biaya Operasional (bukan HPP langsung per sajian). */
    public const OPERATIONAL_COST_CODES = ['RM-WAT-001', 'PK-STR-001', 'PK-NAP-001', 'PK-BAG-001'];

    /**
     * Kemasan standar pasar — ASUMSI demo (klien belum memberi isi kemasan). Dipakai
     * hanya bila CSV tidak punya angka atau bertanda `*`. [isi per satuan beli
     * pertama (dalam satuan unit), isi bersih per unit kemasan].
     */
    private const STANDARD_PACK = [
        'RM-MIX-001' => [40, 1000], 'RM-MIX-002' => [40, 1000], 'RM-MIX-003' => [40, 1000],
        'RM-DAI-001' => [100, 1000], 'RM-DAI-002' => [154, 385], 'RM-DAI-003' => [100, 1000],
        'RM-CRM-001' => [100, 1000], 'RM-CRM-002' => [18, 370],
        'RM-SUG-002' => [50, 1000], 'RM-SUG-003' => [40, 1000],
        'RM-SYR-001' => [37, 750], 'RM-SYR-002' => [37, 750], 'RM-SYR-003' => [37, 750], 'RM-SYR-004' => [50, 750],
        'RM-CHO-001' => [40, 1000], 'RM-CHO-002' => [40, 1000], 'RM-TEA-001' => [333, 1000], 'RM-FLV-001' => [62, 500],
        'RM-TOP-001' => [25, 500], 'RM-TOP-002' => [25, 1000], 'RM-TOP-003' => [125, 1000],
        'RM-TOP-010' => [66, 1000], 'RM-TOP-011' => [25, 500], 'RM-TOP-012' => [33, 500],
        'RM-TOP-013' => [25, 1000], 'RM-TOP-014' => [100, 500],
        'PK-CUP-008' => [50, 1], 'PK-CUP-012' => [50, 1], 'PK-CUP-016' => [50, 1],
        'PK-LID-008' => [50, 1], 'PK-LID-012' => [50, 1], 'PK-LID-016' => [50, 1],
        'PK-STR-001' => [100, 1], 'PK-NAP-001' => [200, 1], 'PK-BAG-001' => [50, 1], 'PK-SEAL-001' => [1000, 1],
    ];

    private const ASSUMPTION_NOTE = 'Isi kemasan = asumsi standar demo, belum dikonfirmasi klien.';

    public function run(): void
    {
        $handle = fopen(__DIR__.'/data/master_item.csv', 'r');
        $header = fgetcsv($handle);
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]); // buang BOM UTF-8

        while (($row = fgetcsv($handle)) !== false) {
            if (count($row) !== count($header)) {
                continue;
            }
            $r = array_combine($header, $row);
            $code = $r['item_code'];

            $item = Ingredient::firstOrNew(['code' => $code]);
            $item->fill([
                'name' => $r['item_name'],
                'category' => $r['category'],
                'item_form' => $r['item_form'],
                'unit' => $this->baseUnit($r['stock_uom']),
                'purchase_uom' => $r['purchase_uom'],
                'net_content_uom' => $r['net_content_uom'] === 'g/ml' ? 'g' : $r['net_content_uom'],
                'track_batch' => strcasecmp($r['batch_tracking'], 'Ya') === 0,
                'track_expiry' => strcasecmp($r['expiry_tracking'], 'Ya') === 0,
            ]);

            // Data kemasan: hanya diisi untuk item baru atau yang belum dikonfirmasi —
            // item yang sudah dikonfirmasi admin tidak ditimpa.
            if (! $item->exists || $item->needs_confirmation) {
                $conversion = $this->parseConversion($r['conversion_note']);
                $netContent = is_numeric($r['net_content']) ? (float) $r['net_content'] : null;
                [$defaultConversion, $defaultNet] = self::STANDARD_PACK[$code] ?? [null, null];
                $starred = str_contains($r['conversion_note'], '*');
                $assumed = $conversion === null || $starred || $netContent === null && $defaultNet !== null;

                $item->purchase_conversion = $conversion ?? $defaultConversion;
                $item->net_content = $netContent ?? $defaultNet;
                $item->needs_confirmation = $item->purchase_conversion === null;
                $item->notes = trim(($r['notes'] ?: '').($assumed && $item->purchase_conversion !== null ? ' '.self::ASSUMPTION_NOTE : '')) ?: null;
            }

            if (! $item->exists) {
                $isOperational = $r['category'] === 'Operasional' || in_array($code, self::OPERATIONAL_COST_CODES, true);
                $item->fill([
                    'cost_group' => $isOperational ? 'biaya_operasional' : 'hpp',
                    'shelf_life_days' => self::SHELF_LIFE[$code] ?? null,
                    'cost_per_unit' => self::COST[$code] ?? 0,
                    'transfer_price' => round((self::COST[$code] ?? 0) * 1.2, 2),   // ASUMSI demo: biaya + 20%
                    'outlet_purchasable' => in_array($code, self::OUTLET_PURCHASABLE, true),
                ]);
            }
            $item->save();
        }

        fclose($handle);
    }

    /** Satuan stok baku: seluruh item dibakukan ke "unit". */
    private function baseUnit(string $stockUom): string
    {
        return 'unit';
    }

    /** Jumlah satuan stok (unit) per satuan beli, dari catatan konversi CSV; null bila belum pasti. */
    private function parseConversion(string $note): ?float
    {
        if (preg_match('/=\s*([\d.]+)\s*(?:unit|g|ml)\b/', $note, $m)) {
            return (float) str_replace('.', '', $m[1]);
        }
        if (preg_match('/^(\d+)\s+(?:unit|sachet)\//', $note, $m)) {
            return (float) $m[1];
        }

        return null;
    }
}
