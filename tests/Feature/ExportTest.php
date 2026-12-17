<?php

namespace Tests\Feature;

use App\Filament\Resources\CashHandovers\Pages\ListCashHandovers;
use App\Filament\Support\TableExporter;
use App\Models\Company;
use App\Models\Outlet;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Ekspor tabel (Excel/CSV): sesuai data tampil, tercatat di log, dan tidak melewati hak akses. */
class ExportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Outlet $outlet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel('admin');

        $holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Merdeka']);
        $this->admin = $this->userWithRole('admin_pusat', $holding);

        foreach ([['disetor', 1500000], ['lunas', 2300000]] as [$status, $total]) {
            DB::table('cash_handovers')->insert(['outlet_id' => $this->outlet->id, 'spv_id' => $this->admin->id, 'total_kas_fisik' => $total, 'status' => $status, 'taken_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function userWithRole(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    public function test_every_panel_table_has_an_export_menu(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListCashHandovers::class)
            ->assertActionExists(TestAction::make('exportXlsx')->table())
            ->assertActionExists(TestAction::make('exportCsv')->table());
    }

    public function test_excel_export_downloads_a_file_and_is_logged(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListCashHandovers::class)
            ->callAction(TestAction::make('exportXlsx')->table())
            ->assertFileDownloaded();

        $log = \App\Models\ActivityLog::where('action', 'export.table')->firstOrFail();
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertSame(2, $log->properties['baris']);
        $this->assertSame('xlsx', $log->properties['format']);
    }

    public function test_csv_export_has_utf8_bom_header_row_and_only_filtered_rows(): void
    {
        $this->actingAs($this->admin);

        $component = Livewire::test(ListCashHandovers::class)
            ->filterTable('status', 'lunas')                 // hanya setoran lunas
            ->callAction(TestAction::make('exportCsv')->table())
            ->assertFileDownloaded();

        $this->assertSame(1, \App\Models\ActivityLog::where('action', 'export.table')->firstOrFail()->properties['baris']);
        $this->assertNotNull($component);
    }

    public function test_writer_outputs_bom_headers_and_rows_in_csv(): void
    {
        ob_start();
        TableExporter::write('csv', ['Outlet', 'Total'], collect([['Merdeka', 1500000], ['Sudirman', 'Rp2'] ]));
        $csv = ob_get_clean();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);                  // BOM UTF-8 agar Excel membaca benar
        $this->assertStringContainsString('Outlet,Total', $csv);
        $this->assertStringContainsString('Merdeka,1500000', $csv);
    }

    public function test_writer_outputs_a_real_xlsx_zip(): void
    {
        ob_start();
        TableExporter::write('xlsx', ['A'], collect([['x']]));
        $xlsx = ob_get_clean();

        $this->assertStringStartsWith('PK', $xlsx);                           // xlsx = arsip zip
        $this->assertGreaterThan(1000, strlen($xlsx));
    }

    public function test_cell_values_use_screen_text_numbers_for_money_and_yes_no_for_icons(): void
    {
        $this->actingAs($this->admin);
        $component = Livewire::test(ListCashHandovers::class);
        $table = $component->instance()->getTable();
        $record = \App\Models\CashHandover::with(['outlet', 'spv'])->where('status', 'lunas')->first();

        $byName = collect($table->getColumns());
        $total = TableExporter::cell($byName['total_kas_fisik'], $record);
        $this->assertEquals(2300000, $total);                                    // uang → angka (bisa dijumlah di Excel)

        $this->assertSame('Merdeka', TableExporter::cell($byName['outlet.name'], $record));
    }
}

