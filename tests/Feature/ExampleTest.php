<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * Root sekarang halaman ringkasan ERP publik (masa review klien, lihat
     * ErpOverviewController) — bukan redirect ke pos.login lagi. Cuma cek
     * routing (bukan full request) karena test suite ini tidak punya DB
     * kerja: sqlite in-memory bawaan phpunit.xml gagal migrate (salah satu
     * migration pakai raw SQL MySQL-only, `MODIFY COLUMN`), dan mengarahkan
     * test ke MySQL dev sungguhan ditolak sengaja oleh classifier permission
     * sesi ini (mengubah config test DB dianggap aksi berisiko). Verifikasi
     * request penuh (`/` render 200 dengan semua link+kredensial benar)
     * sudah dilakukan manual lewat curl terhadap Apache dev sungguhan.
     */
    public function test_root_route_maps_to_erp_overview(): void
    {
        $this->assertSame('/', route('erp.overview', absolute: false));
    }
}
