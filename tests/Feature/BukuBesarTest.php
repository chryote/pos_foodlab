<?php

namespace Tests\Feature;

use App\Filament\Pages\BukuBesar;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeliveryInvoiceItem;
use App\Models\Ingredient;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Shift;
use App\Models\User;
use App\Services\Kas\ExpenseService;
use App\Services\Keu\LedgerPostingService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class BukuBesarTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Outlet $outlet;

    private User $cashier;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->company = Company::create(['name' => 'PT Ledger', 'code' => 'LEDGER', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->company->id, 'name' => 'Outlet Ledger']);
        $this->cashier = User::create(['name' => 'Kasir Ledger', 'username' => 'kasir-ledger', 'password' => 'secret', 'is_active' => true]);
        $category = ProductCategory::create(['name' => 'Menu Ledger']);
        $this->product = Product::create(['category_id' => $category->id, 'name' => 'Produk Ledger', 'price' => 10000, 'is_active' => true]);
    }

    public function test_manual_journal_is_balanced_idempotent_and_visible_in_the_ledger(): void
    {
        $service = app(LedgerPostingService::class);
        $arguments = [
            'companyId' => $this->company->id,
            'outletId' => $this->outlet->id,
            'date' => today()->toDateString(),
            'description' => 'Saldo kas awal',
            'sourceType' => 'opening_balance',
            'sourceId' => null,
            'sourceKey' => 'test:opening:1',
            'lines' => [
                ['account' => '1000', 'debit' => 100000, 'credit' => 0],
                ['account' => '3000', 'debit' => 0, 'credit' => 100000],
            ],
        ];

        $entry = $service->post(...$arguments);
        $duplicate = $service->post(...$arguments);

        $this->assertSame($entry->id, $duplicate->id);
        $this->assertSame(1, JournalEntry::count());
        $this->assertEquals(100000, $entry->lines->sum('debit'));
        $this->assertEquals(100000, $entry->lines->sum('credit'));

        $admin = User::create(['name' => 'Admin Ledger', 'username' => 'admin-ledger', 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $admin->id,
            'company_id' => $this->company->id,
            'role' => 'admin_pusat',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin);
        Livewire::test(BukuBesar::class)
            ->assertSuccessful()
            ->assertSee('Saldo kas awal')
            ->assertSee('Pendapatan Penjualan')
            ->assertSee('Kas Outlet');

        $otherCompany = Company::create(['name' => 'PT Ledger Lain', 'code' => 'LEDGER-OTHER', 'type' => 'penjualan']);
        $otherOutlet = Outlet::create(['company_id' => $otherCompany->id, 'name' => 'Outlet Ledger Lain']);
        $page = Livewire::test(BukuBesar::class)->set('companyId', $this->company->id)->instance();

        $this->assertSame(
            [$otherOutlet->id => $otherOutlet->name],
            $page->outletOptionsForCompany($otherCompany->id),
        );
    }

    public function test_unbalanced_journal_is_rejected_without_persisting_an_entry(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Total debit dan kredit jurnal harus sama.');

        app(LedgerPostingService::class)->post(
            companyId: $this->company->id,
            outletId: null,
            date: today()->toDateString(),
            description: 'Jurnal tidak seimbang',
            sourceType: 'test',
            sourceId: 1,
            sourceKey: 'test:unbalanced:1',
            lines: [
                ['account' => '1000', 'debit' => 100, 'credit' => 0],
                ['account' => '3000', 'debit' => 0, 'credit' => 99],
            ],
        );
    }

    public function test_order_sale_hpp_and_cancellation_are_posted_once_and_reversed(): void
    {
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $this->cashier->id,
            'modal_awal' => 10000,
            'opened_at' => now(),
            'status' => 'berjalan',
        ]);
        $order = Order::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'kasir_id' => $this->cashier->id,
            'invoice_no' => 'INV-LEDGER-1',
            'queue_no' => 1,
            'total' => 20000,
            'payment_method' => 'tunai',
            'status' => 'diproses',
            'created_at' => now(),
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $this->product->id,
            'qty' => 2,
            'price' => 10000,
            'hpp_per_unit' => 2500,
        ]);

        $service = app(LedgerPostingService::class);
        $sale = $service->postOrder($order);
        $this->assertSame($sale->id, $service->postOrder($order)->id);
        $this->assertEquals(25000, $sale->lines->sum('debit'));
        $this->assertEquals(25000, $sale->lines->sum('credit'));

        $order->update(['status' => 'dibatalkan']);
        $reversal = $service->reverseOrder($order->fresh());
        $duplicateReversal = $service->reverseOrder($order->fresh());

        $this->assertNotNull($reversal);
        $this->assertSame($reversal->id, $duplicateReversal?->id);
        $this->assertSame($sale->id, $reversal->reversal_of_id);
        $this->assertEquals(20000, $reversal->lines->sum('debit'));
        $this->assertEquals(20000, $reversal->lines->sum('credit'));
        $this->assertFalse($reversal->is_complete);
        $this->assertEquals(20000, $reversal->lines->firstWhere('account.code', '2200')->credit);
        $this->assertNull($reversal->lines->firstWhere('account.code', '5000'));
        $this->assertSame(2, JournalEntry::count());
    }

    public function test_cancellation_of_an_order_without_a_ledger_entry_creates_a_pending_event(): void
    {
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $this->cashier->id,
            'modal_awal' => 10000,
            'opened_at' => now(),
            'status' => 'berjalan',
        ]);
        $order = Order::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'kasir_id' => $this->cashier->id,
            'invoice_no' => 'INV-LEDGER-OLD',
            'queue_no' => 1,
            'total' => 20000,
            'payment_method' => 'tunai',
            'status' => 'dibatalkan',
            'created_at' => now()->subDay(),
        ]);

        $service = app(LedgerPostingService::class);
        $this->assertNull($service->reverseOrder($order));
        $this->assertNull($service->reverseOrder($order));

        $this->assertDatabaseHas('ledger_pending_events', [
            'source_key' => "order-cancel:{$order->id}",
            'source_type' => 'order_cancellation',
            'source_id' => $order->id,
            'company_id' => $this->company->id,
            'outlet_id' => $this->outlet->id,
        ]);
        $this->assertSame(1, DB::table('ledger_pending_events')->where('source_key', "order-cancel:{$order->id}")->count());
    }

    public function test_delivery_invoice_uses_the_company_type_mapped_to_production_role(): void
    {
        $productionCompany = Company::create(['name' => 'PT Bahan Ledger', 'code' => 'LEDGER-BHN', 'type' => 'Bahan']);
        $ingredient = Ingredient::create([
            'code' => 'LEDGER-INV-ING',
            'name' => 'Bahan Invoice Ledger',
            'category' => 'Bahan baku',
            'cost_group' => 'hpp',
            'unit' => 'unit',
            'cost_per_unit' => 50,
            'transfer_price' => 100,
            'is_active' => true,
        ]);
        $invoice = DeliveryInvoice::create([
            'outlet_id' => $this->outlet->id,
            'invoice_no' => 'SJ-LEDGER-1',
            'tanggal' => today(),
            'status' => 'disetujui',
            'approved_at' => now(),
        ]);
        DeliveryInvoiceItem::create([
            'delivery_invoice_id' => $invoice->id,
            'ingredient_id' => $ingredient->id,
            'qty_kirim' => 2,
            'qty_real' => 2,
            'unit_price' => 100,
        ]);

        $entries = app(LedgerPostingService::class)->postDeliveryInvoice($invoice);

        $this->assertCount(2, $entries);
        $this->assertSame($productionCompany->id, $entries[0]->company_id);
        $this->assertSame($this->company->id, $entries[1]->company_id);
    }

    public function test_bahan_purchase_posts_inventory_and_actual_cost_variance(): void
    {
        $ingredient = Ingredient::create([
            'code' => 'LEDGER-ING-1',
            'name' => 'Bahan Ledger',
            'category' => 'Bahan baku',
            'cost_group' => 'hpp',
            'unit' => 'unit',
            'cost_per_unit' => 80,
            'transfer_price' => 80,
            'is_active' => true,
            'outlet_purchasable' => true,
        ]);
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $this->cashier->id,
            'modal_awal' => 10000,
            'opened_at' => now(),
            'status' => 'berjalan',
        ]);

        $expense = app(ExpenseService::class)->recordPurchase(
            outlet: $this->outlet,
            user: $this->cashier,
            shift: $shift,
            nominal: 200,
            items: [['ingredient_id' => $ingredient->id, 'qty' => 2, 'unit_cost' => 100]],
            note: 'Beli bahan',
            photoPath: 'expense-note.jpg',
            goodsPhotoPath: 'expense-goods.jpg',
        );
        $entry = JournalEntry::where('source_key', "expense:{$expense->id}")->with('lines.account')->firstOrFail();

        $this->assertSame('belanja_bahan', $expense->category);
        $this->assertEquals(100, $expense->items->first()->unit_cost);
        $this->assertEquals(160, $entry->lines->firstWhere('account.code', '1100')->debit);
        $this->assertEquals(40, $entry->lines->firstWhere('account.code', '5400')->debit);
        $this->assertEquals(200, $entry->lines->firstWhere('account.code', '1000')->credit);
        $this->assertEquals($entry->lines->sum('debit'), $entry->lines->sum('credit'));
    }

    public function test_management_only_can_access_the_ledger_page(): void
    {
        $this->assertFalse(BukuBesar::canAccess());

        DB::table('user_company_roles')->insert([
            'user_id' => $this->cashier->id,
            'company_id' => $this->company->id,
            'role' => 'spv_regional',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->cashier);
        $this->assertFalse(BukuBesar::canAccess());

        $this->actingAs(User::create(['name' => 'Owner Ledger', 'username' => 'owner-ledger', 'password' => 'secret', 'is_active' => true]));
        $owner = User::where('username', 'owner-ledger')->firstOrFail();
        DB::table('user_company_roles')->insert([
            'user_id' => $owner->id,
            'company_id' => $this->company->id,
            'role' => 'owner',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assertTrue(BukuBesar::canAccess());
    }
}
