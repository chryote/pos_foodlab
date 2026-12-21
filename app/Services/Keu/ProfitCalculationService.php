<?php

namespace App\Services\Keu;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Perhitungan Laba harian dari shift yang sudah ditutup (`shifts.status = 'ditutup'`).
 *
 * - Per item per outlet (`order_items`): Harga Menu (sebagai Harga Jual), HPP (dari resep bahan
 *   `cost_group = 'hpp'`), dan Margin (`Harga Jual - HPP`).
 * - Biaya Operasional dihitung di tingkat ringkasan shift/outlet (bukan per transaksi) dari
 *   selisih kurang (`Rugi`, `selisih < 0`) bahan `cost_group = 'biaya_operasional'` pada closing stock
 *   shift tersebut, lalu dikurangkan dari Margin untuk menghasilkan Laba Bersih.
 */
class ProfitCalculationService
{
    /** @var array<string, string> */
    public const PERIODS = [
        'hari_ini' => 'Hari ini',
        '7_hari' => '7 hari terakhir',
        '14_hari' => '14 hari terakhir',
        '30_hari' => '30 hari terakhir',
        'bulan_ini' => 'Bulan ini',
        'bulan_lalu' => 'Bulan lalu',
        'kustom' => 'Pilih tanggal',
    ];

    /** @return array{0: Carbon, 1: Carbon} */
    public static function range(string $period, ?string $from = null, ?string $to = null): array
    {
        $today = now()->startOfDay();

        [$start, $end] = match ($period) {
            'hari_ini' => [$today->copy(), $today->copy()],
            '7_hari' => [$today->copy()->subDays(6), $today->copy()],
            '14_hari' => [$today->copy()->subDays(13), $today->copy()],
            'bulan_ini' => [$today->copy()->startOfMonth(), $today->copy()],
            'bulan_lalu' => [
                $today->copy()->subMonthNoOverflow()->startOfMonth(),
                $today->copy()->subMonthNoOverflow()->endOfMonth()->startOfDay(),
            ],
            'kustom' => [
                $from ? Carbon::parse($from)->startOfDay() : $today->copy()->subDays(29),
                $to ? Carbon::parse($to)->startOfDay() : $today->copy(),
            ],
            default => [$today->copy()->subDays(29), $today->copy()],
        };

        if ($end->lt($start)) {
            [$start, $end] = [$end, $start];
        }

        return [$start, $end->copy()->endOfDay()];
    }

