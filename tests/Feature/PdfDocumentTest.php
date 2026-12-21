<?php

namespace Tests\Feature;

use App\Filament\Pages\LaporanKeuangan;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\Payslip;
use App\Models\User;
use App\Services\Pdf\DocumentPdf;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/** Dokumen PDF (slip gaji, invoice pengiriman, laporan keuangan) dan ekspor laporan keuangan. */
class PdfDocumentTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel('admin');

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->admin = User::create(['name' => 'Admin Pusat', 'username' => 'admin', 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $this->admin->id, 'company_id' => $this->holding->id, 'role' => 'admin_pusat', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->admin);
    }

    /** Isi respons unduhan sebagai string. */
    private function body(StreamedResponse $response): string
    {
        ob_start();
        $response->sendContent();

        return ob_get_clean();
    }

    public function test_payslip_pdf_is_a_valid_pdf_named_after_employee_and_period_and_is_logged(): void
    {
        $user = User::create(['name' => 'Siti Aminah', 'username' => 'siti', 'password' => 'secret']);
        $employeeId = DB::table('employees')->insertGetId(['user_id' => $user->id, 'company_id' => $this->penjualan->id, 'employment_type' => 'tetap', 'base_salary' => 3500000, 'joined_at' => '2026-01-05', 'status' => 'aktif', 'created_at' => now(), 'updated_at' => now()]);
        $periodId = DB::table('payroll_periods')->insertGetId(['company_id' => $this->penjualan->id, 'period_month' => '2026-08-01', 'status' => 'final', 'created_at' => now(), 'updated_at' => now()]);
        $slipId = DB::table('payslips')->insertGetId(['payroll_period_id' => $periodId, 'employee_id' => $employeeId, 'total_shift_hadir' => 24, 'gaji_pokok' => 3500000, 'total_gaji' => 3500000, 'created_at' => now(), 'updated_at' => now()]);

        $response = app(DocumentPdf::class)->payslip(Payslip::find($slipId));
        $body = $this->body($response);

        $this->assertStringStartsWith('%PDF', $body);
        $this->assertStringContainsString('slip-gaji-siti-aminah-2026-08.pdf', $response->headers->get('Content-Disposition'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'export.pdf', 'user_id' => $this->admin->id]);
    }

    public function test_delivery_invoice_pdf_renders_with_items(): void
    {
        $outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Merdeka']);
        $ing = Ingredient::create(['name' => 'Kopi Bubuk', 'unit' => 'unit']);
        $invoice = DeliveryInvoice::create(['outlet_id' => $outlet->id, 'invoice_no' => 'SJ-0001', 'tanggal' => today(), 'status' => 'menunggu_approval']);
        DB::table('delivery_invoice_items')->insert(['delivery_invoice_id' => $invoice->id, 'ingredient_id' => $ing->id, 'qty_kirim' => 1000, 'qty_real' => 980]);

        $response = app(DocumentPdf::class)->deliveryInvoice($invoice);

        $this->assertStringStartsWith('%PDF', $this->body($response));
        $this->assertStringContainsString('invoice-pengiriman-sj-0001.pdf', $response->headers->get('Content-Disposition'));
    }

    public function test_financial_report_pdf_renders_for_a_period(): void
    {
        $response = app(DocumentPdf::class)->financialReport('2026-08');

        $this->assertStringStartsWith('%PDF', $this->body($response));
        $this->assertStringContainsString('laporan-keuangan-2026-08.pdf', $response->headers->get('Content-Disposition'));
    }

    public function test_financial_report_page_offers_pdf_and_excel_downloads(): void
    {
        Livewire::test(LaporanKeuangan::class)
            ->callAction(TestAction::make('unduhPdf'))
            ->assertFileDownloaded();

        Livewire::test(LaporanKeuangan::class)
            ->callAction(TestAction::make('unduhExcel'))
            ->assertFileDownloaded();

        $this->assertDatabaseHas('activity_logs', ['action' => 'export.pdf']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'export.table']);
    }
}
