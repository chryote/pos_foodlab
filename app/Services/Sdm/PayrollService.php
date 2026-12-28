<?php

namespace App\Services\Sdm;

use App\Models\AttendanceLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\Payslip;
use App\Models\PayslipComponent;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Keu\LedgerPostingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Penggajian Dasar (Fase 9) — sengaja sederhana, cuma gaji pokok flat, TIDAK
 * ada proration/lembur/potongan (itu baru "Penggajian Lanjutan" Fase 2 ERP).
 * total_shift_hadir dihitung & disimpan untuk keperluan laporan/referensi,
 * tapi belum mempengaruhi total_gaji — employees.base_salary tidak punya
 * kolom tarif harian/jam untuk dasar proration, jadi flat monthly adalah
 * default paling defensif untuk MVP ini.
 */
class PayrollService
{
    public function __construct(private readonly LedgerPostingService $ledger) {}

    public function generate(Company $company, string $periodMonth): PayrollPeriod
    {
        $period = PayrollPeriod::firstOrCreate(
            ['company_id' => $company->id, 'period_month' => Carbon::parse($periodMonth)->startOfMonth()->toDateString()],
            ['status' => 'draft']
        );

        if ($period->isLocked()) {
            throw new RuntimeException('Periode ini sudah final, tidak bisa digenerate ulang.');
        }

        $start = Carbon::parse($periodMonth)->startOfMonth();
        $end = Carbon::parse($periodMonth)->endOfMonth();

        $employees = Employee::where('company_id', $company->id)->where('status', 'aktif')->get();

        foreach ($employees as $employee) {
            $slip = Payslip::updateOrCreate(
                ['payroll_period_id' => $period->id, 'employee_id' => $employee->id],
                [
                    'total_shift_hadir' => $this->countHadirDays($employee, $start, $end),
                    'gaji_pokok' => $employee->base_salary,
                    'total_gaji' => $employee->base_salary,
                    'generated_at' => now(),
                ]
            );

            // Generate ulang tidak menghapus komponen yang sudah diinput; total dihitung ulang dari gaji pokok terbaru.
            $slip->update(['total_gaji' => $slip->computeTotal()]);
        }

        ActivityLogger::log('payroll.generated', "Membuat slip gaji {$company->name} periode ".$start->translatedFormat('F Y'), $period, [
            'jumlah_slip' => $employees->count(),
        ]);

        return $period->fresh('payslips.employee.user');
    }

    public function finalize(PayrollPeriod $period): PayrollPeriod
    {
        return DB::transaction(function () use ($period): PayrollPeriod {
            $period = PayrollPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();

            if ($period->isLocked()) {
                throw new RuntimeException('Periode ini sudah final.');
            }

            if ($period->payslips()->count() === 0) {
                throw new RuntimeException('Belum ada slip gaji di-generate untuk periode ini.');
            }

            $period->update(['status' => 'final']);
            $period = $period->fresh();
            $this->ledger->postPayrollAccrual($period);

            ActivityLogger::log('payroll.finalized', 'Memfinalkan periode gaji '.Carbon::parse($period->period_month)->translatedFormat('F Y'), $period);

            return $period;
        });
    }

