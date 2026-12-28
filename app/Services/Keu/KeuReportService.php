<?php

namespace App\Services\Keu;

use App\Models\CashHandover;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\Expense;
use App\Models\Order;
use App\Models\Payslip;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Laporan Keuangan (Fase 11) — SENGAJA read-only, tidak ada tabel baru
 * (keputusan sesi perencanaan besar: "laporan sederhana, bukan sistem
 * akuntansi debit-kredit sungguhan"). Cuma agregasi dari tabel yang sudah
 * ada di modul lain (orders, expenses, payslips, cash_handovers).
 *
 * HPP/COGS (2026-09-22) dihitung dari resep (`product_ingredients` × harga
 * `ingredients.cost_per_unit`) diterapkan ke `order_items` pada periode
 * terkait — BUKAN dari `stock_movements` histori, supaya tetap benar untuk
 * order lama dari sebelum data resep/biaya ini di-seed (lihat
 * RecipeDummySeeder — datanya sendiri masih DUMMY, cakupan kategori Kopi
 * saja, resep asli dari klien belum ada). PT Produksi/Packing/Pengiriman
 * tidak dapat HPP produksi (bahan baku yang dikonsumsi produksi tidak
 * dilacak sama sekali di schema saat ini) — cuma biaya payroll-nya.
 */
class KeuReportService
{
    public function buildForCompany(Company $company, string $periodMonth): array
    {
        $start = Carbon::parse($periodMonth)->startOfMonth();
        $end = Carbon::parse($periodMonth)->endOfMonth();

        $revenue = 0.0;
        $cogs = 0.0;
        $operationalExpenses = 0.0;
        $cashConfirmed = 0.0;

        if ($company->matchesOperationalRole('penjualan') && ($company->outlets()->exists() || $company->type === 'penjualan')) {
            $outletIds = $company->outlets()->pluck('id');

            $revenue = (float) Order::whereIn('outlet_id', $outletIds)
                ->where('status', '!=', 'dibatalkan')
                ->where('payment_method', '!=', 'kupon')   // kupon = promosi, bukan pendapatan (HPP-nya tetap dihitung)
                ->whereBetween('created_at', [$start, $end])
                ->sum('total');

            $cogs = $this->calculateCogs($outletIds, $start, $end);

            $operationalExpenses = (float) Expense::whereIn('outlet_id', $outletIds)
                ->whereBetween('created_at', [$start, $end])
                ->sum('nominal');

            $cashConfirmed = (float) CashHandover::whereIn('outlet_id', $outletIds)
                ->where('status', 'lunas')
                ->whereBetween('confirmed_at', [$start, $end])
                ->sum(DB::raw('COALESCE(received_amount, total_kas_fisik)'));
        }

        // Nilai pengiriman internal PT Produksi → outlet (invoice disetujui pada periode). INFORMASI saja:
        // tidak masuk pendapatan/HPP agar konsolidasi tidak menghitung penjualan antar-PT dua kali.
        $internalValue = 0.0;

        $isPenjualan = $company->matchesOperationalRole('penjualan') && ($company->outlets()->exists() || $company->type === 'penjualan');
        $isProduksi = $company->matchesOperationalRole('produksi');

        if ($isProduksi || $isPenjualan) {
            $invoices = DeliveryInvoice::with('items')->where('status', 'disetujui')->whereBetween('approved_at', [$start, $end])
                ->when($isPenjualan, fn ($q) => $q->whereIn('outlet_id', $company->outlets()->pluck('id')))
                ->get();
            $internalValue = (float) $invoices->sum(fn ($i) => $i->total());

            // PT Produksi: pengiriman ke outlet = penjualan internalnya (harga serah); HPP-nya = jumlah diterima × biaya produksi bahan.
            // Margin ini hilang saat konsolidasi karena PT Penjualan mencatat HPP dengan harga serah yang sama.
            if ($isProduksi) {
                $revenue = $internalValue;
                $cogs = (float) $invoices->load('items.ingredient')->flatMap->items
                    ->sum(fn ($item) => (float) $item->qty_real * (float) ($item->ingredient?->cost_per_unit ?? 0));
            }
        }

        $payrollQuery = fn () => Payslip::whereHas('payrollPeriod', function ($q) use ($company, $start) {
            $q->where('company_id', $company->id)->where('period_month', $start->toDateString());
        });
        $payrollExpenses = (float) $payrollQuery()->sum('total_gaji');
        // Gaji periode yang belum difinalkan masih ikut dihitung, tetapi ditandai agar laporan tidak dibaca sebagai angka akhir.
        $payrollDraft = $payrollQuery()->whereHas('payrollPeriod', fn ($q) => $q->where('status', 'draft'))->exists();

        return [
            'companyId' => $company->id,
            'companyName' => $company->name,
            'companyType' => $company->type,
            'periodMonth' => $start->toDateString(),
            'revenue' => $revenue,
            'cogs' => $cogs,
            'operationalExpenses' => $operationalExpenses,
            'payrollExpenses' => $payrollExpenses,
            'payrollDraft' => $payrollDraft,
            'netProfit' => $revenue - $cogs - $operationalExpenses - $payrollExpenses,
            'cashConfirmed' => $cashConfirmed,
            'internalValue' => $internalValue,
        ];
    }

    /**
     * HPP dummy (lihat catatan kelas) — qty_per_unit resep × qty terjual ×
     * cost_per_unit bahan, dijumlah tiap order_item pada periode ini. Produk
     * yang belum punya resep (di luar kategori Kopi, per RecipeDummySeeder)
     * otomatis tidak menyumbang HPP apa pun (bukan 0 yang salah — memang
     * belum ada datanya).
     */
    protected function calculateCogs($outletIds, Carbon $start, Carbon $end): float
    {
        // Satu query agregat (bukan memuat ribuan order_item lewat Eloquent: laporan jadi beberapa detik per bulan dan dipanggil
        // dari dasbor). HPP outlet = harga serah dari PT Produksi (biaya riil PT Penjualan); jatuh ke biaya produksi bila harga serah belum diisi.
        return (float) DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->join('product_ingredients as pi', 'pi.product_id', '=', 'oi.product_id')
            ->join('ingredients as i', 'i.id', '=', 'pi.ingredient_id')
            ->whereIn('o.outlet_id', $outletIds)
            ->where('o.status', '!=', 'dibatalkan')
            ->whereBetween('o.created_at', [$start, $end])
            ->sum(DB::raw('pi.qty_per_unit * oi.qty * IF(i.transfer_price > 0, i.transfer_price, i.cost_per_unit)'));
    }

    /**
     * Rekap konsolidasi Holding — jumlahkan laporan semua PT, termasuk beban gaji PT Holding sendiri
     * (pendapatannya nol, jadi tidak ada risiko hitung ganda).
     */
    public function buildConsolidated(string $periodMonth): array
    {
        // PT Holding ikut: ia tak punya penjualan, tetapi gaji pegawainya adalah beban grup yang nyata.
        $perCompany = Company::orderByRaw("type in ('Utama', 'holding') desc")->orderBy('id')->get()->map(fn ($c) => $this->buildForCompany($c, $periodMonth));

        // Eliminasi penjualan internal: pendapatan PT Produksi dari pengiriman ke outlet = bagian HPP PT Penjualan yang dibeli
        // dari PT Produksi. Keduanya dikeluarkan dari total supaya konsolidasi hanya memuat penjualan ke pelanggan akhir dan
        // biaya riil; laba bersih tidak berubah oleh eliminasi (selisih waktu kirim vs pakai di outlet = asumsi sementara).
        $produksiTypes = Company::operationalTypesFor('produksi');
        $elimination = (float) $perCompany->whereIn('companyType', $produksiTypes)->sum('revenue');

        return [
            'periodMonth' => Carbon::parse($periodMonth)->startOfMonth()->toDateString(),
            'eliminasiInternal' => $elimination,
            'totalRevenue' => $perCompany->sum('revenue') - $elimination,
            'totalCogs' => $perCompany->sum('cogs') - $elimination,
            'totalOperationalExpenses' => $perCompany->sum('operationalExpenses'),
            'totalPayrollExpenses' => $perCompany->sum('payrollExpenses'),
            'totalNetProfit' => $perCompany->sum('netProfit'),
            'payrollDraft' => $perCompany->contains('payrollDraft', true),
            'perCompany' => $perCompany->values(),
        ];
    }
}
