<?php

namespace Tests\Feature;

use App\Filament\Resources\WarehouseStocks\Pages\ListWarehouseStocks;
use App\Filament\Resources\WarehouseStocks\WarehouseStockResource;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\ProductionSetting;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Services\Dsh\ScmInsightsService;
use App\Services\Scm\WarehouseStockService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Koreksi stok gudang PT Produksi (2026-10-02). */
class WarehouseStockAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private Company $produksi;

    private Ingredient $ing;

    private User $spv;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->ing = Ingredient::create(['name' => 'Kopi', 'unit' => 'unit']);
        ProductionSetting::create(['ingredient_id' => $this->ing->id, 'target_daily_qty' => 100, 'min_stock_qty' => 500]);
        DB::table('warehouse_stocks')->insert(['company_id' => $this->produksi->id, 'ingredient_id' => $this->ing->id, 'current_stock' => 1000]);

        $this->spv = $this->makeUser('spv_produksi');
    }

    private function makeUser(string $role): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $this->produksi->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function stock(): float
    {
        return (float) WarehouseStock::where('ingredient_id', $this->ing->id)->value('current_stock');
    }

    public function test_adjusting_down_records_negative_movement_with_reason_and_user(): void
    {
        $m = app(WarehouseStockService::class)->adjust($this->ing, 940, 'rusak_susut', 'Kemasan sobek', $this->spv);

        $this->assertEquals(940, $this->stock());
        $this->assertSame('penyesuaian', $m->type);
        $this->assertEquals(-60, $m->qty);
        $this->assertSame($this->spv->id, $m->created_by);
        $this->assertSame('Barang rusak / susut: Kemasan sobek', $m->note);
    }

    public function test_adjusting_up_records_positive_movement(): void
    {
        $m = app(WarehouseStockService::class)->adjust($this->ing, 1250, 'stock_opname', null, $this->spv);

        $this->assertEquals(1250, $this->stock());
        $this->assertEquals(250, $m->qty);
        $this->assertSame('Stock opname (hasil hitung fisik)', $m->note);
    }

    public function test_no_change_negative_and_invalid_inputs_are_rejected_without_side_effects(): void
    {
        $svc = app(WarehouseStockService::class);

        foreach ([
            [1000, 'stock_opname', null, 'tidak ada yang perlu dikoreksi'],   // sama dengan stok sistem
            [-5, 'stock_opname', null, 'negatif'],
            [900, 'bukan_alasan', null, 'tidak valid'],
            [900, 'lainnya', '  ', 'wajib'],                                  // "Lainnya" tanpa keterangan
        ] as [$counted, $reason, $note, $expectedMessage]) {
            try {
                $svc->adjust($this->ing, $counted, $reason, $note, $this->spv);
                $this->fail("Seharusnya ditolak: $reason/$counted");
            } catch (RuntimeException $e) {
                $this->assertStringContainsStringIgnoringCase($expectedMessage, $e->getMessage());
            }
        }

        $this->assertEquals(1000, $this->stock());
        $this->assertDatabaseCount('warehouse_stock_movements', 0);
    }

    public function test_adjustment_to_zero_is_allowed_and_flips_status_to_kosong(): void
    {
        app(WarehouseStockService::class)->adjust($this->ing, 0, 'rusak_susut', null, $this->spv);

        $row = app(ScmInsightsService::class)->warehouseStock()[0];
        $this->assertSame('kosong', $row['status']);
    }

    public function test_only_spv_produksi_can_open_stok_gudang(): void
    {
        $this->actingAs($this->spv);
        $this->assertTrue(WarehouseStockResource::canViewAny());

        foreach (['admin_pusat', 'manajer_holding', 'owner', 'spv_packing', 'spv_pengiriman', 'spv_regional'] as $role) {
            $this->actingAs($this->makeUser($role));
            $this->assertFalse(WarehouseStockResource::canViewAny(), $role);
        }
    }

    public function test_filament_action_adjusts_stock_end_to_end(): void
    {
        $this->actingAs($this->spv);
        $record = WarehouseStockResource::getEloquentQuery()->first();

        Livewire::test(ListWarehouseStocks::class)
            ->callAction(TestAction::make('adjust')->table($record), data: [
                'counted' => 900,
                'reason' => 'stock_opname',
                'note' => null,
            ])
            ->assertHasNoFormErrors();

        $this->assertEquals(900, $this->stock());
        $this->assertDatabaseHas('warehouse_stock_movements', ['type' => 'penyesuaian', 'created_by' => $this->spv->id]);
    }

    public function test_filament_action_requires_note_when_reason_is_lainnya(): void
    {
        $this->actingAs($this->spv);
        $record = WarehouseStockResource::getEloquentQuery()->first();

        Livewire::test(ListWarehouseStocks::class)
            ->callAction(TestAction::make('adjust')->table($record), data: [
                'counted' => 900,
                'reason' => 'lainnya',
                'note' => '',
            ])
            ->assertHasFormErrors(['note' => 'required']);

        $this->assertEquals(1000, $this->stock());
    }
}
