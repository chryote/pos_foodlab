@extends('pdf.layout')

@section('title', 'Slip Gaji')
@section('subtitle', $employee->company->name)

@section('content')
    @php $idr = fn ($v) => 'Rp'.number_format((float) $v, 0, ',', '.'); @endphp

    <h1>Slip Gaji — {{ $period->translatedFormat('F Y') }}</h1>
    <div class="muted" style="margin-bottom: 12px;">
        Status periode:
        <span class="badge {{ $status === 'final' ? 'ok' : 'warn' }}">{{ $status === 'final' ? 'Final' : 'Draft (belum difinalkan)' }}</span>
    </div>

    <table class="kv">
        <tr><td>Nama pegawai</td><td><strong>{{ $employee->user->name }}</strong></td></tr>
        <tr><td>Username</td><td>{{ $employee->user->username }}</td></tr>
        <tr><td>Perusahaan</td><td>{{ $employee->company->name }}</td></tr>
        <tr><td>Jenis kepegawaian</td><td>{{ $employee->employment_type === 'tetap' ? 'Tetap' : 'Paruh waktu' }}</td></tr>
        <tr><td>Tanggal bergabung</td><td>{{ \Carbon\Carbon::parse($employee->joined_at)->translatedFormat('d F Y') }}</td></tr>
        <tr><td>Hari hadir pada periode</td><td>{{ $payslip->total_shift_hadir }} hari</td></tr>
    </table>

    <h2>Rincian penerimaan</h2>
    <table>
        <thead><tr><th>Komponen</th><th class="num">Jumlah</th></tr></thead>
        <tbody>
            <tr><td>Gaji pokok</td><td class="num">{{ $idr($payslip->gaji_pokok) }}</td></tr>
            @foreach ($payslip->components as $c)
                <tr><td>{{ $c->label }} ({{ $c->type === 'tambah' ? 'tambahan' : 'potongan' }})</td><td class="num">{{ $c->type === 'tambah' ? '' : '−' }}{{ $idr($c->amount) }}</td></tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr class="total"><td>Total diterima</td><td class="num">{{ $idr($payslip->total_gaji) }}</td></tr>
        </tfoot>
    </table>

    <p class="muted" style="margin-top: 10px;">Total diterima = gaji pokok + tambahan − potongan. Tambahan dan potongan diinput manual oleh Admin Pusat sebelum periode difinalkan.</p>

    <table class="sign">
        <tr>
            <td><span class="line">Penerima</span></td>
            <td><span class="line">Admin Pusat</span></td>
        </tr>
    </table>
@endsection
