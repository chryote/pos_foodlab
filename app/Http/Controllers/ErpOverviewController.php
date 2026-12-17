<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Outlet;
use App\Models\User;
use App\Services\Pos\DailyCredentialGenerator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Halaman ringkasan ERP di `/` — PUBLIK, cuma untuk pengunjung yang BELUM
 * login (masa review klien): semua role + kredensial demo + link login
 * (device token disertakan).
 *
 * Sempat ada mode "launcher" (kartu per-modul untuk admin_pusat/manajer_
 * holding/owner setelah login) — DIHAPUS (2026-09-23) atas masukan user:
 * begitu masuk Filament, sidebar-nya sendiri SUDAH menampilkan semua modul
 * yang bisa diakses role itu, jadi kartu di sini cuma navigasi ganda untuk
 * hal yang sama persis. Sekarang login Filament langsung ke `/admin`
 * (lihat Staff\AuthController::redirectAfterLogin()), dan kalau user yang
 * sudah login tetap membuka `/` secara manual, di-redirect ke `/admin` di
 * bawah — TIDAK PERNAH lagi menampilkan kartu ke user yang sudah login.
 */
class ErpOverviewController extends Controller
{
    protected const DEMO_PASSWORD = 'Demo@2026';

    /** Bullet fitur per modul, ditampilkan di kartu masing-masing role. */
    protected const MODULE_FEATURES = [
        'spv_regional' => ['Konfirmasi setoran kas outlet', 'Approve/reject pembatalan pesanan', 'Approve order bahan & retur lintas-outlet di region (panel Filament)'],
        'spv_produksi' => ['Approval pipeline produksi antar PT', 'Pantau status pesanan masuk'],
        'spv_packing' => ['Approval pipeline packing & QC', 'Pantau status pesanan masuk'],
        'spv_pengiriman' => ['Approval pipeline pengiriman', 'Pantau status pesanan masuk'],
        'kasir' => ['Transaksi harian & pembayaran tunai', 'Cetak struk & panggil antrian', 'Verifikasi wajah saat login'],
    ];

    public function index(DailyCredentialGenerator $generator)
    {
        $user = Auth::user();

        if ($user && $this->isFilamentRole($user)) {
            return redirect()->route('filament.admin.pages.dashboard');
        }

        $outlet = Outlet::firstOrFail();
        $outletToken = $this->tokenForOutlet($outlet->id);
        $holdingToken = $this->tokenForCompany('PT Holding');

        // Urutan tampilan: bagian "Holding" (Manajer Holding / Owner, lalu Admin Pusat), bagian "Perusahaan Afiliasi" (SPV Produksi,
        // Packing, Pengiriman), lalu satu bagian per wilayah (SPV Regional + kasir tiap outlet wilayah itu).
        $central = collect($this->reviewModules($holdingToken));
        $holding = collect(['Manajer Holding / Owner', 'Admin Pusat'])->map(fn ($title) => $central->firstWhere('title', $title))->filter()->values()->all();
        $affiliates = $central->reject(fn ($m) => in_array($m['title'], ['Manajer Holding / Owner', 'Admin Pusat'], true))->values()->all();

        // `tone` = warna penanda bagian (dipakai CSS halaman); `chip` = label kebijakan wajah pada bagian wilayah.
        $sections = [
            ['title' => 'Holding', 'subtitle' => 'Laporan konsolidasi, keuangan, dan data pegawai seluruh PT.', 'tone' => 'steel', 'chip' => null, 'modules' => $holding],
            ['title' => 'Perusahaan Afiliasi', 'subtitle' => 'PT yang mengerjakan rantai pasok: produksi, packing, dan pengiriman.', 'tone' => 'slate', 'chip' => null, 'modules' => $affiliates],
        ];

        $demoFaceFree = config('review.demo_face_bypass') && ! app()->isProduction();

        foreach (config('demo_outlets.regions') as $region => $rc) {
            // Wilayah tanpa wajah hanya tampil selama masa review (bypass menyala, bukan production).
            if (! $rc['face'] && ! $demoFaceFree) {
                continue;
            }

            $names = collect(config('demo_outlets.outlets'))->where('region', $region)->pluck('name');
            $outlets = Outlet::whereIn('name', $names)->where('is_active', true)->orderBy('id')->get();

            if ($outlets->isEmpty()) {
                continue;
            }

            $modules = [$this->spvRegionalCard($rc, $outlets)];

            foreach ($outlets as $o) {
                $modules[] = $this->kasirCard($o, $generator, $this->tokenForOutlet($o->id), true, ! $rc['face']);
            }

            $sections[] = [
                'title' => $rc['title'], 'subtitle' => $rc['subtitle'], 'modules' => $modules, 'faceFree' => ! $rc['face'],
                'tone' => $rc['face'] ? 'green' : 'amber',
                'chip' => $rc['face'] ? 'Verifikasi wajah' : 'Mode demo, tanpa wajah',
            ];
        }

        // Ringkasan di header: jumlah akun peran, outlet (kartu kasir), dan wilayah.
        $modulesAll = collect($sections)->flatMap(fn ($s) => $s['modules']);
        $stats = [
            'akun' => $modulesAll->count(),
            'outlet' => $modulesAll->filter(fn ($m) => str_starts_with($m['title'], 'Kasir POS'))->count(),
            'wilayah' => collect($sections)->filter(fn ($s) => isset($s['faceFree']))->count(),
        ];

        return view('erp-overview', ['sections' => $sections, 'stats' => $stats]);
    }

