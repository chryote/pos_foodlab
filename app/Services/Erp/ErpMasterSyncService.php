<?php

namespace App\Services\Erp;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Menerima / menarik sinkronisasi data master (Company, Outlet, Employee) dari erp_foodlab
 * sambil menjaga kolom operasional khusus POS (modal_awal, PIN outlet, shared credentials).
 */
class ErpMasterSyncService
{
    /**
     * @param  array{companies?: array<int, array<string, mixed>>, outlets?: array<int, array<string, mixed>>, employees?: array<int, array<string, mixed>>}  $payload
     * @return array{companies: int, outlets: int, employees: int}
     */
    public function applyBatch(array $payload, bool $deactivateUnlinked = false): array
    {
        return DB::transaction(function () use ($payload, $deactivateUnlinked): array {
            $companyErpIds = [];
            $outletErpIds = [];
            $employeeErpIds = [];

            foreach ($payload['companies'] ?? [] as $row) {
                $company = $this->upsertCompany($row);
                $companyErpIds[] = (int) $company->erp_id;
            }

            foreach ($payload['outlets'] ?? [] as $row) {
                $outlet = $this->upsertOutlet($row);
                $outletErpIds[] = (int) $outlet->erp_id;
            }

            foreach ($payload['employees'] ?? [] as $row) {
                $employee = $this->upsertEmployee($row);
                $employeeErpIds[] = (int) $employee->erp_id;
            }

            if ($deactivateUnlinked) {
                Company::query()
                    ->where(fn ($q) => $q->whereNull('erp_id')->orWhereNotIn('erp_id', $companyErpIds))
                    ->update(['is_active' => false]);

                Outlet::query()
                    ->where(fn ($q) => $q->whereNull('erp_id')->orWhereNotIn('erp_id', $outletErpIds))
                    ->update(['is_active' => false]);

                Employee::query()
                    ->where(fn ($q) => $q->whereNull('erp_id')->orWhereNotIn('erp_id', $employeeErpIds))
                    ->update(['status' => 'nonaktif']);
            }

            return [
                'companies' => count($companyErpIds),
                'outlets' => count($outletErpIds),
                'employees' => count($employeeErpIds),
            ];
        });
    }

    /**
     * Tarik snapshot penuh data master dari erp_foodlab menggunakan endpoint HMAC-signed.
     *
     * @return array{companies: int, outlets: int, employees: int}
     */
    public function pullFromErp(bool $deactivateUnlinked = false): array
    {
        $baseUrl = rtrim((string) config('erp_sync.url'), '/');
        $secret = (string) config('erp_sync.secret');

        if ($baseUrl === '' || $secret === '') {
            throw new RuntimeException('ERP_SYNC_URL dan ERP_SYNC_SECRET wajib diatur sebelum menjalankan sinkronisasi.');
        }

        $body = json_encode([], JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        $response = Http::timeout((int) config('erp_sync.timeout', 10))
            ->withOptions(['verify' => (bool) config('erp_sync.verify_ssl', true)])
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'X-Pos-Sync-Timestamp' => $timestamp,
                'X-Pos-Sync-Signature' => $signature,
            ])
            ->withBody($body, 'application/json')
            ->post($baseUrl.'/api/v1/pos-sync/master-data');

        if (! $response->successful()) {
            throw new RuntimeException(
                sprintf('Gagal menarik data dari ERP (%d): %s', $response->status(), $response->body())
            );
        }

        /** @var array<string, mixed> $data */
        $data = (array) ($response->json('data') ?? []);

