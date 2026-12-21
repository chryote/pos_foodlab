<?php

namespace Tests\Feature;

use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Models\Company;
use App\Models\Document;
use App\Models\Employee;
use App\Models\FaceEnrollment;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Halaman Daftar Wajah: alamat kembali (`return`) dari tombol di tabel hanya
 * boleh path internal panel; selain itu jatuh ke Akun Pengguna (anti open redirect).
 */
class EnrollFaceReturnTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->admin = User::create(['name' => 'admin', 'username' => 'admin', 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $this->admin->id, 'company_id' => $holding->id, 'role' => 'admin_pusat', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_return_internal_dipakai_apa_adanya(): void
    {
        $this->actingAs($this->admin)
            ->get(route('pos.dev.enroll-face', ['user_id' => $this->admin->id, 'return' => '/admin/employees']))
            ->assertInertia(fn (Assert $page) => $page->where('returnUrl', '/admin/employees'));
    }

    public function test_return_default_akun_pengguna_jika_kosong(): void
    {
        $this->actingAs($this->admin)
            ->get(route('pos.dev.enroll-face'))
            ->assertInertia(fn (Assert $page) => $page->where('returnUrl', '/admin/akun-pengguna'));
    }

    public function test_return_berbahaya_ditolak(): void
    {
        foreach (['https://evil.example/admin', '//evil.example', '/pos/dashboard', '/administrator', '/admin\evil', 'javascript:alert(1)'] as $return) {
            $this->actingAs($this->admin)
                ->get(route('pos.dev.enroll-face', ['return' => $return]))
                ->assertInertia(fn (Assert $page) => $page->where('returnUrl', '/admin/akun-pengguna'), $return);
        }
    }

    public function test_simpan_wajah_tetap_berhasil(): void
    {
        Storage::fake('local');

        $this->actingAs($this->admin)
            ->post(route('pos.dev.enroll-face.store'), [
                'user_id' => $this->admin->id,
                'photo' => UploadedFile::fake()->image('wajah.jpg'),
            ])
            ->assertSessionHas('success');

        $enrollment = FaceEnrollment::where('user_id', $this->admin->id)->firstOrFail();
        $this->assertNotNull($enrollment->photo_path);
        $this->assertNull($enrollment->embedding_data);
        Storage::disk('local')->assertExists($enrollment->photo_path);
        $this->assertSame(1, Document::where('collection', 'face_enrollments')->count());
    }

    public function test_tombol_daftar_wajah_di_tabel_membawa_alamat_kembali(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin);

        $staff = User::create(['name' => 'staf', 'username' => 'staf', 'password' => 'secret', 'is_active' => true]);
        $employee = Employee::create(['user_id' => $staff->id, 'company_id' => Company::first()->id, 'base_salary' => 3000000, 'joined_at' => now()->subYear()->toDateString(), 'employment_type' => 'tetap', 'status' => 'aktif']);

        Livewire::test(ListEmployees::class)
            ->assertSuccessful()
            ->assertTableActionHasUrl('daftarWajah', route('pos.dev.enroll-face', ['user_id' => $staff->id, 'return' => '/admin/employees']), $employee);
    }
}
