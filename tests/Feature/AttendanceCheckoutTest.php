<?php

namespace Tests\Feature;

use App\Filament\Resources\AttendanceLogs\Pages\ListAttendanceLogs;
use App\Models\AttendanceLog;
use App\Models\Company;
use App\Models\Document;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\TestCase;

class AttendanceCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outlet;

    private User $kasir;

    private User $otherKasir;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Storage::fake('local');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru', 'modal_awal' => 200000]);

        $this->kasir = User::create(['name' => 'Kasir Pagi', 'username' => 'kasir.pagi', 'password' => 'secret', 'is_active' => true]);
        $this->otherKasir = User::create(['name' => 'Kasir Sore', 'username' => 'kasir.sore', 'password' => 'secret', 'is_active' => true]);
        $this->admin = User::create(['name' => 'Admin Pusat', 'username' => 'admin.pusat', 'password' => 'secret', 'is_active' => true]);

        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->otherKasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $this->admin->id,
            'company_id' => $this->holding->id,
            'role' => 'admin_pusat',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_logged_in_kasir_can_check_out_with_photo_only_from_pos_and_tutup_shift(): void
    {
        $log = AttendanceLog::create([
            'user_id' => $this->kasir->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subHours(4),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);

        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $this->kasir->id,
            'modal_awal' => 200000,
            'opened_at' => now()->subHours(4),
            'status' => 'berjalan',
        ]);

        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->get(route('pos.tutup-shift'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('selfAttendance.id', $this->kasir->id)
                ->where('selfAttendance.checkedIn', true)
                ->where('selfAttendance.checkedOut', false));

        // Cannot check out before shift is closed
        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->kasir->id,
                'shift_id' => $shift->id,
                'photo' => UploadedFile::fake()->image('early-checkout.png'),
            ])
            ->assertRedirect(route('pos.tutup-shift'))
            ->assertSessionHasErrors('kasir_id');

        $this->assertNull($log->fresh()->checked_out_at);

        // Close shift properly -> check-out succeeds
        $shift->update(['status' => 'ditutup', 'closed_at' => now(), 'kas_fisik' => 200000]);

        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->kasir->id,
                'shift_id' => $shift->id,
                'photo' => UploadedFile::fake()->image('self-checkout.png'),
            ])
            ->assertRedirect(route('pos.tutup-shift'))
            ->assertSessionHas('success');

        $log->refresh();
        $this->assertNotNull($log->checked_out_at);
        $this->assertNotNull($log->checkout_photo_path);
        Storage::disk('local')->assertExists($log->checkout_photo_path);

        $this->assertTrue(
            Document::where('documentable_type', AttendanceLog::class)
                ->where('documentable_id', $log->id)
                ->where('path', $log->checkout_photo_path)
                ->exists()
        );
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'attendance.checkout',
            'subject_id' => $log->id,
        ]);

        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->get(route('pos.tutup-shift'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('selfAttendance.checkedIn', true)
                ->where('selfAttendance.checkedOut', true)
                ->where('selfAttendance.hasCheckoutPhoto', true));
    }

    public function test_pos_can_check_out_another_checked_in_kasir_without_pin_and_blocks_duplicates(): void
    {
        $otherLog = AttendanceLog::create([
            'user_id' => $this->otherKasir->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subHours(5),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);

        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->get(route('pos.home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('attendanceKasirs.0.id', $this->otherKasir->id)
                ->where('attendanceKasirs.0.checkedIn', true)
                ->where('attendanceKasirs.0.checkedOut', false));

        $shift = Shift::where('outlet_id', $this->outlet->id)->where('kasir_id', $this->kasir->id)->firstOrFail();

        // Rejected while shift is still running
        $this->from(route('pos.home'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->otherKasir->id,
                'shift_id' => $shift->id,
                'photo' => UploadedFile::fake()->image('early-other.png'),
            ])
            ->assertSessionHasErrors('kasir_id');

        $shift->update(['status' => 'ditutup', 'closed_at' => now(), 'kas_fisik' => 200000]);

        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->otherKasir->id,
                'shift_id' => $shift->id,
                'photo' => UploadedFile::fake()->image('other-checkout.png'),
            ])
            ->assertRedirect(route('pos.tutup-shift'))
            ->assertSessionHas('success');

        $otherLog->refresh();
        $this->assertNotNull($otherLog->checked_out_at);
        Storage::disk('local')->assertExists($otherLog->checkout_photo_path);

        // Duplicate check-out on the same day is rejected.
        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->otherKasir->id,
                'shift_id' => $shift->id,
                'photo' => UploadedFile::fake()->image('duplicate-checkout.png'),
            ])
            ->assertSessionHasErrors('kasir_id');
    }

    public function test_pos_checkout_rejects_kasir_who_has_not_checked_in_or_belongs_to_another_outlet(): void
    {
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $this->kasir->id,
            'modal_awal' => 200000,
            'opened_at' => now()->subHours(4),
            'closed_at' => now(),
            'kas_fisik' => 200000,
            'status' => 'ditutup',
        ]);
        $otherOutlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Outlet Lain']);
        $outsideKasir = User::create(['name' => 'Kasir Luar', 'username' => 'kasir.luar', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $outsideKasir->id, 'outlet_id' => $otherOutlet->id, 'role' => 'kasir', 'is_active' => true]);
        AttendanceLog::create([
            'user_id' => $outsideKasir->id,
            'outlet_id' => $otherOutlet->id,
            'verified_at' => now()->subHours(2),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);

        // Not checked in yet at this outlet
        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->otherKasir->id,
                'shift_id' => $shift->id,
                'photo' => UploadedFile::fake()->image('no-checkin.png'),
            ])
            ->assertSessionHasErrors('kasir_id');

        // Checked in at another outlet
        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $outsideKasir->id,
                'shift_id' => $shift->id,
                'photo' => UploadedFile::fake()->image('other-outlet.png'),
            ])
            ->assertSessionHasErrors('kasir_id');
    }

    public function test_admin_can_record_update_and_filter_checkout_in_filament_absensi(): void
    {
        $checkedInAt = now()->subHours(6)->startOfMinute();
        $checkoutAt = now()->subMinutes(15)->startOfMinute();

        $pendingCheckout = AttendanceLog::create([
            'user_id' => $this->kasir->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => $checkedInAt,
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);

        $alreadyCheckedOut = AttendanceLog::create([
            'user_id' => $this->otherKasir->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => $checkedInAt,
            'checked_out_at' => $checkoutAt,
            'method' => 'photo',
            'verification_status' => 'sesuai',
        ]);

        $this->actingAs($this->admin);

        Livewire::test(ListAttendanceLogs::class)
            ->filterTable('checked_out', false)
            ->assertCanSeeTableRecords([$pendingCheckout])
            ->assertCanNotSeeTableRecords([$alreadyCheckedOut])
            ->filterTable('checked_out', true)
            ->assertCanSeeTableRecords([$alreadyCheckedOut])
            ->assertCanNotSeeTableRecords([$pendingCheckout])
            ->resetTableFilters()
            ->callTableAction('recordCheckout', $pendingCheckout, data: [
                'checked_out_at' => $checkedInAt->copy()->subHour()->format('Y-m-d H:i:s'),
            ])
            ->assertHasTableActionErrors(['checked_out_at']);

        $this->assertNull($pendingCheckout->fresh()->checked_out_at);

        Livewire::test(ListAttendanceLogs::class)
            ->callTableAction('recordCheckout', $pendingCheckout, data: [
                'checked_out_at' => $checkoutAt->format('Y-m-d H:i:s'),
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(
            $checkoutAt->format('Y-m-d H:i'),
            $pendingCheckout->fresh()->checked_out_at?->format('Y-m-d H:i')
        );
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'attendance.checkout_admin',
            'subject_id' => $pendingCheckout->id,
        ]);
    }
}
