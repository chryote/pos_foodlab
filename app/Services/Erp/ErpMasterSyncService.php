<?php

namespace App\Services\Erp;

use App\Models\Brand;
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
     * @param  array{companies?: array<int, array<string, mixed>>, brands?: array<int, array<string, mixed>>, outlets?: array<int, array<string, mixed>>, employees?: array<int, array<string, mixed>>}  $payload
     * @return array{companies: int, brands: int, outlets: int, employees: int}
     */
    public function applyBatch(array $payload, bool $deactivateUnlinked = false): array
    {
        return DB::transaction(function () use ($payload, $deactivateUnlinked): array {
            $companyErpIds = [];
            $brandErpIds = [];
            $outletErpIds = [];
            $employeeErpIds = [];

            foreach ($payload['companies'] ?? [] as $row) {
                $company = $this->upsertCompany($row);
                $companyErpIds[] = (int) $company->erp_id;
            }

            foreach ($payload['brands'] ?? [] as $row) {
                $brand = $this->upsertBrand($row);
                $brandErpIds[] = (int) $brand->erp_id;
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

                Brand::query()
                    ->where(fn ($q) => $q->whereNull('erp_id')->orWhereNotIn('erp_id', $brandErpIds))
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
                'brands' => count($brandErpIds),
                'outlets' => count($outletErpIds),
                'employees' => count($employeeErpIds),
            ];
        });
    }

    /**
     * Tarik snapshot penuh data master dari erp_foodlab menggunakan endpoint HMAC-signed.
     *
     * @return array{companies: int, brands: int, outlets: int, employees: int}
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
    private function upsertBrand(array $row): Brand
    {
        $erpId = (int) $row['erp_id'];
        $name = trim((string) $row['name']);
        $isActive = (bool) ($row['is_active'] ?? true);

        $brand = Brand::where('erp_id', $erpId)->first()
            ?? Brand::whereNull('erp_id')->where('name', $name)->first();

        if ($brand) {
            $brand->forceFill([
                'erp_id' => $erpId,
                'name' => $name,
                'is_active' => $isActive,
            ])->save();

            return $brand;
        }

        return Brand::create([
            'erp_id' => $erpId,
            'name' => $name,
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
        $area = isset($row['area']) && trim((string) $row['area']) !== '' ? trim((string) $row['area']) : null;
        $cityId = isset($row['city_id']) && is_numeric($row['city_id']) ? (int) $row['city_id'] : null;
        $cityName = isset($row['city_name']) && trim((string) $row['city_name']) !== '' ? trim((string) $row['city_name']) : null;
        $isActive = (bool) ($row['is_active'] ?? true);

        $outlet = Outlet::where('erp_id', $erpId)->first()
            ?? Outlet::whereNull('erp_id')->where('name', $name)->first();

        $brandId = $outlet?->brand_id;
        if (array_key_exists('brand_erp_id', $row)) {
            if ($row['brand_erp_id'] === null) {
                $brandId = null;
            } else {
                $brandErpId = (int) $row['brand_erp_id'];
                $brand = Brand::where('erp_id', $brandErpId)->first();
                if (! $brand) {
                    throw new RuntimeException("Brand ERP #{$brandErpId} belum tersinkronisasi untuk outlet #{$erpId}.");
                }
                $brandId = $brand->id;
            }
        }

        if ($outlet) {
            // Jangan menimpa kolom khusus POS: modal_awal, pin_hash/encrypted, shared_username/password.
            $outlet->forceFill([
                'erp_id' => $erpId,
                'company_id' => $company->id,
                'brand_id' => $brandId,
                'code' => $code,
                'name' => $name,
                'address' => $address,
                'area' => $area,
                'city_id' => $cityId,
                'city_name' => $cityName,
                'is_active' => $isActive,
            ])->save();

            return $outlet;
        }

        return Outlet::create([
            'erp_id' => $erpId,
            'company_id' => $company->id,
            'brand_id' => $brandId,
            'code' => $code,
            'name' => $name,
            'address' => $address,
            'area' => $area,
            'city_id' => $cityId,
            'city_name' => $cityName,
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

        $name = trim((string) $row['name']);
        $email = isset($row['email']) && trim((string) $row['email']) !== '' ? trim((string) $row['email']) : null;
        $employeeType = in_array(($row['employee_type'] ?? null), ['outlet', 'office'], true)
            ? (string) $row['employee_type']
            : ($employee?->employee_type ?? 'office');
        $status = (string) ($row['status'] ?? 'aktif');
        $isActive = $status === 'aktif';

        $employee = Employee::where('erp_id', $erpId)->first();

        if (! $employee && $email !== null) {
            $employee = Employee::whereNull('erp_id')->where('email', $email)->first();
        }

        $employeeType = in_array(($row['employee_type'] ?? null), ['outlet', 'office'], true)
            ? (string) $row['employee_type']
            : ($employee?->employee_type ?? 'office');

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

        if ($employeeType === 'outlet') {
            if ($userId === null && $isActive) {
                $userEmail = $email !== null && ! User::where('email', $email)->exists() ? $email : null;
                $createdUser = User::create([
                    'name' => $name,
                    'username' => $this->resolveUniqueUsername($name, $erpId),
                    'email' => $userEmail,
                    'password' => '123456789',
                    'is_active' => true,
                ]);
                $userId = $createdUser->id;
            } elseif ($userId !== null) {
                $linkedUser = User::find($userId);
                if ($linkedUser) {
                    $userUpdates = [
                        'name' => $name,
                        'is_active' => $isActive,
                    ];
                    if ($email !== null && $linkedUser->email !== $email && ! User::where('email', $email)->where('id', '!=', $linkedUser->id)->exists()) {
                        $userUpdates['email'] = $email;
                    }
                    $linkedUser->forceFill($userUpdates)->save();
                }
            }
        }

        $dailyPayrollAmount = array_key_exists('daily_payroll_amount', $row)
            ? ($row['daily_payroll_amount'] !== null ? (float) $row['daily_payroll_amount'] : null)
            : $employee?->daily_payroll_amount;

        $employmentStatusName = array_key_exists('employment_status_name', $row)
            ? ($row['employment_status_name'] !== null && trim((string) $row['employment_status_name']) !== ''
                ? trim((string) $row['employment_status_name'])
                : null)
            : $employee?->employment_status_name;

        $photoUrl = array_key_exists('photo_url', $row)
            ? ($row['photo_url'] !== null && trim((string) $row['photo_url']) !== ''
                ? trim((string) $row['photo_url'])
                : null)
            : $employee?->photo_url;

        $attributes = [
            'erp_id' => $erpId,
            'user_id' => $userId,
            'company_id' => $company->id,
            'employee_type' => $employeeType,
            'name' => $name,
            'jenis_kelamin' => $row['jenis_kelamin'] ?? null,
            'no_hp' => $row['no_hp'] ?? null,
            'email' => $email,
            'photo_url' => $photoUrl,
            'employment_type' => $row['employment_type'] ?? 'tetap',
            'employment_status_name' => $employmentStatusName,
            'base_salary' => (float) ($row['base_salary'] ?? 0),
            'daily_payroll_amount' => $dailyPayrollAmount,
            'joined_at' => $row['joined_at'] ?? ($employee?->joined_at?->toDateString() ?? now()->toDateString()),
            'ended_at' => $row['ended_at'] ?? null,
            'status' => $status,
        ];

        if ($employee) {
            $employee->forceFill($attributes)->save();

            return $employee;
        }

        return Employee::create($attributes);
    }

    private function resolveUniqueUsername(string $name, int $erpId): string
    {
        $slug = Str::lower(Str::slug($name, '.'));
        $base = preg_replace('/[^a-z0-9._-]/', '', $slug) ?: 'crew.'.$erpId;
        if (strlen($base) < 3) {
            $base = str_pad($base, 3, '0');
        }
        $base = Str::limit($base, 40, '');

        $candidate = $base;
        $suffix = 1;
        while (User::where('username', $candidate)->exists()) {
            $candidate = Str::limit($base, 40, '').'.'.$suffix;
            $suffix++;
        }

        return $candidate;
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
