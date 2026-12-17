<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Login staf: langkah wajah yang menggantung bisa dibatalkan ("Bukan Anda? Ganti akun") agar bisa masuk dengan akun lain. */
class StaffLoginResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_pending_face_step_can_be_cancelled_to_log_in_with_another_account(): void
    {
        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        config(['review.demo_face_bypass' => false]);

        $company = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $user = User::create(['name' => 'SPV Wajah', 'username' => 'spvwajah', 'password' => 'Rahasia#123', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $user->id, 'company_id' => $company->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DeviceProvisioning::create(['company_id' => $company->id, 'device_token' => 'tok', 'provisioned_by' => $user->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        // kredensial benar, tetapi wajib wajah → sesi menggantung di langkah wajah
        $this->post('/staff/login/credential?device_token=tok', ['username' => 'spvwajah', 'password' => 'Rahasia#123'])->assertRedirect();
        $this->get('/staff/login?device_token=tok')->assertInertia(fn (Assert $page) => $page->where('step', 'face'));
        $this->get('/staff/login?device_token=tok')->assertInertia(fn (Assert $page) => $page->where('step', 'face'));   // tetap menempel

        $this->post('/staff/login/reset?device_token=tok')->assertRedirect(route('staff.login'));

        $this->assertNull(session('staff_login.user_id'));
        $this->get('/staff/login?device_token=tok')->assertInertia(fn (Assert $page) => $page->where('step', 'credential'));
    }
}
