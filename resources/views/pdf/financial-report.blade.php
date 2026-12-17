@extends('pdf.layout')

@section('title', 'Laporan Keuangan')
@section('subtitle', 'Laporan Keuangan Konsolidasi')

@section('content')
    @php $idr = fn ($v) => 'Rp'.number_format((float) $v, 0, ',', '.'); @endphp

    <h1>Laporan Keuangan — {{ $period->translatedFormat('F Y') }}</h1>
    <div class="muted" style="margin-bottom: 12px;">Konsolidasi seluruh PT (PT Holding tidak dihitung ganda).</div>

    <table>
        <thead>
            <tr>
                <th>PT</th>
                <th class="num">Pendapatan</th>
                <th class="num">HPP</th>
                <th class="num">Beban operasional</th>
                <th class="num">Beban payroll</th>
                <th class="num">Laba bersih</th>
                <th class="num">Kas terkonfirmasi</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($report['perCompany'] as $row)
                <tr>
                    <td>{{ $row['companyName'] }}@if ($row['payrollDraft'] ?? false) <span class="muted">(gaji belum final)</span>@endif</td>
                    <td class="num">{{ $idr($row['revenue']) }}</td>
                    <td class="num">{{ $idr($row['cogs']) }}</td>
                    <td class="num">{{ $idr($row['operationalExpenses']) }}</td>
                    <td class="num">{{ $idr($row['payrollExpenses']) }}</td>
                    <td class="num" @if ($row['netProfit'] < 0) style="color:#b91c1c" @endif>{{ $idr($row['netProfit']) }}</td>
                    <td class="num">{{ $idr($row['cashConfirmed']) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr class="total">
                <td>Total konsolidasi (setelah eliminasi penjualan internal {{ $idr($report['eliminasiInternal'] ?? 0) }})</td>
                <td class="num">{{ $idr($report['totalRevenue']) }}</td>
                <td class="num">{{ $idr($report['totalCogs']) }}</td>
                <td class="num">{{ $idr($report['totalOperationalExpenses']) }}</td>
                <td class="num">{{ $idr($report['totalPayrollExpenses']) }}</td>
                <td class="num">{{ $idr($report['totalNetProfit']) }}</td>
                <td class="num">{{ $idr(collect($report['perCompany'])->sum('cashConfirmed')) }}</td>
            </tr>
        </tfoot>
    </table>

    <p class="muted" style="margin-top: 10px;">
        HPP dihitung dari resep × biaya bahan (data dummy pada masa review). Kas terkonfirmasi = setoran berstatus lunas pada periode ini (setoran bersih setelah pengeluaran, tidak termasuk modal awal outlet).
    </p>
@endsection