        return $this->applyBatch($data, $deactivateUnlinked);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function upsertCompany(array $row): Company
    {
        $erpId = (int) $row['erp_id'];
        $name = trim((string) $row['name']);
        $series = (int) ($row['series'] ?? 1);
        $type = (string) ($row['type'] ?? 'Utama');
        $isActive = (bool) ($row['is_active'] ?? true);

        $company = Company::where('erp_id', $erpId)->first();

        if (! $company && ! empty($row['code'])) {
            $company = Company::whereNull('erp_id')->where('code', (string) $row['code'])->first();
        }

        if (! $company) {
            $company = Company::whereNull('erp_id')->where('name', $name)->first();
        }

        $code = $company?->code ?: $this->resolveUniqueCompanyCode($row['code'] ?? null, $name, $series, $erpId);

        if ($company) {
            $company->forceFill([
                'erp_id' => $erpId,
                'code' => $code,
                'name' => $name,
                'series' => $series,
                'type' => $type,
                'is_active' => $isActive,
            ])->save();

            return $company;
        }

        return Company::create([
            'erp_id' => $erpId,
            'code' => $code,
            'name' => $name,
            'series' => $series,
            'type' => $type,
            'is_active' => $isActive,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function upsertOutlet(array $row): Outlet
    {
        $erpId = (int) $row['erp_id'];
        $companyErpId = (int) $row['company_erp_id'];
        $company = Company::where('erp_id', $companyErpId)->first();

        if (! $company) {
            throw new RuntimeException("Perusahaan ERP #{$companyErpId} belum tersinkronisasi untuk outlet #{$erpId}.");
        }

        $name = trim((string) $row['name']);
        $code = isset($row['code']) && trim((string) $row['code']) !== '' ? strtoupper(trim((string) $row['code'])) : null;
        $address = isset($row['address']) && trim((string) $row['address']) !== '' ? trim((string) $row['address']) : null;
        $isActive = (bool) ($row['is_active'] ?? true);

        $outlet = Outlet::where('erp_id', $erpId)->first()
            ?? Outlet::whereNull('erp_id')->where('name', $name)->first();

        if ($outlet) {
            // Jangan menimpa kolom khusus POS: modal_awal, pin_hash/encrypted, shared_username/password.
            $outlet->forceFill([
                'erp_id' => $erpId,
                'company_id' => $company->id,
                'code' => $code,
                'name' => $name,
                'address' => $address,
                'is_active' => $isActive,
            ])->save();

            return $outlet;
        }

        return Outlet::create([
            'erp_id' => $erpId,
            'company_id' => $company->id,
            'code' => $code,
            'name' => $name,
            'address' => $address,
            'is_active' => $isActive,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function upsertEmployee(array $row): Employee
    {
        $erpId = (int) $row['erp_id'];
        $companyErpId = (int) $row['company_erp_id'];
        $company = Company::where('erp_id', $companyErpId)->first();

        if (! $company) {
            throw new RuntimeException("Perusahaan ERP #{$companyErpId} belum tersinkronisasi untuk pegawai #{$erpId}.");
        }

        $email = isset($row['email']) && trim((string) $row['email']) !== '' ? trim((string) $row['email']) : null;
        $employee = Employee::where('erp_id', $erpId)->first();

        if (! $employee && $email !== null) {
            $employee = Employee::whereNull('erp_id')->where('email', $email)->first();
        }

        $userId = $employee?->user_id;

        if ($userId === null && $email !== null) {
            $matchedUser = User::where('email', $email)->first();
            $userAlreadyLinked = $matchedUser
                ? Employee::where('user_id', $matchedUser->id)
                    ->where(fn ($q) => $q->whereNull('erp_id')->orWhere('erp_id', '!=', $erpId))
                    ->exists()
                : false;

            if ($matchedUser && ! $userAlreadyLinked) {
                $userId = $matchedUser->id;
            }
        }

        $attributes = [
            'erp_id' => $erpId,
            'user_id' => $userId,
            'company_id' => $company->id,
            'name' => trim((string) $row['name']),
            'jenis_kelamin' => $row['jenis_kelamin'] ?? null,
            'no_hp' => $row['no_hp'] ?? null,
            'email' => $email,
            'employment_type' => $row['employment_type'] ?? 'tetap',
            'base_salary' => (float) ($row['base_salary'] ?? 0),
            'joined_at' => $row['joined_at'] ?? ($employee?->joined_at?->toDateString() ?? now()->toDateString()),
            'ended_at' => $row['ended_at'] ?? null,
            'status' => $row['status'] ?? 'aktif',
        ];

        if ($employee) {
            $employee->forceFill($attributes)->save();

            return $employee;
        }

        return Employee::create($attributes);
    }

    private function resolveUniqueCompanyCode(?string $preferred, string $name, int $series, int $erpId): string
    {
        $candidate = filled($preferred)
            ? Str::upper(trim((string) $preferred))
            : Str::upper(Str::limit(Str::slug($name, '_'), 38, '')).'_S'.$series.'_'.$erpId;

        if (! Company::where('code', $candidate)->exists()) {
            return Str::limit($candidate, 50, '');
        }

        return Str::limit('ERP_'.$erpId.'_S'.$series, 50, '');
    }
}