    /**
     * Disinkronkan dengan whitelist `User::canAccessPanel()` (2026-09-23,
     * sore) — sempat tertinggal cuma 3 role lama sejak migrasi SCM pagi
     * tadi menambahkan spv_produksi/packing/pengiriman, jadi user role
     * SCM yang sudah login lalu buka `/` manual masih sempat lihat kartu
     * lagi alih-alih langsung diarahkan ke `/admin`. Bukan bug fatal
     * (klik kartunya sendiri tetap otomatis redirect karena sudah
     * ter-autentikasi), tapi tidak konsisten — diperbaiki sekalian.
     */
    protected function isFilamentRole(User $user): bool
    {
        return $user->companyRoles()
            ->whereIn('role', ['admin_pusat', 'manajer_holding', 'owner', 'spv_produksi', 'spv_packing', 'spv_pengiriman', 'spv_regional'])
            ->where('is_active', true)
            ->exists();
    }

    protected function reviewModules(?string $holdingToken): array
    {
        return [
            [
                'title' => 'Admin Pusat',
                'features' => ['Kelola Pegawai & Penggajian', 'Approve Kas & Invoice Pengiriman', 'Laporan Keuangan konsolidasi semua PT', 'Dashboard analitik real-time'],
                'url' => route('staff.login', ['device_token' => $holdingToken]),
                'username' => 'admin',
                'password' => self::DEMO_PASSWORD,
                'icon' => 'squares-2x2',
                'accent' => 'primary',
            ],
            [
                'title' => 'Manajer Holding / Owner',
                'features' => ['Ringkasan keuangan konsolidasi & per PT', 'Dashboard penjualan & KPI real-time', 'Akses read-only, tidak bisa ubah data'],
                'url' => route('staff.login', ['device_token' => $holdingToken]),
                'username' => 'manajerholding',
                'password' => self::DEMO_PASSWORD,
                'icon' => 'eye',
                'accent' => 'primary',
            ],
            [
                'title' => 'SPV Produksi',
                'features' => self::MODULE_FEATURES['spv_produksi'],
                'url' => route('staff.login', ['device_token' => $this->tokenForCompany('PT Produksi')]),
                'username' => 'spvproduksi',
                'password' => self::DEMO_PASSWORD,
                'icon' => 'building-office-2',
                'accent' => 'neutral',
            ],
            [
                'title' => 'SPV Packing',
                'features' => self::MODULE_FEATURES['spv_packing'],
                'url' => route('staff.login', ['device_token' => $this->tokenForCompany('PT Packing')]),
                'username' => 'spvpacking',
                'password' => self::DEMO_PASSWORD,
                'icon' => 'archive-box',
                'accent' => 'neutral',
            ],
            [
                'title' => 'SPV Pengiriman',
                'features' => self::MODULE_FEATURES['spv_pengiriman'],
                'url' => route('staff.login', ['device_token' => $this->tokenForCompany('PT Pengiriman')]),
                'username' => 'spvpengiriman',
                'password' => self::DEMO_PASSWORD,
                'icon' => 'truck',
                'accent' => 'neutral',
            ],
        ];
    }