    /**
     * Bangun rekap Perhitungan Laba untuk shift yang sudah ditutup dalam rentang tanggal.
     *
     * @return array{
     *     totals: array{
     *         days_count: int,
     *         outlet_count: int,
     *         shift_count: int,
     *         qty: int,
     *         kupon_qty: int,
     *         harga_jual: float,
     *         hpp: float,
     *         margin: float,
     *         biaya_operasional: float,
     *         laba_bersih: float,
     *     },
     *     days: list<array{
     *         date: string,
     *         label: string,
     *         day_name: string,
     *         outlet_count: int,
     *         shift_count: int,
     *         qty: int,
     *         kupon_qty: int,
     *         harga_jual: float,
     *         hpp: float,
     *         margin: float,
     *         biaya_operasional: float,
     *         laba_bersih: float,
     *         outlets: list<array{
     *             outlet_id: int,
     *             outlet_name: string,
     *             shift_count: int,
     *             qty: int,
     *             kupon_qty: int,
     *             harga_jual: float,
     *             hpp: float,
     *             margin: float,
     *             biaya_operasional: float,
     *             laba_bersih: float,
     *             items: list<array{
     *                 product_id: int,
     *                 product_name: string,
     *                 harga_menu: float,
     *                 qty: int,
     *                 kupon_qty: int,
     *                 hpp_per_unit: float,
     *                 harga_jual: float,
     *                 hpp: float,
     *                 margin: float,
     *             }>,
     *             operational_items: list<array{
     *                 ingredient_id: int,
     *                 ingredient_name: string,
     *                 unit: string,
     *                 rugi_qty: float,
     *                 unit_price: float,
     *                 biaya_operasional: float,
     *             }>,
     *         }>,
     *     }>,
     * }
     */
    public function build(Carbon $from, Carbon $to, ?int $outletId = null): array
    {
        $shifts = DB::table('shifts as s')
            ->join('outlets as o', 'o.id', '=', 's.outlet_id')
            ->where('s.status', 'ditutup')
            ->whereNotNull('s.closed_at')
            ->whereBetween('s.closed_at', [$from, $to])
            ->when($outletId, fn ($q, $id) => $q->where('s.outlet_id', $id))
            ->select([
                's.id',
                's.outlet_id',
                'o.name as outlet_name',
                DB::raw('DATE(s.closed_at) as shift_date'),
            ])
            ->get();

        if ($shifts->isEmpty()) {
            return [
                'totals' => [
                    'days_count' => 0,
                    'outlet_count' => 0,
                    'shift_count' => 0,
                    'qty' => 0,
                    'kupon_qty' => 0,
                    'harga_jual' => 0.0,
                    'hpp' => 0.0,
                    'margin' => 0.0,
                    'biaya_operasional' => 0.0,
                    'laba_bersih' => 0.0,
                ],
                'days' => [],
            ];
        }

        // Hitung HPP per 1 porsi menu terpisah (hanya bahan kelompok 'hpp') agar tidak menggandakan baris order_items saat JOIN.
        $recipeHppCosts = DB::table('product_ingredients as pi')
            ->join('ingredients as i', 'i.id', '=', 'pi.ingredient_id')
            ->where('i.cost_group', '!=', 'biaya_operasional')
            ->groupBy('pi.product_id')
            ->selectRaw('pi.product_id, SUM(pi.qty_per_unit * IF(i.transfer_price > 0, i.transfer_price, i.cost_per_unit)) as hpp_per_unit')
            ->pluck('hpp_per_unit', 'product_id');

        $soldRows = DB::table('order_items as oi')
            ->join('orders as ord', 'ord.id', '=', 'oi.order_id')
            ->join('shifts as s', 's.id', '=', 'ord.shift_id')
            ->join('products as p', 'p.id', '=', 'oi.product_id')
            ->where('s.status', 'ditutup')
            ->whereNotNull('s.closed_at')
            ->whereBetween('s.closed_at', [$from, $to])
            ->when($outletId, fn ($q, $id) => $q->where('s.outlet_id', $id))
            ->where('ord.status', '!=', 'dibatalkan')
            ->groupBy(DB::raw('DATE(s.closed_at)'), 's.outlet_id', 'oi.product_id', 'p.name', 'oi.price')
            ->selectRaw("
                DATE(s.closed_at) as shift_date,
                s.outlet_id,
                oi.product_id,
                p.name as product_name,
                oi.price as harga_menu,
                SUM(oi.qty) as qty,
                SUM(CASE WHEN ord.payment_method = 'kupon' THEN oi.qty ELSE 0 END) as kupon_qty,
                SUM(CASE WHEN ord.payment_method <> 'kupon' THEN oi.qty * oi.price ELSE 0 END) as harga_jual
            ")
            ->orderBy('p.name')
            ->get();

        $itemsByDayOutlet = [];

        foreach ($soldRows as $row) {
            $qty = (int) $row->qty;
            $kuponQty = (int) $row->kupon_qty;
            $hargaMenu = (float) $row->harga_menu;
            $hargaJual = round((float) $row->harga_jual, 2);

            $hppPerUnit = (float) ($recipeHppCosts[$row->product_id] ?? 0);
            $hpp = round($qty * $hppPerUnit, 2);
            $margin = round($hargaJual - $hpp, 2);

            $key = $row->shift_date.'|'.$row->outlet_id;
            $itemsByDayOutlet[$key][] = [
                'product_id' => (int) $row->product_id,
                'product_name' => $row->product_name,
                'harga_menu' => $hargaMenu,
                'qty' => $qty,
                'kupon_qty' => $kuponQty,
                'hpp_per_unit' => $hppPerUnit,
                'harga_jual' => $hargaJual,
                'hpp' => $hpp,
                'margin' => $margin,
            ];
        }

        // Biaya Operasional dihitung di ringkasan shift/outlet dari selisih kurang (Rugi) closing stock bahan operasional.
        $operationalRows = DB::table('closing_stock_items as csi')
            ->join('closing_stocks as cs', 'cs.id', '=', 'csi.closing_stock_id')
            ->join('shifts as s', 's.id', '=', 'cs.shift_id')
            ->join('ingredients as i', 'i.id', '=', 'csi.ingredient_id')
            ->where('s.status', 'ditutup')
            ->whereNotNull('s.closed_at')
            ->whereBetween('s.closed_at', [$from, $to])
            ->when($outletId, fn ($q, $id) => $q->where('s.outlet_id', $id))
            ->where('i.cost_group', 'biaya_operasional')
            ->where('csi.selisih', '<', 0)
            ->groupBy(DB::raw('DATE(s.closed_at)'), 's.outlet_id', 'i.id', 'i.name', 'i.unit', DB::raw('IF(i.transfer_price > 0, i.transfer_price, i.cost_per_unit)'))
            ->selectRaw('
                DATE(s.closed_at) as shift_date,
                s.outlet_id,
                i.id as ingredient_id,
                i.name as ingredient_name,
                i.unit as unit,
                SUM(ABS(csi.selisih)) as rugi_qty,
                IF(i.transfer_price > 0, i.transfer_price, i.cost_per_unit) as unit_price,
                SUM(ABS(csi.selisih) * IF(i.transfer_price > 0, i.transfer_price, i.cost_per_unit)) as biaya_operasional
            ')
            ->orderBy('i.name')
            ->get();

        $opsByDayOutlet = [];

        foreach ($operationalRows as $row) {
            $key = $row->shift_date.'|'.$row->outlet_id;
            $opsByDayOutlet[$key][] = [
                'ingredient_id' => (int) $row->ingredient_id,
                'ingredient_name' => $row->ingredient_name,
                'unit' => $row->unit,
                'rugi_qty' => round((float) $row->rugi_qty, 4),
                'unit_price' => (float) $row->unit_price,
                'biaya_operasional' => round((float) $row->biaya_operasional, 2),
            ];
        }

        $shiftsByDay = $shifts->groupBy('shift_date')->sortKeysDesc();
        $days = [];

        $grandQty = 0;
        $grandKuponQty = 0;
        $grandHargaJual = 0.0;
        $grandHpp = 0.0;
        $grandBiayaOps = 0.0;
        $uniqueOutletIds = [];

        foreach ($shiftsByDay as $date => $dayShifts) {
            $outlets = [];
            $dayQty = 0;
            $dayKuponQty = 0;
            $dayHargaJual = 0.0;
            $dayHpp = 0.0;
            $dayBiayaOps = 0.0;

            $byOutlet = $dayShifts->groupBy('outlet_id')->sortBy(fn ($rows) => $rows->first()->outlet_name);

            foreach ($byOutlet as $oid => $outletShifts) {
                $oidInt = (int) $oid;
                $uniqueOutletIds[$oidInt] = true;
                $outletName = $outletShifts->first()->outlet_name;
                $key = $date.'|'.$oidInt;
                $items = $itemsByDayOutlet[$key] ?? [];
                $operationalItems = $opsByDayOutlet[$key] ?? [];

                $outletQty = 0;
                $outletKuponQty = 0;
                $outletHargaJual = 0.0;
                $outletHpp = 0.0;

                foreach ($items as $item) {
                    $outletQty += $item['qty'];
                    $outletKuponQty += $item['kupon_qty'];
                    $outletHargaJual += $item['harga_jual'];
                    $outletHpp += $item['hpp'];
                }

                $outletBiayaOps = 0.0;
                foreach ($operationalItems as $opItem) {
                    $outletBiayaOps += $opItem['biaya_operasional'];
                }

                $outletHargaJual = round($outletHargaJual, 2);
                $outletHpp = round($outletHpp, 2);
                $outletMargin = round($outletHargaJual - $outletHpp, 2);
                $outletBiayaOps = round($outletBiayaOps, 2);
                $outletLabaBersih = round($outletMargin - $outletBiayaOps, 2);

                $outlets[] = [
                    'outlet_id' => $oidInt,
                    'outlet_name' => $outletName,
                    'shift_count' => $outletShifts->count(),
                    'qty' => $outletQty,
                    'kupon_qty' => $outletKuponQty,
                    'harga_jual' => $outletHargaJual,
                    'hpp' => $outletHpp,
                    'margin' => $outletMargin,
                    'biaya_operasional' => $outletBiayaOps,
                    'laba_bersih' => $outletLabaBersih,
                    'items' => $items,
                    'operational_items' => $operationalItems,
                ];

                $dayQty += $outletQty;
                $dayKuponQty += $outletKuponQty;
                $dayHargaJual += $outletHargaJual;
                $dayHpp += $outletHpp;
                $dayBiayaOps += $outletBiayaOps;
            }

            $dayHargaJual = round($dayHargaJual, 2);
            $dayHpp = round($dayHpp, 2);
            $dayMargin = round($dayHargaJual - $dayHpp, 2);
            $dayBiayaOps = round($dayBiayaOps, 2);
            $dayLabaBersih = round($dayMargin - $dayBiayaOps, 2);

            $parsedDate = Carbon::parse($date);

            $days[] = [
                'date' => (string) $date,
                'label' => $parsedDate->translatedFormat('d M Y'),
                'day_name' => $parsedDate->translatedFormat('l'),
                'outlet_count' => count($outlets),
                'shift_count' => $dayShifts->count(),
                'qty' => $dayQty,
                'kupon_qty' => $dayKuponQty,
                'harga_jual' => $dayHargaJual,
                'hpp' => $dayHpp,
                'margin' => $dayMargin,
                'biaya_operasional' => $dayBiayaOps,
                'laba_bersih' => $dayLabaBersih,
                'outlets' => $outlets,
            ];

            $grandQty += $dayQty;
            $grandKuponQty += $dayKuponQty;
            $grandHargaJual += $dayHargaJual;
            $grandHpp += $dayHpp;
            $grandBiayaOps += $dayBiayaOps;
        }

        $grandHargaJual = round($grandHargaJual, 2);
        $grandHpp = round($grandHpp, 2);
        $grandMargin = round($grandHargaJual - $grandHpp, 2);
        $grandBiayaOps = round($grandBiayaOps, 2);
        $grandLabaBersih = round($grandMargin - $grandBiayaOps, 2);

        return [
            'totals' => [
                'days_count' => count($days),
                'outlet_count' => count($uniqueOutletIds),
                'shift_count' => $shifts->count(),
                'qty' => $grandQty,
                'kupon_qty' => $grandKuponQty,
                'harga_jual' => $grandHargaJual,
                'hpp' => $grandHpp,
                'margin' => $grandMargin,
                'biaya_operasional' => $grandBiayaOps,
                'laba_bersih' => $grandLabaBersih,
            ],
            'days' => $days,
        ];
    }
}
