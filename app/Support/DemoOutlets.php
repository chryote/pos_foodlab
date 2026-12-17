<?php

namespace App\Support;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Menyiapkan 6 outlet demo (lihat config/demo_outlets.php): mengganti nama outlet lama, membuat outlet baru + perangkat,
 * akun kasir Wilayah 2 (`w2.*`), dan membagi peran SPV Regional per wilayah (spv1 → Wilayah 1, tes.spv → Wilayah 2;
 * akun tes.kasir lama dipensiunkan). Idempotent — aman dipanggil berulang (`dummy:rebuild`, `review:test-accounts`).
 */
class DemoOutlets
{
    public const PASSWORD = 'Demo@2026';

    /** @return Collection<int, Outlet> outlet menurut urutan config */
    public static function ensure(): Collection
    {
        $penjualan = Company::where('type', 'penjualan')->firstOrFail();
        $admin = User::where('username', 'admin')->first() ?? User::first();
        $cfg = config('demo_outlets.outlets');
        $original = Outlet::where('company_id', $penjualan->id)->orderBy('id')->limit(3)->get()->values();

        $outlets = collect($cfg)->map(function (array $c, int $i) use ($penjualan, $original, $admin) {
            $outlet = $i < 3
                ? ($original[$i] ?? Outlet::create(['company_id' => $penjualan->id, 'name' => $c['name'], 'address' => $c['address']]))
                : Outlet::firstOrCreate(['company_id' => $penjualan->id, 'name' => $c['name']], ['address' => $c['address']]);

            $outlet->update(['name' => $c['name'], 'address' => $c['address'], 'is_active' => true]);

            if (! DeviceProvisioning::where('outlet_id', $outlet->id)->where('status', 'aktif')->exists()) {
                DeviceProvisioning::create([
                    'outlet_id' => $outlet->id, 'device_token' => Str::random(48), 'provisioned_by' => $admin->id,
                    'provisioned_at' => now(), 'status' => 'aktif',
                ]);
            }

            return $outlet;
        })->values();

        self::ensureKasirs($outlets, $penjualan);
        self::assignRegions($outlets);

        return $outlets;
    }

    /** Kasir demo untuk outlet Wilayah 2 (username `w2.kasir{outlet}{n}`; bypass wajah lewat prefix `w2.`). */
    private static function ensureKasirs(Collection $outlets, Company $penjualan): void
    {
        foreach (config('demo_outlets.kasir_names') as $idx => $names) {
            $outlet = $outlets[$idx] ?? null;

            if (! $outlet) {
                continue;
            }

            foreach ($names as $n => $name) {
                $username = 'w2.kasir'.($idx + 1).($n + 1);
                $user = User::firstOrCreate(['username' => $username], ['name' => $name, 'password' => self::PASSWORD, 'is_active' => true]);
                $user->forceFill(['must_change_password' => false, 'is_active' => true])->save();

                DB::table('user_outlet_roles')->updateOrInsert(
                    ['user_id' => $user->id, 'outlet_id' => $outlet->id, 'role' => 'kasir'],
                    ['is_active' => 1, 'created_at' => now(), 'updated_at' => now()]
                );

                if (! DB::table('employees')->where('user_id', $user->id)->exists()) {
                    DB::table('employees')->insert([
                        'user_id' => $user->id, 'company_id' => $penjualan->id, 'jenis_kelamin' => $n % 2 ? 'P' : 'L',
                        'no_hp' => '0812000'.str_pad((string) (($idx + 1) * 100 + $n), 4, '0', STR_PAD_LEFT), 'email' => null,
                        'employment_type' => 'paruh_waktu', 'base_salary' => 1800000 + 100000 * $n,
                        'joined_at' => '2026-02-01', 'status' => 'aktif', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    /** SPV Regional per wilayah (peran di wilayah lain dihapus); akun tes.kasir lama dipensiunkan. */
    private static function assignRegions(Collection $outlets): void
    {
        $cfg = config('demo_outlets.outlets');
        $regionOutlets = fn (int $region) => $outlets->filter(fn ($o, $i) => $cfg[$i]['region'] === $region)->pluck('id');

        foreach (config('demo_outlets.regions') as $region => $r) {
            $spv = User::where('username', $r['spv'])->first();

            if (! $spv) {
                continue;
            }

            $mine = $regionOutlets($region);
            DB::table('user_outlet_roles')->where('user_id', $spv->id)->where('role', 'spv_regional')->whereNotIn('outlet_id', $mine)->delete();

            foreach ($mine as $outletId) {
                DB::table('user_outlet_roles')->updateOrInsert(
                    ['user_id' => $spv->id, 'outlet_id' => $outletId, 'role' => 'spv_regional'],
                    ['is_active' => 1, 'created_at' => now(), 'updated_at' => now()]
                );
            }
        }

        // Akun "tes.kasir" (peninggalan sebelum ada kasir w2.*) sudah tidak dipakai: lepas dari semua outlet dan nonaktifkan.
        self::retireTesKasir();
    }

    /** Akun tes.kasir tidak lagi diperlukan (semua kasir Wilayah 2 = `w2.*` tanpa wajah). Idempotent. */
    public static function retireTesKasir(): void
    {
        $tesKasir = User::where('username', 'tes.kasir')->first();

        if ($tesKasir) {
            DB::table('user_outlet_roles')->where('user_id', $tesKasir->id)->delete();
            $tesKasir->update(['is_active' => false]);
        }
    }

    /** Region (1/2) sebuah outlet menurut urutan config, atau null. */
    public static function regionOf(int $index): ?int
    {
        return config('demo_outlets.outlets')[$index]['region'] ?? null;
    }
}
