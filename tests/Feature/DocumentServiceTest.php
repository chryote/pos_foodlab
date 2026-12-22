<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Document;
use App\Models\Expense;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\DocumentService;
use App\Support\PrivateFileUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class DocumentServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('s3');
        PrivateFileUrl::install();
    }

    public function test_upload_to_private_server_disk_and_access_via_signed_urls(): void
    {
        $user = User::factory()->create();
        $service = app(DocumentService::class);

        $pdf = UploadedFile::fake()->create('kontrak-vendor.pdf', 120, 'application/pdf');
        $doc = $service->upload(
            file: $pdf,
            directory: 'contracts',
            disk: 'local',
            uploadedBy: $user,
            collection: 'contracts',
        );

        $this->assertDatabaseHas('documents', [
            'id' => $doc->id,
            'disk' => 'local',
            'path' => $doc->path,
            'original_name' => 'kontrak-vendor.pdf',
            'visibility' => 'private',
            'collection' => 'contracts',
            'uploaded_by' => $user->id,
        ]);
        Storage::disk('local')->assertExists($doc->path);

        $viewUrl = $doc->url();
        $this->assertNotNull($viewUrl);
        $this->assertStringContainsString('/foto?', $viewUrl);

        $inlineResponse = $this->get($viewUrl);
        $inlineResponse->assertOk();
        $this->assertStringNotContainsString('sandbox', (string) $inlineResponse->headers->get('Content-Security-Policy'));

        $downloadUrl = $doc->downloadUrl();
        $this->assertNotNull($downloadUrl);
        $this->assertStringContainsString('download=1', $downloadUrl);

        $downloadResponse = $this->get($downloadUrl);
        $downloadResponse->assertOk();
        $this->assertStringContainsString('attachment', (string) $downloadResponse->headers->get('Content-Disposition'));
    }

    public function test_upload_image_with_compression_converts_png_to_jpeg(): void
    {
        $service = app(DocumentService::class);
        $image = UploadedFile::fake()->image('nota.png', 2000, 1200);

        $doc = $service->upload(
            file: $image,
            directory: 'expenses',
            disk: 'local',
            compressImage: true,
        );

        $this->assertStringEndsWith('.jpg', $doc->path);
        $this->assertTrue($doc->isImage());
        Storage::disk('local')->assertExists($doc->path);
    }

    public function test_upload_falls_back_to_uploaded_pathname_when_real_path_is_unavailable(): void
    {
        $image = UploadedFile::fake()->image('checkin.png');
        $uploadedFile = new class($image->getPathname(), $image->getClientOriginalName(), $image->getClientMimeType(), UPLOAD_ERR_OK, true) extends UploadedFile
        {
            public function getRealPath(): string|false
            {
                return false;
            }
        };

        $doc = app(DocumentService::class)->upload(
            file: $uploadedFile,
            directory: 'attendance',
            disk: 'local',
        );

        $this->assertStringStartsWith('attendance/', $doc->path);
        Storage::disk('local')->assertExists($doc->path);
    }

    public function test_upload_to_public_server_disk_generates_public_url(): void
    {
        $service = app(DocumentService::class);
        $file = UploadedFile::fake()->create('panduan.pdf', 50, 'application/pdf');

        $doc = $service->upload(
            file: $file,
            directory: 'guides',
            disk: 'public',
        );

        $this->assertSame('public', $doc->visibility);
        $this->assertSame('/storage/'.$doc->path, $doc->url());
        Storage::disk('public')->assertExists($doc->path);
    }

    public function test_upload_to_storage_bucket_disk_generates_temporary_or_public_url(): void
    {
        Storage::disk('s3')->buildTemporaryUrlsUsing(
            fn (string $path, \DateTimeInterface $expiration, array $options = []) => 'https://bucket.example.test/'.$path.'?exp='.$expiration->getTimestamp().(isset($options['ResponseContentDisposition']) ? '&dl=1' : ''),
        );

        $service = app(DocumentService::class);
        $file = UploadedFile::fake()->create('invoice.pdf', 64, 'application/pdf');

        $doc = $service->upload(
            file: $file,
            directory: 'invoices',
            disk: 's3',
        );

        $this->assertSame('s3', $doc->disk);
        $this->assertSame('private', $doc->visibility);
        Storage::disk('s3')->assertExists($doc->path);
        $this->assertStringStartsWith('https://bucket.example.test/invoices/', (string) $doc->url());
        $this->assertStringContainsString('&dl=1', (string) $doc->downloadUrl());
    }

    public function test_blade_can_render_document_links_with_helper_directive_and_component(): void
    {
        $service = app(DocumentService::class);
        $doc = $service->upload(
            file: UploadedFile::fake()->create('surat.pdf', 32, 'application/pdf'),
            directory: 'letters',
            disk: 'local',
        );

        $html = Blade::render(
            '<a class="model-link" href="{{ $doc->url() }}">Model</a>'
            .'<a class="dir-link" href="@documentUrl($doc)">Directive</a>'
            .'<x-document-link :document="$doc" />'
            .'<x-document-link :document="$doc" :download="true">Unduh</x-document-link>',
            ['doc' => $doc],
        );

        $expectedUrl = e((string) $doc->url());
        $expectedDownload = e((string) $doc->downloadUrl());

        $this->assertStringContainsString('href="'.$expectedUrl.'"', $html);
        $this->assertStringContainsString('surat.pdf', $html);
        $this->assertStringContainsString('href="'.$expectedDownload.'"', $html);
        $this->assertStringContainsString('Unduh', $html);
    }

    public function test_upload_many_rolls_back_stored_files_and_records_on_failure(): void
    {
        $service = app(DocumentService::class);
        $valid = UploadedFile::fake()->create('ok.pdf', 20, 'application/pdf');

        $failing = $this->createMock(UploadedFile::class);
        $failing->method('getClientOriginalName')->willReturn('fail.pdf');
        $failing->method('getRealPath')->willReturn(__FILE__);
        $failing->method('getPathname')->willReturn(__FILE__);
        $failing->method('store')->willThrowException(new RuntimeException('Disk full'));

        try {
            $service->uploadMany([$valid, $failing], directory: 'batch', disk: 'local');
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Disk full', $e->getMessage());
        }

        $this->assertSame(0, Document::count());
        $this->assertSame([], Storage::disk('local')->allFiles('batch'));
    }

    public function test_delete_removes_file_and_database_record(): void
    {
        $service = app(DocumentService::class);
        $doc = $service->upload(
            file: UploadedFile::fake()->create('hapus.pdf', 10, 'application/pdf'),
            directory: 'temp',
            disk: 'local',
        );

        $path = $doc->path;
        $service->delete($doc);

        Storage::disk('local')->assertMissing($path);
        $this->assertDatabaseMissing('documents', ['id' => $doc->id]);
    }

    public function test_migrated_expense_upload_tracks_document_and_rolls_back_on_error(): void
    {
        $company = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $outlet = Outlet::create(['company_id' => $company->id, 'name' => 'Outlet Doc']);
        $kasir = User::create(['name' => 'Kasir Doc', 'username' => 'kasirdoc', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $kasir->id, 'outlet_id' => $outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $outlet->id, 'device_token' => 'tok-doc', 'provisioned_by' => $kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        Shift::create(['outlet_id' => $outlet->id, 'kasir_id' => $kasir->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);

        $this->actingAs($kasir)->post('/pos/dashboard/expenses?device_token=tok-doc', [
            'category' => 'gas',
            'nominal' => 25000,
            'note' => 'Gas',
            'photo' => UploadedFile::fake()->image('nota-ok.png'),
        ])->assertSessionHasNoErrors();

        $expense = Expense::firstOrFail();
        $this->assertCount(1, $expense->documents);
        $doc = $expense->documents->first();
        $this->assertSame('local', $doc->disk);
        $this->assertSame('expenses', $doc->collection);
        $this->assertSame($expense->photo_path, $doc->path);
        $this->assertStringContainsString('/foto?', (string) $doc->url());

        // Melebihi batas per transaksi (Rp100rb): dokumen & file yatim harus ikut terhapus.
        $this->actingAs($kasir)->post('/pos/dashboard/expenses?device_token=tok-doc', [
            'category' => 'gas',
            'nominal' => 9999999,
            'note' => 'Terlalu besar',
            'photo' => UploadedFile::fake()->image('nota-fail.png'),
        ])->assertSessionHasErrors('nominal');

        $this->assertSame(1, Document::count());
        $this->assertCount(1, Storage::disk('local')->allFiles('expenses'));
    }
}
