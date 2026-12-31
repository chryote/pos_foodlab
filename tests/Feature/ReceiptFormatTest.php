<?php

namespace Tests\Feature;

use App\Filament\Resources\ReceiptFormats\Pages\CreateReceiptFormat;
use App\Filament\Resources\ReceiptFormats\Pages\EditReceiptFormat;
use App\Filament\Resources\ReceiptFormats\Pages\ListReceiptFormats;
use App\Filament\Resources\ReceiptFormats\ReceiptFormatResource;
use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Document;
use App\Models\Outlet;
use App\Models\ReceiptFormat;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class ReceiptFormatTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outletA;

    private Outlet $outletB;

    private User $admin;

    private User $manager;

    private User $owner;

    private User $spv;

    private User $kasir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outletA = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru']);
        $this->outletB = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Terban']);

        $this->admin = $this->companyUser('admin', 'admin_pusat', $this->holding);
        $this->manager = $this->companyUser('manajer', 'manajer_holding', $this->holding);
        $this->owner = $this->companyUser('owner', 'owner', $this->holding);
        $this->spv = $this->companyUser('spv', 'spv_regional', $this->penjualan);

        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outletA->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outletA->id, 'device_token' => 'tok', 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        Shift::create(['outlet_id' => $this->outletA->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 300000, 'opened_at' => now(), 'status' => 'berjalan']);
    }

    private function companyUser(string $username, string $role, Company $company): User
    {
        $user = User::create(['name' => $username, 'username' => $username, 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'role' => $role,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    public function test_resource_is_under_master_data_and_scoped_by_role(): void
    {
        $this->assertSame('Master Data', ReceiptFormatResource::getNavigationGroup());

        $this->actingAs($this->admin);
        $this->assertTrue(ReceiptFormatResource::shouldRegisterNavigation());
        $this->assertTrue(ReceiptFormatResource::canViewAny());
        $this->assertTrue(ReceiptFormatResource::canCreate());
        $this->assertTrue(ReceiptFormatResource::canEdit(new ReceiptFormat));
        $this->assertTrue(ReceiptFormatResource::canDelete(new ReceiptFormat));

        $this->actingAs($this->manager);
        $this->assertTrue(ReceiptFormatResource::shouldRegisterNavigation());
        $this->assertTrue(ReceiptFormatResource::canViewAny());
        $this->assertTrue(ReceiptFormatResource::canCreate());
        $this->assertTrue(ReceiptFormatResource::canEdit(new ReceiptFormat));
        $this->assertTrue(ReceiptFormatResource::canDelete(new ReceiptFormat));

        foreach ([$this->owner] as $readOnly) {
            $this->actingAs($readOnly);
            $this->assertTrue(ReceiptFormatResource::shouldRegisterNavigation());
            $this->assertTrue(ReceiptFormatResource::canViewAny());
            $this->assertFalse(ReceiptFormatResource::canCreate());
            $this->assertFalse(ReceiptFormatResource::canEdit(new ReceiptFormat));
            $this->assertFalse(ReceiptFormatResource::canDelete(new ReceiptFormat));
        }

        $this->actingAs($this->spv);
        $this->assertFalse(ReceiptFormatResource::shouldRegisterNavigation());
        $this->assertFalse(ReceiptFormatResource::canViewAny());
    }

    public function test_livewire_temporary_upload_falls_back_to_readable_upload_pathname(): void
    {
        Storage::fake('tmp-for-tests');

        $image = UploadedFile::fake()->image('header.png', 400, 120);
        $upload = new class($image->getPathname(), 'header.png', 'image/png', UPLOAD_ERR_OK, true) extends UploadedFile
        {
            public function getRealPath(): string|false
            {
                return false;
            }
        };
        $url = URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5), [], false);

        $response = $this->post($url, ['files' => [$upload]]);

        $response->assertOk()->assertJsonStructure(['paths' => [0]]);

        $path = TemporaryUploadedFile::extractPathFromSignedPath($response->json('paths.0'));

        $this->assertIsString($path);
        Storage::disk('tmp-for-tests')->assertExists('livewire-tmp/'.$path);
    }

    public function test_admin_can_create_global_format_and_outlet_override_with_images_and_prevents_duplicates(): void
    {
        Storage::fake('local');
        config(['documents.disk' => 'local']);

        $this->actingAs($this->admin);

        $header = UploadedFile::fake()->image('header.png', 400, 120);
        $qris = UploadedFile::fake()->image('qris-global.png', 300, 300);

        Livewire::test(CreateReceiptFormat::class)
            ->fillForm([
                'outlet_id' => null,
                'is_active' => true,
                'header_image_path' => $header,
                'qris_image_path' => $qris,
                'header_subtitle' => 'FoodLab Coffee',
                'footer_text' => "Terima kasih telah berkunjung!\nIG: @foodlab",
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $global = ReceiptFormat::whereNull('outlet_id')->firstOrFail();
        $this->assertNotNull($global->header_image_path);
        $this->assertNotNull($global->qris_image_path);
        $this->assertSame('FoodLab Coffee', $global->header_subtitle);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.receipt_format_created', 'subject_id' => $global->id]);
        $this->assertSame(2, Document::where('documentable_type', ReceiptFormat::class)->where('documentable_id', $global->id)->count());

        // Duplicate global default is rejected.
        Livewire::test(CreateReceiptFormat::class)
            ->fillForm([
                'outlet_id' => null,
                'is_active' => true,
                'header_subtitle' => 'Duplikat',
            ])
            ->call('create')
            ->assertHasFormErrors(['outlet_id']);

        // Create outlet override that only replaces QRIS image.
        $outletQris = UploadedFile::fake()->image('qris-outlet-a.png', 300, 300);
        Livewire::test(CreateReceiptFormat::class)
            ->fillForm([
                'outlet_id' => $this->outletA->id,
                'is_active' => true,
                'qris_image_path' => $outletQris,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $override = ReceiptFormat::where('outlet_id', $this->outletA->id)->firstOrFail();

        // Duplicate outlet override is rejected.
        Livewire::test(CreateReceiptFormat::class)
            ->fillForm([
                'outlet_id' => $this->outletA->id,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['outlet_id']);

        Livewire::test(ListReceiptFormats::class)
            ->assertCanSeeTableRecords([$global, $override]);

        // Resolved format for outletA uses override QRIS + inherits global header, subtitle, footer.
        $resolvedA = ReceiptFormat::forOutlet($this->outletA->id);
        $this->assertSame(strtok((string) $global->headerImageUrl(), '?'), strtok((string) $resolvedA['headerImageUrl'], '?'));
        $this->assertSame(strtok((string) $override->qrisImageUrl(), '?'), strtok((string) $resolvedA['qrisImageUrl'], '?'));
        $this->assertNotSame(strtok((string) $global->qrisImageUrl(), '?'), strtok((string) $resolvedA['qrisImageUrl'], '?'));
        $this->assertSame('FoodLab Coffee', $resolvedA['headerSubtitle']);
        $this->assertSame(['Terima kasih telah berkunjung!', 'IG: @foodlab'], $resolvedA['footerLines']);

        // OutletB falls back completely to global default.
        $resolvedB = ReceiptFormat::forOutlet($this->outletB->id);
        $this->assertSame(strtok((string) $global->headerImageUrl(), '?'), strtok((string) $resolvedB['headerImageUrl'], '?'));
        $this->assertSame(strtok((string) $global->qrisImageUrl(), '?'), strtok((string) $resolvedB['qrisImageUrl'], '?'));

        // Editing global format updates documents and logs activity; deleting override cleans its documents.
        $newHeader = UploadedFile::fake()->image('header-v2.png', 400, 120);
        Livewire::test(EditReceiptFormat::class, ['record' => $global->getRouteKey()])
            ->fillForm([
                'header_image_path' => $newHeader,
                'header_subtitle' => 'FoodLab Roastery',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('FoodLab Roastery', $global->fresh()->header_subtitle);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.receipt_format_updated', 'subject_id' => $global->id]);

        $overrideDocPath = $override->qris_image_path;
        $override->delete();
        Storage::disk('local')->assertMissing($overrideDocPath);
    }

    public function test_pos_transaksi_receives_effective_receipt_format_prop_and_ignores_inactive_formats(): void
    {
        Storage::fake('local');
        config(['documents.disk' => 'local']);

        // No format yet -> defaults.
        $propsEmpty = $this->actingAs($this->kasir)->get('/pos?device_token=tok')->viewData('page')['props']['receiptFormat'];
        $this->assertNull($propsEmpty['headerImageUrl']);
        $this->assertNull($propsEmpty['qrisImageUrl']);
        $this->assertSame('Kopi Booth', $propsEmpty['headerSubtitle']);
        $this->assertSame(['Terima kasih!', 'Selamat menikmati'], $propsEmpty['footerLines']);

        $headerPath = UploadedFile::fake()->image('hdr.png', 300, 100)->store('receipt-headers', 'local');
        $qrisPath = UploadedFile::fake()->image('qris.png', 300, 300)->store('receipt-qris', 'local');

        $format = ReceiptFormat::create([
            'outlet_id' => $this->outletA->id,
            'header_image_path' => $headerPath,
            'qris_image_path' => $qrisPath,
            'header_subtitle' => 'Kopi Booth Kotabaru',
            'footer_text' => 'Sampai jumpa lagi',
            'is_active' => true,
            'updated_by' => $this->admin->id,
        ]);
        $format->syncImageDocuments(null, null, $this->admin);

        $propsActive = $this->actingAs($this->kasir)->get('/pos?device_token=tok')->viewData('page')['props']['receiptFormat'];
        $this->assertNotNull($propsActive['headerImageUrl']);
        $this->assertNotNull($propsActive['qrisImageUrl']);
        $this->assertSame('Kopi Booth Kotabaru', $propsActive['headerSubtitle']);
        $this->assertSame(['Sampai jumpa lagi'], $propsActive['footerLines']);

        // Deactivating falls back to defaults.
        $format->update(['is_active' => false]);
        $propsInactive = $this->actingAs($this->kasir)->get('/pos?device_token=tok')->viewData('page')['props']['receiptFormat'];
        $this->assertNull($propsInactive['headerImageUrl']);
        $this->assertNull($propsInactive['qrisImageUrl']);
        $this->assertSame('Kopi Booth', $propsInactive['headerSubtitle']);
    }
}
