<?php

namespace Tests\Feature;

use App\Filament\Pages\BahanMentah;
use App\Filament\Pages\LacakPo;
use App\Filament\Pages\LaporanPacking;
use App\Filament\Pages\LaporanPengiriman;
use App\Filament\Pages\LaporanProduksi;
use App\Filament\Pages\LaporanRegion;
use App\Filament\Pages\PantauScm;
use App\Filament\Pages\TelusurLot;
use App\Models\Company;
use App\Models\Outlet;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Fase 3E: menu Pantau SCM read-only untuk manajemen. */
class Fase3PantauScmTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $type): User
    {
        $c = Company::firstOrCreate(['code' => strtoupper($type)], ['name' => 'PT '.$type, 'type' => $type]);
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $c->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    public function test_management_roles_see_pantau_pages_and_others_do_not(): void
    {
        foreach (['admin_pusat', 'manajer_holding', 'owner'] as $role) {
            $this->actingAs($this->user($role, 'holding'));
            foreach ([PantauScm::class, LacakPo::class, LaporanProduksi::class, LaporanPacking::class, LaporanPengiriman::class, LaporanRegion::class, TelusurLot::class, BahanMentah::class] as $page) {
                $this->assertTrue($page::canAccess(), "$role $page");
                $this->assertFalse($page::shouldRegisterNavigation(), "$role hidden nav $page");
            }
        }

        foreach ([['spv_packing', 'packing'], ['spv_regional', 'penjualan']] as [$role, $type]) {
            $this->actingAs($this->user($role, $type));
            $this->assertFalse(PantauScm::canAccess());
            $this->assertFalse(LacakPo::canAccess());
        }

        $this->actingAs($this->user('spv_produksi', 'produksi'));
        $this->assertFalse(PantauScm::canAccess());
        $this->assertTrue(LaporanProduksi::canAccess());
        $this->assertTrue(LaporanProduksi::shouldRegisterNavigation());
        $this->assertTrue(TelusurLot::shouldRegisterNavigation());
    }

    public function test_summary_and_po_tracking_render_for_management(): void
    {
        $outlet = Outlet::create(['company_id' => Company::firstOrCreate(['code' => 'PENJUALAN'], ['name' => 'PT P', 'type' => 'penjualan'])->id, 'name' => 'Outlet Z']);
        PurchaseOrder::create(['outlet_id' => $outlet->id, 'po_no' => 'PO-TRACK-1', 'status' => 'menunggu_approval_spv', 'source' => 'manual']);
        $this->actingAs($this->user('owner', 'holding'));

        Livewire::test(PantauScm::class)->assertSee('Posisi pipeline sekarang')->assertSee('PO menunggu persetujuan SPV Regional')->assertSee('Mutu & susut');
        Livewire::test(LacakPo::class)->assertSee('PO-TRACK-1')->assertSee('PO diajukan')
            ->set('search', 'Outlet Z')->assertSee('PO-TRACK-1')
            ->set('search', 'tidak-ada')->assertSee('Tidak ada PO yang cocok');
    }
}
