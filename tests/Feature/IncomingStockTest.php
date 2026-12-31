<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\OutletStockLot;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Dsh\ConsolidatedStockService;
use App\Services\Stk\InventoryLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IncomingStockTest extends TestCase
{
    use RefreshDatabase;

    private Company $penjualan;

    private Outlet $outlet;

    private User $kasir;

    private Ingredient $milk;

    private Ingredient $syrup;

    private Ingredient $cup;

    private string $token = 'tok-masuk';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Condongcatur']);
        $this->kasir = User::create(['name' => 'Azar', 'username' => 'kasir_azar', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => $this->token, 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        $this->milk = Ingredient::create([
            'code' => 'RM-DAI-001',
            'name' => 'Susu UHT',
            'category' => 'Bahan baku',
            'unit' => 'unit',
            'track_expiry' => true,
            'shelf_life_days' => 14,
            'is_active' => true,
        ]);

        $this->syrup = Ingredient::create([
            'code' => 'RM-SYR-001',
            'name' => 'Sirup Hazelnut',
            'category' => 'Bahan baku',
            'unit' => 'unit',
            'track_expiry' => true,
            'shelf_life_days' => null,
            'is_active' => true,
        ]);

        $this->cup = Ingredient::create([
            'code' => 'PK-CUP-016',
            'name' => 'Cup 16 oz',
            'category' => 'Kemasan',
            'unit' => 'unit',
            'track_expiry' => false,
            'is_active' => true,
        ]);
    }

    private function url(string $path): string
    {
        return $path.'?device_token='.$this->token;
    }

    public function test_pos_incoming_stock_page_requires_kasir_and_renders_active_ingredients(): void
    {
        $this->get($this->url('/pos/stok-masuk'))->assertRedirect('/pos/login');

        Ingredient::create([
            'code' => 'RM-OLD-001',
            'name' => 'Bahan Nonaktif',
            'category' => 'Bahan baku',
            'unit' => 'unit',
            'is_active' => false,
        ]);

        IngredientStock::create([
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $this->cup->id,
            'current_stock' => 25,
        ]);

        $response = $this->actingAs($this->kasir)->get($this->url('/pos/stok-masuk'));
        $response->assertOk();

        $page = $response->viewData('page');
        $this->assertSame('Pos/StokMasuk', $page['component']);
        $this->assertSame('Condongcatur', $page['props']['outlet']['name']);

        $ingredients = collect($page['props']['ingredients'])->keyBy('name');
        $this->assertArrayHasKey('Susu UHT', $ingredients->all());
        $this->assertArrayHasKey('Cup 16 oz', $ingredients->all());
        $this->assertArrayNotHasKey('Bahan Nonaktif', $ingredients->all());
        $this->assertEquals(25, $ingredients['Cup 16 oz']['currentStock']);
        $this->assertEquals(0, $ingredients['Susu UHT']['currentStock']);
    }

    public function test_incoming_stock_history_includes_admin_adds_but_excludes_admin_adjustments_and_other_outlets(): void
    {
        $otherOutlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Seturan']);

        $adminIncoming = StockMovement::create([
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $this->milk->id,
            'type' => 'masuk_manual',
            'qty' => 12,
            'unit_cost' => 20,
            'total_cost' => 240,
            'ref_type' => 'admin_adjustment',
            'ref_id' => $this->kasir->id,
            'note' => 'Tambahan stok admin',
            'created_at' => now()->subMinutes(3),
        ]);
        $posIncoming = StockMovement::create([
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $this->cup->id,
            'type' => 'masuk_manual',
            'qty' => 100,
            'unit_cost' => 25,
            'total_cost' => 2500,
            'ref_type' => 'pos_incoming',
            'ref_id' => $this->kasir->id,
            'note' => 'Stok masuk POS',
            'created_at' => now()->subMinutes(2),
        ]);
        StockMovement::create([
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $this->milk->id,
            'type' => 'penyesuaian_admin',
            'qty' => 5,
            'ref_type' => 'admin_adjustment',
            'ref_id' => $this->kasir->id,
            'note' => 'Koreksi opname',
            'created_at' => now()->subMinute(),
        ]);
        StockMovement::create([
            'outlet_id' => $otherOutlet->id,
            'ingredient_id' => $this->milk->id,
            'type' => 'masuk_manual',
            'qty' => 30,
            'ref_type' => 'admin_adjustment',
            'ref_id' => $this->kasir->id,
            'note' => 'Input outlet lain',
            'created_at' => now(),
        ]);

        $response = $this->actingAs($this->kasir)->get($this->url('/pos/stok-masuk'));
        $response->assertOk();

        $entries = $response->viewData('page')['props']['recentEntries'];
        $this->assertSame([$posIncoming->id, $adminIncoming->id], array_column($entries, 'id'));
        $this->assertSame('Susu UHT', $entries[1]['ingredientName']);
        $this->assertSame('Tambahan stok admin', $entries[1]['note']);
        $this->assertEquals(240, $entries[1]['totalPrice']);
    }

    public function test_cashier_can_record_incoming_stock_and_immediately_increase_outlet_stock(): void
    {
        IngredientStock::create([
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $this->cup->id,
            'current_stock' => 10,
        ]);

        $expiry = now()->addDays(20)->toDateString();

        $response = $this->actingAs($this->kasir)->post($this->url('/pos/stok-masuk'), [
            'note' => 'Kiriman pagi dari gudang',
            'items' => [
                [
                    'ingredient_id' => $this->milk->id,
                    'qty' => 2000,
                    'total_price' => 40000,
                    'expiry_date' => $expiry,
                    'lot_no' => 'LOT-SUSU-01',
                ],
                [
                    'ingredient_id' => $this->cup->id,
                    'qty' => 100,
                    'total_price' => 2500,
                ],
            ],
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('success');

        $this->assertEquals(2000.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->milk->id)->value('current_stock'));
        $this->assertEquals(110.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->cup->id)->value('current_stock'));

        $lot = OutletStockLot::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->milk->id)->first();
        $this->assertNotNull($lot);
        $this->assertSame('LOT-SUSU-01', $lot->lot_no);
        $this->assertSame('stok_masuk', $lot->source);
        $this->assertSame($expiry, $lot->expiry_date->toDateString());
        $this->assertEquals(2000.0, (float) $lot->qty_remaining);

        $this->assertSame(0, OutletStockLot::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->cup->id)->count());

        $this->assertDatabaseHas('stock_movements', [
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $this->milk->id,
            'type' => 'masuk_manual',
            'qty' => 2000,
            'unit_cost' => 20,
            'total_cost' => 40000,
            'ref_type' => 'pos_incoming',
            'ref_id' => $this->kasir->id,
            'note' => 'Kiriman pagi dari gudang',
        ]);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'outlet.incoming_stock',
            'user_id' => $this->kasir->id,
        ]);

        $svc = app(ConsolidatedStockService::class);
        $movements = $svc->outletMovements(['outlet_id' => $this->outlet->id]);
        $this->assertSame('Stok Masuk · Kasir: Azar', $movements->first()['reference']);
        $this->assertEquals(20, (float) StockMovement::where('ref_type', 'pos_incoming')
            ->where('ingredient_id', $this->milk->id)->value('unit_cost'));
        $this->assertEquals(2500, (float) StockMovement::where('ref_type', 'pos_incoming')
            ->where('ingredient_id', $this->cup->id)->value('total_cost'));
        $ledgerRow = app(InventoryLedgerService::class)->rows([
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $this->milk->id,
        ])->first();
        $this->assertEquals(20, $ledgerRow['incoming_price']);
        $this->assertEquals(40000, $ledgerRow['incoming_total']);

        $lots = $svc->outletLots(['outlet_id' => $this->outlet->id]);
        $this->assertSame('Stok Masuk POS', $lots->first()['source']);
    }

    public function test_incoming_stock_validates_expiry_duplicates_and_positive_qty(): void
    {
        $this->actingAs($this->kasir)->post($this->url('/pos/stok-masuk'), [
            'items' => [
                ['ingredient_id' => $this->cup->id, 'qty' => 10],
            ],
        ])->assertSessionHasErrors('items.0.total_price');

        // Past expiry_date is rejected
        $this->actingAs($this->kasir)->post($this->url('/pos/stok-masuk'), [
            'items' => [
                ['ingredient_id' => $this->milk->id, 'qty' => 500, 'total_price' => 10000, 'expiry_date' => now()->subDay()->toDateString()],
            ],
        ])->assertSessionHasErrors('items');

        // Duplicate ingredient is rejected
        $this->actingAs($this->kasir)->post($this->url('/pos/stok-masuk'), [
            'items' => [
                ['ingredient_id' => $this->cup->id, 'qty' => 10, 'total_price' => 100],
                ['ingredient_id' => $this->cup->id, 'qty' => 20, 'total_price' => 200],
            ],
        ])->assertSessionHasErrors('items');

        // Zero qty is rejected
        $this->actingAs($this->kasir)->post($this->url('/pos/stok-masuk'), [
            'items' => [
                ['ingredient_id' => $this->cup->id, 'qty' => 0, 'total_price' => 0],
            ],
        ])->assertSessionHasErrors('items.0.qty');

        $this->assertSame(0, StockMovement::count());

        // Tracked item WITH shelf_life_days uses default expiry when expiry_date is omitted
        $this->actingAs($this->kasir)->post($this->url('/pos/stok-masuk'), [
            'items' => [
                ['ingredient_id' => $this->milk->id, 'qty' => 1000, 'total_price' => 30000],
            ],
        ])->assertSessionHasNoErrors();

        $lot = OutletStockLot::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->milk->id)->first();
        $this->assertNotNull($lot);
        $this->assertSame(now()->addDays(14)->toDateString(), $lot->expiry_date->toDateString());
    }

    public function test_tracked_item_without_shelf_life_can_be_received_without_expiry_date(): void
    {
        $this->actingAs($this->kasir)->post($this->url('/pos/stok-masuk'), [
            'items' => [
                ['ingredient_id' => $this->syrup->id, 'qty' => 500, 'total_price' => 10000],
            ],
        ])->assertSessionHasNoErrors();

        $lot = OutletStockLot::where('outlet_id', $this->outlet->id)
            ->where('ingredient_id', $this->syrup->id)
            ->firstOrFail();

        $this->assertNull($lot->expiry_date);
    }
}