    /** Kartu SPV Regional satu wilayah (akun, outlet yang dicakup, tautan masuk kasir & panel). */
    protected function spvRegionalCard(array $region, $outlets): array
    {
        return [
            'title' => 'SPV Regional',
            'badge' => $region['face'] ? null : 'Mode demo — tanpa verifikasi wajah',
            'note' => 'Mencakup: '.$outlets->pluck('name')->implode(', ').'.',
            'features' => self::MODULE_FEATURES['spv_regional'],
            'url' => route('pos.login', ['device_token' => $this->tokenForOutlet($outlets->first()->id)]),
            'primaryLabel' => 'Masuk Aplikasi Kasir (ambil kas)',
            'secondaryUrl' => route('staff.login', ['device_token' => $this->tokenForCompany('PT Penjualan')]),
            'secondaryLabel' => 'Masuk Panel Approval',
            'username' => $region['spv'],
            'password' => self::DEMO_PASSWORD,
            'icon' => 'building-storefront',
            'accent' => 'neutral',
        ];
    }

    protected function tokenForCompany(string $name): ?string
    {
        $companyId = Company::where('name', $name)->value('id');

        return $companyId
            ? DeviceProvisioning::where('company_id', $companyId)->where('status', 'aktif')->value('device_token')
            : null;
    }

    protected function tokenForOutlet(int $outletId): ?string
    {
        return DeviceProvisioning::where('outlet_id', $outletId)->where('status', 'aktif')->value('device_token');
    }

    /**
     * Kredensial harian Kasir POS tersimpan ter-hash (`DailyCredential::
     * password_hash`), jadi TIDAK bisa sekadar di-query dari DB seperti
     * kredensial statis lainnya — plaintext-nya cuma ada sesaat di-generate.
     * Di-generate ulang & di-cache sekali per hari (bukan tiap halaman ini
     * dibuka) supaya tidak berubah-ubah setiap kali klien refresh halaman.
     *
     * Kartu ini digabung ke array $modules yang sama seperti kartu lain
     * (2026-09-23, sebelumnya sempat dipisah jadi strip sendiri).
     *
     * Link "Daftar Wajah" publik DIHAPUS dari sini (2026-09-23) —
     * `FaceEnrollmentController` sekarang digembok ke admin_pusat, dijangkau
     * lewat row action Filament di Manajemen Pegawai, bukan link bebas lagi.
     * Badge "Verifikasi wajah sungguhan" + teks instruksi enrollment juga
     * dihapus dari kartu ini atas permintaan user (2026-09-23) — cukup
     * ditampilkan sebagai kartu biasa seperti yang lain.
     */
    protected function kasirCard(Outlet $outlet, DailyCredentialGenerator $generator, ?string $outletToken, bool $withOutletName = false, bool $faceFree = false): array
    {
        $cacheKey = "erp-overview.kasir-credential.{$outlet->id}.".now()->toDateString();
        $cached = Cache::get($cacheKey);

        // Kredensial harian dirotasi setiap `pos:generate-daily-credential` / generate ulang: salinan di cache bisa jadi basi
        // dan klien melihat password yang sudah tidak berlaku. Bandingkan waktu pembuatannya dengan baris di basis data.
        if ($cached && isset($cached['generated_at'])) {
            $current = \App\Models\DailyCredential::where('outlet_id', $outlet->id)->where('valid_date', now()->toDateString())->value('generated_at');

            if (! $current || \Illuminate\Support\Carbon::parse($current)->toIso8601String() !== $cached['generated_at']) {
                $cached = null;
            }
        }

        if (! $cached) {
            ['credential' => $credential, 'password' => $password] = $generator->generateFor($outlet);
            $cached = ['username' => $credential->username, 'password' => $password, 'generated_at' => $credential->generated_at->toIso8601String()];
            Cache::put($cacheKey, $cached, now()->endOfDay());
        }

        return [
            'title' => $withOutletName ? 'Kasir POS — '.$outlet->name : 'Kasir POS',
            'features' => $faceFree
                ? ['Transaksi harian & pembayaran tunai', 'Cetak struk & panggil antrian', 'Tanpa verifikasi wajah (mode demo): pilih nama kasir mana pun setelah kredensial harian']
                : self::MODULE_FEATURES['kasir'],
            'badge' => $faceFree ? 'Mode demo — tanpa verifikasi wajah' : null,
            'url' => route('pos.login', ['device_token' => $outletToken]),
            'primaryLabel' => 'Masuk Kasir',
            'username' => $cached['username'],
            'password' => $cached['password'],
            'icon' => 'credit-card',
            'accent' => 'success',
        ];
    }
}
