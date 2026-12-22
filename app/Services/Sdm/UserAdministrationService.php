<?php

namespace App\Services\Sdm;

use App\Models\Company;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserCompanyRole;
use App\Models\UserOutletRole;
use App\Services\ActivityLogger;
use Illuminate\Support\Collection;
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
        'spv_regional' => 'SPV Regional',
        'spv_produksi' => 'SPV Produksi',
        'spv_packing' => 'SPV Packing',
        'spv_pengiriman' => 'SPV Pengiriman',
    ];

    /** Peran → jenis PT tempat peran itu sah. */
    public const ROLE_COMPANY_TYPE = [
        'admin_pusat' => 'holding',
        'manajer_holding' => 'holding',
        'owner' => 'holding',
        'spv_regional' => 'penjualan',
        'spv_produksi' => 'produksi',
        'spv_packing' => 'packing',
        'spv_pengiriman' => 'pengiriman',
    ];

    /** Peran di outlet (user_outlet_roles) → label. */
    public const OUTLET_ROLES = [
        'kasir' => 'Kasir',
        'spv_regional' => 'SPV Regional (aplikasi kasir)',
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
            $user->outletRoles()->where('is_active', true)->get()->map(fn ($r) => ['role' => $r->role, 'outlet_id' => $r->outlet_id])->all(),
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

        if ($active) {
            $this->assertOutletsNotHeldByOtherRegional($user, $user->regionOutletIds()->all());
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

            if ($company->type !== self::ROLE_COMPANY_TYPE[$role]) {
                throw new RuntimeException(self::COMPANY_ROLES[$role].' hanya bisa ditempatkan di PT berjenis "'.self::ROLE_COMPANY_TYPE[$role].'", bukan "'.$company->name.'".');
            }

            $clean[$role.'|'.$company->id] = ['role' => $role, 'company_id' => (int) $company->id];
        }

        return array_values($clean);
    }

    /** @param  array<int, array{role?:string, outlet_id?:int|string}>  $rows */
    private function cleanOutletRoles(array $rows): array
    {
        $clean = [];

        foreach ($rows as $row) {
            $role = $row['role'] ?? null;
            $outletId = $row['outlet_id'] ?? null;

            if (! $role || ! $outletId) {
                continue;
            }

            if (! isset(self::OUTLET_ROLES[$role])) {
                throw new RuntimeException("Peran outlet \"{$role}\" tidak valid.");
            }

            if (! Outlet::whereKey($outletId)->exists()) {
                throw new RuntimeException('Outlet tidak ditemukan.');
            }

            $clean[$role.'|'.$outletId] = ['role' => $role, 'outlet_id' => (int) $outletId];
        }

        return array_values($clean);
    }

    /**
     * SPV Regional butuh dua sisi sekaligus: peran panel di PT Penjualan (untuk approve) dan minimal satu outlet (wilayahnya).
     * Hanya salah satu = akun setengah jadi: bisa login tetapi tak melihat apa pun, atau punya outlet tetapi tak bisa approve.
     */
    private function assertRegionalRolesPaired(array $companyRoles, array $outletRoles): void
    {
        $hasPanel = collect($companyRoles)->contains('role', 'spv_regional');
        $hasOutlet = collect($outletRoles)->contains('role', 'spv_regional');

        if ($hasPanel && ! $hasOutlet) {
            throw new RuntimeException('SPV Regional harus punya minimal satu outlet (wilayahnya). Tambahkan peran outlet "SPV Regional".');
        }

        if ($hasOutlet && ! $hasPanel) {
            throw new RuntimeException('Peran outlet SPV Regional harus disertai peran panel "SPV Regional" di PT Penjualan agar bisa approve.');
        }
    }

    /** Outlet yang tidak punya SPV Regional aktif — pengajuan PO/returnya tidak ada yang menyetujui. */
    public static function outletsWithoutRegional(): Collection
    {
        return Outlet::orderBy('name')->get()->filter(fn ($o) => ! UserOutletRole::where('outlet_id', $o->id)->where('role', 'spv_regional')->where('is_active', true)
            ->whereHas('user', fn ($q) => $q->where('is_active', true))->exists())->values();
    }

    /**
     * Satu outlet = satu SPV Regional aktif. Dua orang di satu outlet membuat penyetuju dan wilayah laporan ambigu;
     * untuk memindahkan outlet, lepas dulu dari SPV lama. (Aturan sementara — lihat docs/Asumsi_Sementara.md.)
     *
     * @param  array<int, int>  $outletIds
     */
    private function assertOutletsNotHeldByOtherRegional(User $user, array $outletIds): void
    {
        $holder = UserOutletRole::with(['user', 'outlet'])
            ->whereIn('outlet_id', $outletIds)->where('role', 'spv_regional')->where('is_active', true)
            ->where('user_id', '!=', $user->id)
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->first();

        if ($holder) {
            throw new RuntimeException("Outlet {$holder->outlet->name} sudah dipegang SPV Regional {$holder->user->name}. Lepas outlet itu dari akun tersebut terlebih dahulu.");
        }
    }

    private function syncRoles(User $user, array $companyRoles, array $outletRoles): void
    {
        $this->assertRegionalRolesPaired($companyRoles, $outletRoles);

        if ($user->is_active !== false) {
            $this->assertOutletsNotHeldByOtherRegional($user, collect($outletRoles)->where('role', 'spv_regional')->pluck('outlet_id')->all());
        }

        UserCompanyRole::where('user_id', $user->id)->delete();
        foreach ($companyRoles as $r) {
            UserCompanyRole::create(['user_id' => $user->id, 'company_id' => $r['company_id'], 'role' => $r['role'], 'is_active' => true]);
        }

        UserOutletRole::where('user_id', $user->id)->delete();
        foreach ($outletRoles as $r) {
            UserOutletRole::create(['user_id' => $user->id, 'outlet_id' => $r['outlet_id'], 'role' => $r['role'], 'is_active' => true]);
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
            array_map(fn ($r) => (self::OUTLET_ROLES[$r['role']] ?? $r['role']).' — '.($outlets[$r['outlet_id']] ?? '?'), $outletRoles),
        );
    }
}
