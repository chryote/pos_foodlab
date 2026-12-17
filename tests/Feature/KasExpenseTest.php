<?php

namespace Tests\Feature;

use App\Http\Controllers\Pos\Concerns\ComputesShiftSummary;
use App\Models\ClosingStock;
use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Expense;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Pos\SpvPanelData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Konsep kas & pengeluaran (disetujui klien 2026-10-02):
 *   kasSistem = modal + tunai − pengeluaran; setoran = kas fisik − modal.
 * Batas pengeluaran: Rp100rb/transaksi, Rp300rb/shift (config/kas.php).
 */
class KasExpenseTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;
    private User $kasir;
    private Shift $shift;
    private string $token = 'tok-kas';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Storage::fake('public');
        Storage::fake('local');

        $company = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $company->id, 'name' => 'A']);
        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => $this->token, 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        $this->shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);

        $cat = ProductCategory::create(['name' => 'Kopi']);
        Product::create(['category_id' => $cat->id, 'name' => 'Kopi Hitam', 'price' => 8000, 'is_active' => true]);
    }

    private function spend(int $nominal, array $override = [])
    {
        return $this->actingAs($this->kasir)->post('/pos/dashboard/expenses?device_token='.$this->token, array_merge([
            'category' => 'gas',
            'nominal' => $nominal,
            'note' => 'Gas',
            'photo' => UploadedFile::fake()->image('nota.jpg'),
        ], $override));
    }

    private function sellCups(int $qty): void
    {
        $this->actingAs($this->kasir)->post('/pos/orders?device_token='.$this->token, [
            'items' => [['product_id' => Product::first()->id, 'qty' => $qty]],
            'payment_method' => 'tunai',
            'tunai_dibayar' => 8000 * $qty,
        ]);
    }

    private function summary(Shift $shift): array
    {
        return (new class {
            use ComputesShiftSummary;

            public function run(Shift $s): array
            {
                return $this->shiftSummary($s);
            }
        })->run($shift->fresh());
    }

    public function test_valid_expense_is_saved_with_category_and_receipt_photo(): void
    {
        $this->spend(25000)->assertSessionHasNoErrors();

        $expense = Expense::first();
        $this->assertSame('gas', $expense->category);
        $this->assertEquals(25000, $expense->nominal);
        Storage::disk('local')->assertExists($expense->photo_path);   // foto nota kini privat
    }

    public function test_category_and_receipt_photo_are_mandatory(): void
    {
        $this->spend(25000, ['category' => ''])->assertSessionHasErrors('category');
        $this->spend(25000, ['photo' => null])->assertSessionHasErrors('photo');
        $this->spend(25000, ['category' => 'bukan_kategori'])->assertSessionHasErrors('category');
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_single_expense_above_limit_is_rejected(): void
    {
        $this->spend(100001)->assertSessionHasErrors('nominal');
        $this->assertDatabaseCount('expenses', 0);

        $this->spend(100000)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('expenses', 1);
    }

    public function test_cumulative_expenses_above_shift_limit_are_rejected_with_remaining_amount(): void
    {
        $this->spend(100000)->assertSessionHasNoErrors();
        $this->spend(100000)->assertSessionHasNoErrors();
        $this->spend(90000)->assertSessionHasNoErrors();   // total 290.000

        $response = $this->spend(20000);                    // 310.000 > 300.000
        $response->assertSessionHasErrors('nominal');
        $this->assertStringContainsString('Rp10.000', session('errors')->first('nominal'));
        $this->assertDatabaseCount('expenses', 3);
    }

    public function test_kas_sistem_deducts_expenses_and_setoran_excludes_modal(): void
    {
        $this->sellCups(20);        // tunai 160.000
        $this->spend(20000);

        $s = $this->summary($this->shift);
        $this->assertEquals(160000, $s['tunaiSales']);
        $this->assertEquals(20000, $s['pengeluaran']);
        $this->assertEquals(240000, $s['kasSistem']);        // 100.000 + 160.000 − 20.000
        $this->assertEquals(140000, $s['setoranSistem']);    // 160.000 − 20.000
    }

    public function test_closing_shift_with_exact_cash_has_zero_selisih_and_correct_setoran(): void
    {
        $this->sellCups(20);
        $this->spend(20000);
        ClosingStock::create(['outlet_id' => $this->outlet->id, 'shift_id' => $this->shift->id, 'tanggal' => today(), 'has_kerugian' => false, 'created_at' => now()]);

        $this->actingAs($this->kasir)->post('/pos/tutup-shift?device_token='.$this->token, ['kas_fisik' => 240000])
            ->assertSessionHasNoErrors();

        $shift = $this->shift->fresh();
        $this->assertSame('ditutup', $shift->status);
        $this->assertEquals(0, $shift->selisih);   // dulu: −20.000 palsu karena pengeluaran tidak dihitung
        $this->assertEquals(140000, $this->summary($shift)['setoran']);
    }

    public function test_real_shortage_is_still_visible_after_expenses_are_accounted(): void
    {
        $this->sellCups(20);
        $this->spend(20000);
        ClosingStock::create(['outlet_id' => $this->outlet->id, 'shift_id' => $this->shift->id, 'tanggal' => today(), 'has_kerugian' => false, 'created_at' => now()]);

        $this->actingAs($this->kasir)->post('/pos/tutup-shift?device_token='.$this->token, ['kas_fisik' => 238000]);

        $this->assertEquals(-2000, $this->shift->fresh()->selisih);
    }

    public function test_spv_panel_lists_setoran_and_expenses_per_closed_shift(): void
    {
        $this->sellCups(20);
        $this->spend(20000);
        ClosingStock::create(['outlet_id' => $this->outlet->id, 'shift_id' => $this->shift->id, 'tanggal' => today(), 'has_kerugian' => false, 'created_at' => now()]);
        $this->actingAs($this->kasir)->post('/pos/tutup-shift?device_token='.$this->token, ['kas_fisik' => 240000]);

        $panel = app(SpvPanelData::class)->build($this->outlet);
        $row = $panel['closedShiftsAwaitingHandover']->first();

        $this->assertEquals(140000, $row['setoran']);
        $this->assertEquals(20000, $row['pengeluaran']);
        $this->assertCount(1, $row['expenses']);
        $this->assertSame('Gas / LPG', $row['expenses']->first()['category']);
    }
}
