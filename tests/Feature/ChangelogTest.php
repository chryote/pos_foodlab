<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Support\Changelog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Daftar "Yang Baru" (config/changelog.php) di tombol kiri bawah layar kasir: isi berkas dijaga formatnya, urutan,
 * chip "Baru" (7 hari terakhir, murni dari tanggal), filter modul, dan prop sampai ke halaman POS.
 */
class ChangelogTest extends TestCase
{
    use RefreshDatabase;

    public function test_real_config_is_well_formed_with_unique_keys(): void
    {
        $entries = config('changelog');
        $this->assertNotEmpty($entries);

        $keys = array_column($entries, 'key');
        $this->assertSame($keys, array_unique($keys), 'kunci entri harus unik');

        foreach ($entries as $e) {
            foreach (['key', 'tanggal', 'modul', 'jenis', 'judul', 'isi'] as $f) {
                $this->assertArrayHasKey($f, $e, "entri {$e['key']} kekurangan field $f");
                $this->assertNotEmpty($e[$f], "field $f kosong di {$e['key']}");
            }
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $e['tanggal']);
            $this->assertNotFalse(\DateTime::createFromFormat('Y-m-d', $e['tanggal']), "tanggal tidak sah di {$e['key']}");
            $this->assertContains($e['jenis'], Changelog::KINDS);
            $this->assertSame([], array_diff($e['modul'], Changelog::MODULES), "modul tidak dikenal di {$e['key']}");
        }
    }

    public function test_entries_are_newest_first_and_recent_ones_are_flagged(): void
    {
        config(['changelog' => [
            ['key' => 'a', 'tanggal' => '2026-09-20', 'modul' => ['pos'], 'jenis' => 'perbaikan', 'judul' => 'Lama', 'isi' => 'x'],
            ['key' => 'b', 'tanggal' => '2026-10-05', 'modul' => ['pos'], 'jenis' => 'fitur', 'judul' => 'Hari ini', 'isi' => 'x'],
            ['key' => 'c', 'tanggal' => '2026-09-28', 'modul' => ['pos'], 'jenis' => 'perubahan', 'judul' => 'Tepat 7 hari', 'isi' => 'x'],
            ['key' => 'd', 'tanggal' => '2026-09-27', 'modul' => ['pos'], 'jenis' => 'fitur', 'judul' => '8 hari lalu', 'isi' => 'x'],
        ]]);

        $list = Changelog::for('pos', Carbon::parse('2026-10-05 15:30:00'));

        $this->assertSame(['b', 'c', 'd', 'a'], array_column($list, 'key'));
        $this->assertSame(['b' => true, 'c' => true, 'd' => false, 'a' => false], array_column($list, 'baru', 'key'));
    }

    public function test_same_day_entries_keep_file_order_and_date_label_is_indonesian(): void
    {
        config(['changelog' => [
            ['key' => 'x1', 'tanggal' => '2026-10-05', 'modul' => ['pos'], 'jenis' => 'fitur', 'judul' => 'Pertama di berkas', 'isi' => 'x'],
            ['key' => 'x2', 'tanggal' => '2026-10-05', 'modul' => ['pos'], 'jenis' => 'fitur', 'judul' => 'Kedua di berkas', 'isi' => 'x'],
        ]]);

        $list = Changelog::for('pos', Carbon::parse('2026-10-05'));

        $this->assertSame(['x1', 'x2'], array_column($list, 'key'));
        $this->assertSame('5 Okt 2026', $list[0]['tanggalLabel']);
    }

    public function test_only_entries_for_the_requested_module_are_returned(): void
    {
        config(['changelog' => [
            ['key' => 'p', 'tanggal' => '2026-10-05', 'modul' => ['pos'], 'jenis' => 'fitur', 'judul' => 'POS', 'isi' => 'x'],
            ['key' => 'q', 'tanggal' => '2026-10-05', 'modul' => ['panel'], 'jenis' => 'fitur', 'judul' => 'Panel', 'isi' => 'x'],
            ['key' => 'r', 'tanggal' => '2026-10-05', 'modul' => ['pos', 'panel'], 'jenis' => 'fitur', 'judul' => 'Keduanya', 'isi' => 'x'],
        ]]);

        $this->assertSame(['p', 'r'], array_column(Changelog::for('pos', Carbon::parse('2026-10-05')), 'key'));
        $this->assertSame(['q', 'r'], array_column(Changelog::for('panel', Carbon::parse('2026-10-05')), 'key'));
        $this->assertSame([], Changelog::for('tidak-ada', Carbon::parse('2026-10-05')));
    }

    public function test_every_sorot_points_to_a_real_route_and_its_marker_exists_in_the_code(): void
    {
        $js = '';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('js'), \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (in_array($file->getExtension(), ['jsx', 'js'], true)) {
                $js .= file_get_contents($file->getPathname());
            }
        }

        $withSorot = 0;
        foreach (config('changelog') as $e) {
            if (! isset($e['sorot'])) {
                continue;
            }
            $withSorot++;
            $s = $e['sorot'];
            $this->assertTrue(\Illuminate\Support\Facades\Route::has($s['halaman']), "rute {$s['halaman']} tidak ada ({$e['key']})");
            $this->assertNotEmpty($s['target'], "target kosong di {$e['key']}");
            $this->assertNotEmpty($s['catatan'], "catatan gelembung kosong di {$e['key']}");
            $this->assertStringContainsString('data-sorot="'.$s['target'].'"', $js, "penanda data-sorot=\"{$s['target']}\" tidak ada di kode ({$e['key']})");
        }
        $this->assertGreaterThan(0, $withSorot);
    }

    public function test_sorot_is_exposed_as_relative_path_and_is_null_when_not_defined(): void
    {
        config(['changelog' => [
            ['key' => 'a', 'tanggal' => '2026-10-05', 'modul' => ['pos'], 'jenis' => 'fitur', 'judul' => 'Ada tempatnya', 'isi' => 'x',
                'sorot' => ['halaman' => 'pos.antrian', 'target' => 'tombol-x', 'catatan' => 'Di sini.']],
            ['key' => 'b', 'tanggal' => '2026-10-05', 'modul' => ['pos'], 'jenis' => 'perbaikan', 'judul' => 'Tanpa tempat', 'isi' => 'x'],
        ]]);

        $list = Changelog::for('pos', Carbon::parse('2026-10-05'));

        $this->assertSame(['path' => '/pos/antrian', 'target' => 'tombol-x', 'catatan' => 'Di sini.'], $list[0]['sorot']);
        $this->assertNull($list[1]['sorot']);
    }

    public function test_pos_pages_receive_the_list_and_it_is_empty_when_nothing_is_defined(): void
    {
        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        $company = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $outlet = Outlet::create(['company_id' => $company->id, 'name' => 'Caturtunggal']);
        $kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $kasir->id, 'outlet_id' => $outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $outlet->id, 'device_token' => 'tok', 'provisioned_by' => $kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        foreach (['/pos', '/pos/antrian', '/pos/dashboard', '/pos/cuaca'] as $url) {
            $props = $this->actingAs($kasir)->get($url.'?device_token=tok')->viewData('page')['props'];
            $this->assertNotEmpty($props['changelog'], "$url harus membawa daftar Yang Baru");
            $this->assertContains('2026-10-05-angka-antrian', array_column($props['changelog'], 'key'));
        }

        config(['changelog' => []]);
        $props = $this->actingAs($kasir)->get('/pos?device_token=tok')->viewData('page')['props'];
        $this->assertSame([], $props['changelog'], 'daftar kosong -> tombol tidak ditampilkan');
    }
}
