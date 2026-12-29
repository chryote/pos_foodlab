<?php

namespace App\Services\Sdm;

use App\Models\Company;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserCompanyRole;
use App\Models\UserOutletRole;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Administrasi akun login oleh Admin Pusat: buat akun, ubah data & peran,
 * aktifkan/nonaktifkan, reset password. Semua perubahan dicatat di log aktivitas.
 *
 * Pengaman:
 *  - minimal 1 Admin Pusat AKTIF harus selalu ada (tidak ada yang terkunci dari sistem);
 *  - tidak boleh menonaktifkan akun sendiri;
 *  - pasangan peran–PT divalidasi: tiap peran hanya sah di jenis PT-nya (login staf
 *    memeriksa peran di PT milik device — peran di PT yang salah tidak akan bisa masuk).
 */
class UserAdministrationService
{
    /** Peran panel (user_company_roles) → label. */
    public const COMPANY_ROLES = [
        'admin_pusat' => 'Admin Pusat',
        'manajer_holding' => 'Manajer Holding',
        'owner' => 'Owner',
        'spv_produksi' => 'SPV Produksi',
        'spv_packing' => 'SPV Packing',
        'spv_pengiriman' => 'SPV Pengiriman',
    ];

    /** Peran → peran operasional PT tempat peran itu sah (diterjemahkan ke CompanyType ERP). */
    public const ROLE_COMPANY_TYPE = [
        'admin_pusat' => 'holding',
        'manajer_holding' => 'holding',
        'owner' => 'holding',
        'spv_produksi' => 'produksi',
        'spv_packing' => 'packing',
        'spv_pengiriman' => 'pengiriman',
    ];

    /** Peran di outlet (user_outlet_roles) → label. */
    public const OUTLET_ROLES = [
        'kasir' => 'Kasir',
        'barista' => 'Barista',
    ];

    /** Shift di outlet (user_outlet_roles) → label. */
    public const OUTLET_SHIFTS = [
        1 => 'Shift 1',
        2 => 'Shift 2',
    ];

    /**
     * @param  array{name:string, username:string, email?:?string, company_roles?:array, outlet_roles?:array}  $data
     * @return array{0: User, 1: string} [akun, password sementara — hanya tersedia sekali]
     */
    public function create(array $data, User $actor): array
    {
        $companyRoles = $this->cleanCompanyRoles($data['company_roles'] ?? []);
        $outletRoles = $this->cleanOutletRoles($data['outlet_roles'] ?? []);

        if ($companyRoles === [] && $outletRoles === []) {
            throw new RuntimeException('Pilih minimal satu peran untuk akun ini.');
        }

        $username = $this->normalizeUsername($data['username']);

        if (User::where('username', $username)->exists()) {
            throw new RuntimeException("Username \"{$username}\" sudah dipakai.");
        }

        $password = $this->generatePassword();

        $user = DB::transaction(function () use ($data, $username, $password, $companyRoles, $outletRoles) {
            $user = User::create([
                'name' => $data['name'],
                'username' => $username,
                'email' => $data['email'] ?? null,
                'password' => $password,
                'is_active' => true,
            ]);

            // Akun baru wajib mengganti password sementara saat login pertama.
            $user->forceFill(['must_change_password' => true])->save();

            $this->syncRoles($user, $companyRoles, $outletRoles);

            return $user;
        });

        ActivityLogger::log('user.created', "Membuat akun {$user->username} ({$user->name})", $user, [
            'peran' => $this->describeRoles($companyRoles, $outletRoles),
        ], $actor);

        return [$user, $password];
    }

    /** @param  array{name:string, username:string, email?:?string, company_roles?:array, outlet_roles?:array}  $data */
    public function update(User $user, array $data, User $actor): User
    {
        $companyRoles = $this->cleanCompanyRoles($data['company_roles'] ?? []);
        $outletRoles = $this->cleanOutletRoles($data['outlet_roles'] ?? []);

        if ($companyRoles === [] && $outletRoles === []) {
            throw new RuntimeException('Akun harus punya minimal satu peran. Untuk menutup akses, nonaktifkan akunnya.');
        }

        $username = $this->normalizeUsername($data['username']);

        if (User::where('username', $username)->where('id', '!=', $user->id)->exists()) {
            throw new RuntimeException("Username \"{$username}\" sudah dipakai.");
        }

        $before = $this->describeRoles(
            $user->companyRoles()->where('is_active', true)->get()->map(fn ($r) => ['role' => $r->role, 'company_id' => $r->company_id])->all(),
            $user->outletRoles()->where('is_active', true)->get()->map(fn ($r) => ['role' => $r->role, 'outlet_id' => $r->outlet_id, 'shift' => $r->shift])->all(),
        );

        DB::transaction(function () use ($user, $data, $username, $companyRoles, $outletRoles) {
            $user->update(['name' => $data['name'], 'username' => $username, 'email' => $data['email'] ?? null]);
            $this->syncRoles($user, $companyRoles, $outletRoles);
            $this->assertAdminPusatRemains();
        });

        $after = $this->describeRoles($companyRoles, $outletRoles);

        ActivityLogger::log('user.updated', "Mengubah akun {$user->username}", $user, [
            'peran_sebelum' => $before,
            'peran_sesudah' => $after,
        ], $actor);

        return $user->fresh();
    }

    public function setActive(User $user, bool $active, User $actor): void
    {
        if (! $active && $user->is($actor)) {
            throw new RuntimeException('Anda tidak dapat menonaktifkan akun Anda sendiri.');
        }

        DB::transaction(function () use ($user, $active) {
            $user->update(['is_active' => $active]);
            $this->assertAdminPusatRemains();
        });

        ActivityLogger::log(
            $active ? 'user.activated' : 'user.deactivated',
            ($active ? 'Mengaktifkan' : 'Menonaktifkan')." akun {$user->username}",
            $user,
            [],
            $actor
        );
    }