    /**
     * Ganti seluruh komponen (tambahan/potongan) sebuah slip. Hanya selama periode masih draft; total diterima dihitung
     * ulang dan tidak boleh negatif.
     *
     * @param  array<int, array{type?:string, label?:string, amount?:int|float|string}>  $rows
     */
    public function setComponents(Payslip $slip, array $rows, User $admin): Payslip
    {
        return DB::transaction(function () use ($slip, $rows, $admin) {
            $period = PayrollPeriod::whereKey($slip->payroll_period_id)->lockForUpdate()->firstOrFail();

            if ($period->status !== 'draft') {
                throw new RuntimeException('Komponen gaji hanya bisa diubah selama periode masih draft.');
            }

            $clean = [];
            foreach ($rows as $row) {
                $label = trim((string) ($row['label'] ?? ''));
                $amount = (float) ($row['amount'] ?? 0);
                $type = $row['type'] ?? '';

                if ($label === '' && $amount == 0.0) {
                    continue;
                }

                if (! isset(PayslipComponent::TYPES[$type]) || $label === '' || $amount <= 0) {
                    throw new RuntimeException('Tiap komponen harus punya jenis, nama, dan nominal lebih dari 0.');
                }

                $clean[] = ['type' => $type, 'label' => mb_substr($label, 0, 100), 'amount' => $amount];
            }

            $slip->components()->delete();
            foreach ($clean as $c) {
                $slip->components()->create($c);
            }

            $total = $slip->computeTotal();
            if ($total < 0) {
                throw new RuntimeException('Potongan melebihi gaji: total diterima tidak boleh negatif.');
            }

            $slip->update(['total_gaji' => $total]);

            ActivityLogger::log('payroll.components_set', 'Mengubah komponen gaji slip #'.$slip->id.' ('.count($clean).' komponen)', $slip, [], $admin);

            return $slip->fresh('components');
        });
    }

    /** Catat bahwa gaji periode final sudah ditransfer ke karyawan. Terkunci seperti final; tidak bisa dibatalkan lewat aplikasi. */
    public function markPaid(PayrollPeriod $period, User $admin, ?string $paidOn = null, ?string $note = null): PayrollPeriod
    {
        return DB::transaction(function () use ($period, $admin, $paidOn, $note) {
            $period = PayrollPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();

            if ($period->status === 'dibayar') {
                throw new RuntimeException('Periode ini sudah ditandai dibayar.');
            }

            if ($period->status !== 'final') {
                throw new RuntimeException('Periode harus difinalkan dulu sebelum ditandai dibayar.');
            }

            $date = $paidOn ? Carbon::parse($paidOn) : now();
            if ($date->isFuture()) {
                throw new RuntimeException('Tanggal bayar tidak boleh di masa depan.');
            }

            $period->update(['status' => 'dibayar', 'paid_on' => $date->toDateString(), 'paid_by' => $admin->id, 'payment_note' => filled($note) ? trim($note) : null]);
            $this->ledger->postPayrollPayment($period->fresh());

            ActivityLogger::log('payroll.paid', 'Menandai gaji '.Carbon::parse($period->period_month)->translatedFormat('F Y').' sudah dibayar ('.$date->format('d/m/Y').')', $period, [], $admin);

            return $period;
        });
    }

    protected function countHadirDays(Employee $employee, Carbon $start, Carbon $end): int
    {
        // count('col') sesudah distinct() butuh ekspresi SQL mentah, bukan
        // alias dari selectRaw() — alias itu tidak dikenal query aggregate
        // terpisah yang dibuat count() secara internal (bug ditemukan saat
        // verifikasi, sempat gagal dengan "Unknown column 'attended_date'").
        return $this->attendanceQuery($employee, $start, $end)
            ->distinct()
            ->count(DB::raw('DATE(verified_at)'));
    }

    /**
     * Daftar tanggal hadir untuk drill-down detail slip gaji (2026-09-22) —
     * angka `total_shift_hadir` sudah ada sejak Fase 9, tapi tidak ada cara
     * melihat TANGGAL mana saja yang dihitung tanpa query manual ke DB.
     *
     * @return list<string>
     */
    public function hadirDates(Employee $employee, Carbon $start, Carbon $end): array
    {
        return $this->attendanceQuery($employee, $start, $end)
            ->selectRaw('DATE(verified_at) as attended_date')
            ->distinct()
            ->orderBy('attended_date')
            ->pluck('attended_date')
            ->all();
    }

    protected function attendanceQuery(Employee $employee, Carbon $start, Carbon $end)
    {
        return AttendanceLog::where('user_id', $employee->user_id)
            ->whereBetween('verified_at', [$start, $end])
            ->where('verification_status', '!=', 'tidak_sesuai')
            ->where(function ($query) use ($employee) {
                $query->where('company_id', $employee->company_id)
                    ->orWhereHas('outlet', fn ($q) => $q->where('company_id', $employee->company_id));
            });
    }
}
