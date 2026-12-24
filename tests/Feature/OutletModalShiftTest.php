<?php

namespace Tests\Feature;

use App\Filament\Resources\Outlets\Pages\CreateOutlet;
use App\Filament\Resources\Outlets\Pages\EditOutlet;
use App\Models\CashHandover;
use App\Models\ClosingStock;
use App\Models\Company;
use App\Models\Expense;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Pos\ShiftService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\TestCase;

class OutletModalShiftTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outlet;

    private User $kasirA;

    private User $kasirB;

    private User $spv;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru']);

        $this->kasirA = User::create(['name' => 'Kasir A', 'username' => 'kasira', 'password' => 'secret', 'is_active' => true]);
        $this->kasirB = User::create(['name' => 'Kasir B', 'username' => 'kasirb', 'password' => 'secret', 'is_active' => true]);
        $this->spv = User::create(['name' => 'SPV', 'username' => 'spv', 'password' => 'secret', 'is_active' => true]);
        $this->admin = User::create(['name' => 'Admin', 'username' => 'admin', 'password' => 'secret', 'is_active' => true]);

        UserOutletRole::create(['user_id' => $this->kasirA->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasirB->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->spv->id, 'outlet_id' => $this->outlet->id, 'role' => 'spv_regional', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $this->admin->id,
            'company_id' => $this->holding->id,
            'role' => 'admin_pusat',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function completeChecklistAs(User $kasir)
    {
        return $this->withSession([
            'pos_outlet_id' => $this->outlet->id,
            'pos_login.role' => 'kasir',
            'pos_login.kasir_id' => $kasir->id,
            'pos_login.credential_verified_at' => now()->toIso8601String(),
            'pos_login.pin_verified_at' => now()->toIso8601String(),
            'pos_login.face_verified_at' => now()->toIso8601String(),
        ])->post(route('pos.login.checklist'), [
            'items' => ShiftService::CHECKLIST_ITEMS,
        ]);
    }

    public function test_first_shift_prompts_for_modal_once_and_persists_it_on_the_outlet(): void
    {
        $this->assertNull($this->outlet->modal_awal);

        $this->completeChecklistAs($this->kasirA)->assertRedirect(route('pos.home'));
        $this->assertAuthenticatedAs($this->kasirA);
        $this->assertDatabaseCount('shifts', 0);

        $this->get(route('pos.home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('shift', null));

        $this->post(route('pos.shift.store'), ['modal_awal' => 300000])
            ->assertRedirect(route('pos.home'))
            ->assertSessionHas('success');

        $this->assertEquals(300000, (float) $this->outlet->fresh()->modal_awal);
        $shift = Shift::firstOrFail();
        $this->assertEquals(300000, (float) $shift->modal_awal);
        $this->assertSame('berjalan', $shift->status);
        $this->assertCount(4, $shift->checklists);
    }

    public function test_closing_shift_records_next_modal_updates_setoran_and_auto_opens_next_shift(): void
    {
        $this->outlet->update(['modal_awal' => 300000]);

        $this->completeChecklistAs($this->kasirA)->assertRedirect(route('pos.home'));

        $shift1 = Shift::where('outlet_id', $this->outlet->id)->where('kasir_id', $this->kasirA->id)->firstOrFail();
        $this->assertEquals(300000, (float) $shift1->modal_awal);
        $this->assertSame('berjalan', $shift1->status);

        Order::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift1->id,
            'kasir_id' => $this->kasirA->id,
            'invoice_no' => 'INV-MODAL-1',
            'queue_no' => 1,
            'total' => 200000,
            'payment_method' => 'tunai',
            'status' => 'diambil',
        ]);

        ClosingStock::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift1->id,
            'tanggal' => today(),
            'has_kerugian' => false,
            'created_at' => now(),
        ]);

        // Kas sistem = 300.000 + 200.000 = 500.000. Kas fisik = 500.000 (selisih 0).
        // Kasir meninggalkan 250.000 untuk shift berikutnya -> setoran = 500.000 - 250.000 = 250.000.
        $this->post(route('pos.tutup-shift.store'), [
            'kas_fisik' => 500000,
            'modal_berikutnya' => 250000,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $shift1->refresh();
        $this->assertSame('ditutup', $shift1->status);
        $this->assertEquals(0, (float) $shift1->selisih);
        $this->assertEquals(250000, (float) $shift1->modal_berikutnya);
        $this->assertEquals(250000, $shift1->setoranAmount());
        $this->assertEquals(250000, (float) $this->outlet->fresh()->modal_awal);

        $handover = CashHandover::firstOrFail();
        $this->assertEquals(250000, (float) $handover->expected_amount);
        $this->assertEquals(250000, (float) $handover->total_kas_fisik);
        $this->assertSame('disetor', $handover->status);

        $this->post(route('pos.logout'))->assertRedirect(route('pos.login'));

        // Kasir B login: shift langsung terbuka otomatis memakai modal_berikutnya (250.000).
        $this->completeChecklistAs($this->kasirB)->assertRedirect(route('pos.home'));
        $shift2 = Shift::where('outlet_id', $this->outlet->id)->where('kasir_id', $this->kasirB->id)->firstOrFail();
        $this->assertSame('berjalan', $shift2->status);
        $this->assertEquals(250000, (float) $shift2->modal_awal);

        $this->get(route('pos.home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('shift.id', $shift2->id)
                ->where('shift.modal_awal', 250000));
    }

    public function test_closing_shift_without_modal_berikutnya_defaults_to_current_shift_modal(): void
    {
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $this->kasirA->id,
            'modal_awal' => 150000,
            'opened_at' => now(),
            'status' => 'berjalan',
        ]);
        ClosingStock::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'tanggal' => today(),
            'has_kerugian' => false,
            'created_at' => now(),
        ]);

        $this->actingAs($this->kasirA)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->post(route('pos.tutup-shift.store'), ['kas_fisik' => 200000])
            ->assertSessionHasNoErrors();

        $shift->refresh();
        $this->assertEquals(150000, (float) $shift->modal_berikutnya);
        $this->assertEquals(50000, $shift->setoranAmount());
        $this->assertEquals(150000, (float) $this->outlet->fresh()->modal_awal);
    }

    public function test_closed_shift_receipt_summary_includes_cash_totals_and_coupon_menu_items(): void
    {
        $this->outlet->update(['modal_awal' => 100000]);
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $this->kasirA->id,
            'modal_awal' => 100000,
            'opened_at' => now()->subHours(8),
            'status' => 'berjalan',
        ]);
        $category = ProductCategory::create(['name' => 'Minuman']);
        $matchaOat = Product::create(['category_id' => $category->id, 'name' => 'Matcha Oat', 'price' => 25000]);
        $tehTarik = Product::create(['category_id' => $category->id, 'name' => 'Teh Tarik', 'price' => 21000]);

        $couponOrder = Order::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'kasir_id' => $this->kasirA->id,
            'invoice_no' => 'INV-CLOSE-COUPON',
            'queue_no' => 1,
            'total' => 71000,
            'payment_method' => 'kupon',
            'status' => 'diambil',
        ]);
        OrderItem::create(['order_id' => $couponOrder->id, 'product_id' => $matchaOat->id, 'qty' => 2, 'price' => 25000]);
        OrderItem::create(['order_id' => $couponOrder->id, 'product_id' => $tehTarik->id, 'qty' => 1, 'price' => 21000]);

        foreach ([
            ['invoice_no' => 'INV-CLOSE-CASH', 'queue_no' => 2, 'total' => 212000, 'payment_method' => 'tunai'],
            ['invoice_no' => 'INV-CLOSE-QRIS', 'queue_no' => 3, 'total' => 562000, 'payment_method' => 'qris'],
        ] as $orderData) {
            Order::create([
                'outlet_id' => $this->outlet->id,
                'shift_id' => $shift->id,
                'kasir_id' => $this->kasirA->id,
                'status' => 'diambil',
                ...$orderData,
            ]);
        }

        Expense::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'category' => 'operasional',
            'nominal' => 20000,
            'created_by' => $this->kasirA->id,
            'created_at' => now(),
        ]);
        ClosingStock::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'tanggal' => today(),
            'has_kerugian' => false,
            'created_at' => now(),
        ]);

        $this->actingAs($this->kasirA)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->post(route('pos.tutup-shift.store'), [
                'kas_fisik' => 854000,
                'modal_berikutnya' => 100000,
            ])
            ->assertSessionHasNoErrors();

        $this->get(route('pos.tutup-shift'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('cashierName', 'Kasir A')
                ->where('shift.status', 'ditutup')
                ->where('shift.modalAwal', 100000)
                ->where('shift.pengeluaran', 20000)
                ->where('shift.tunaiSales', 212000)
                ->where('shift.qrisSales', 562000)
                ->where('shift.kasSistem', 292000)
                ->where('shift.kasFisik', 854000)
                ->where('shift.kuponNominal', 71000)
                ->has('shift.kuponItems', 1)
                ->where('shift.kuponItems.0.name', 'Matcha Oat ×2, Teh Tarik ×1')
                ->where('shift.kuponItems.0.total', 71000)
                ->has('shift.kuponMenuItems', 2)
                ->where('shift.kuponMenuItems.0.name', '2 Matcha Oat')
                ->where('shift.kuponMenuItems.0.total', 50000)
                ->where('shift.kuponMenuItems.1.name', '1 Teh Tarik')
                ->where('shift.kuponMenuItems.1.total', 21000));
    }

    public function test_visiting_pos_home_auto_opens_shift_when_outlet_modal_is_already_recorded(): void
    {
        $this->outlet->update(['modal_awal' => 200000]);

        $this->actingAs($this->kasirA)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->get(route('pos.home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('shift.modal_awal', 200000));

        $this->assertDatabaseHas('shifts', [
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $this->kasirA->id,
            'modal_awal' => 200000,
            'status' => 'berjalan',
        ]);
    }

    public function test_admin_can_set_and_edit_outlet_modal_awal_in_filament(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(CreateOutlet::class)
            ->fillForm([
                'company_id' => $this->penjualan->id,
                'name' => 'Demangan',
                'address' => 'Jl. Gejayan',
                'modal_awal' => 350000,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = Outlet::where('name', 'Demangan')->firstOrFail();
        $this->assertEquals(350000, (float) $created->modal_awal);

        Livewire::test(EditOutlet::class, ['record' => $created->getRouteKey()])
            ->fillForm(['modal_awal' => 400000])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEquals(400000, (float) $created->fresh()->modal_awal);
    }

    public function test_mulai_shift_baru_returns_to_kasir_selection_screen_for_same_day_shift_change(): void
    {
        $this->outlet->update(['modal_awal' => 250000]);

        $this->actingAs($this->kasirA)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->post(route('pos.switch-kasir'))
            ->assertRedirect(route('pos.login'));

        $this->assertGuest();
        $this->assertSame($this->outlet->id, session('pos_outlet_id'));
        $this->assertSame('kasir', session('pos_login.role'));
        $this->assertNotNull(session('pos_login.credential_verified_at'));
        $this->assertNull(session('pos_login.kasir_id'));

        $this->withSession(session()->all())
            ->get(route('pos.login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('step', 'pin')
                ->where('outlet.id', $this->outlet->id)
                ->has('kasirs', 2));
    }
}