    /** Reset password: buat password sementara baru dan wajibkan diganti saat login berikutnya. */
    public function resetPassword(User $user, User $actor): string
    {
        $password = $this->generatePassword();

        $user->update(['password' => $password]);
        $user->forceFill(['must_change_password' => true, 'password_changed_at' => null])->save();

        ActivityLogger::log('user.password_reset', "Mereset password akun {$user->username}", $user, [], $actor);

        return $password;
    }

    // ------------------------------------------------------------------

    public function generatePassword(): string
    {
        // Huruf & angka saja, tanpa karakter yang mudah tertukar (0/O, 1/l/I) — dibacakan/ditulis tangan.
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $password = '';

        for ($i = 0; $i < 10; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $password.'#'.random_int(10, 99);   // simbol + angka: memenuhi aturan password profil
    }

    private function normalizeUsername(string $username): string
    {
        $username = Str::lower(trim($username));

        if (! preg_match('/^[a-z0-9._-]{3,50}$/', $username)) {
            throw new RuntimeException('Username hanya boleh huruf kecil, angka, titik, garis bawah, atau strip (3–50 karakter).');
        }

        return $username;
    }

    /** @param  array<int, array{role?:string, company_id?:int|string}>  $rows */
    private function cleanCompanyRoles(array $rows): array
    {
        $clean = [];

        foreach ($rows as $row) {
            $role = $row['role'] ?? null;
            $companyId = $row['company_id'] ?? null;

            if (! $role || ! $companyId) {
                continue;
            }

            if (! isset(self::COMPANY_ROLES[$role])) {
                throw new RuntimeException("Peran \"{$role}\" tidak valid.");
            }

            $company = Company::find($companyId);
            if (! $company) {
                throw new RuntimeException('PT tidak ditemukan.');
            }

            $operationalRole = self::ROLE_COMPANY_TYPE[$role];
            if (! $company->matchesOperationalRole($operationalRole)) {
                $expectedType = Company::operationalTypesFor($operationalRole)[0];
                throw new RuntimeException(self::COMPANY_ROLES[$role].' hanya bisa ditempatkan di PT berjenis "'.$expectedType.'", bukan "'.$company->name.'".');
            }

            $clean[$role.'|'.$company->id] = ['role' => $role, 'company_id' => (int) $company->id];
        }

        return array_values($clean);
    }

    /** @param  array<int, array{role?:string, outlet_id?:int|string, shift?:int|string|null}>  $rows */
    private function cleanOutletRoles(array $rows): array
    {
        $clean = [];

        foreach ($rows as $row) {
            $role = $row['role'] ?? null;
            $outletId = $row['outlet_id'] ?? null;
            $rawShift = $row['shift'] ?? null;
            $shift = $rawShift !== null && $rawShift !== '' ? (int) $rawShift : null;

            if (! $role || ! $outletId) {
                continue;
            }

            if (! isset(self::OUTLET_ROLES[$role])) {
                throw new RuntimeException("Peran outlet \"{$role}\" tidak valid.");
            }

            if ($shift !== null && ! isset(self::OUTLET_SHIFTS[$shift])) {
                throw new RuntimeException("Shift outlet \"{$shift}\" tidak valid.");
            }

            if (! Outlet::whereKey($outletId)->exists()) {
                throw new RuntimeException('Outlet tidak ditemukan.');
            }

            $clean[$role.'|'.$outletId] = [
                'role' => $role,
                'outlet_id' => (int) $outletId,
                'shift' => $shift,
            ];
        }

        return array_values($clean);
    }

    private function syncRoles(User $user, array $companyRoles, array $outletRoles): void
    {
        UserCompanyRole::where('user_id', $user->id)->delete();
        foreach ($companyRoles as $r) {
            UserCompanyRole::create(['user_id' => $user->id, 'company_id' => $r['company_id'], 'role' => $r['role'], 'is_active' => true]);
        }

        UserOutletRole::where('user_id', $user->id)->delete();
        foreach ($outletRoles as $r) {
            UserOutletRole::create([
                'user_id' => $user->id,
                'outlet_id' => $r['outlet_id'],
                'role' => $r['role'],
                'shift' => $r['shift'] ?? null,
                'is_active' => true,
            ]);
        }
    }

    private function assertAdminPusatRemains(): void
    {
        $remaining = UserCompanyRole::where('role', 'admin_pusat')
            ->where('is_active', true)
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->count();

        if ($remaining < 1) {
            throw new RuntimeException('Minimal harus ada 1 Admin Pusat yang aktif. Perubahan dibatalkan.');
        }
    }

    private function describeRoles(array $companyRoles, array $outletRoles): array
    {
        $companies = Company::pluck('name', 'id');
        $outlets = Outlet::pluck('name', 'id');

        return array_merge(
            array_map(fn ($r) => (self::COMPANY_ROLES[$r['role']] ?? $r['role']).' — '.($companies[$r['company_id']] ?? '?'), $companyRoles),
            array_map(function ($r) use ($outlets): string {
                $shiftLabel = ! empty($r['shift']) ? ' ('.(self::OUTLET_SHIFTS[(int) $r['shift']] ?? 'Shift '.$r['shift']).')' : '';

                return (self::OUTLET_ROLES[$r['role']] ?? $r['role']).' — '.($outlets[$r['outlet_id']] ?? '?').$shiftLabel;
            }, $outletRoles),
        );
    }
}
