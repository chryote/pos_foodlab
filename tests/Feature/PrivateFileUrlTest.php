<?php

namespace Tests\Feature;

use App\Support\PrivateFileUrl;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Regresi 2026-10-05: di Hostinger, CDN membuang query string untuk URL berekstensi gambar, sehingga tautan bawaan
 * `/storage/qc/x.jpg?expires=…&signature=…` selalu 403. Tautan foto privat kini `/foto?p=…&signature=…`
 * (path tanpa ekstensi) dan dipasang di satu titik: disk privat itu sendiri.
 */
class PrivateFileUrlTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        PrivateFileUrl::install();
        Storage::disk('local')->put('qc/foto.jpg', base64_decode(self::PNG));
    }

    private function url(string $path = 'qc/foto.jpg'): string
    {
        return Storage::disk('local')->temporaryUrl($path, now()->addMinutes(20));
    }

    public function test_url_path_has_no_image_extension_and_carries_file_in_query(): void
    {
        $parts = parse_url($this->url());

        $this->assertSame('/foto', $parts['path']);   // path tanpa .jpg: CDN tidak membuang query-nya
        parse_str($parts['query'], $q);
        $this->assertSame('qc/foto.jpg', $q['p']);
        $this->assertArrayHasKey('signature', $q);
        $this->assertArrayHasKey('expires', $q);
    }

    public function test_signed_url_serves_the_private_file_with_safe_headers(): void
    {
        $res = $this->get($this->url());

        $res->assertOk();
        $this->assertStringContainsString("sandbox", $res->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $this->assertStringStartsWith('image/', (string) $res->headers->get('Content-Type'));
    }

    public function test_tampered_or_unsigned_or_expired_links_are_forbidden(): void
    {
        $this->get('/foto?p=qc/foto.jpg')->assertForbidden();                                    // tanpa tanda tangan
        $this->get(str_replace('qc%2Ffoto.jpg', 'qc%2Fyang-lain.jpg', $this->url()))->assertForbidden();  // file diganti
        $this->get($this->url().'0')->assertForbidden();                                         // signature dirusak

        $expired = URL::temporarySignedRoute('foto', now()->subMinute(), ['p' => 'qc/foto.jpg']);
        $this->get($expired)->assertForbidden();
    }

    public function test_missing_file_is_404_and_path_traversal_is_refused(): void
    {
        $this->get(URL::temporarySignedRoute('foto', now()->addMinute(), ['p' => 'qc/tidak-ada.jpg']))->assertNotFound();
        $this->get(URL::temporarySignedRoute('foto', now()->addMinute(), ['p' => '../.env']))->assertNotFound();
        $this->get(URL::temporarySignedRoute('foto', now()->addMinute(), ['p' => '']))->assertNotFound();
    }

    public function test_qc_photos_helper_uses_the_new_url_shape(): void
    {
        $url = (string) \App\Support\QcPhotos::url('qc/foto.jpg');

        $this->assertStringContainsString('/foto?', $url);
        $this->assertStringNotContainsString('/storage/qc/foto.jpg', $url);
    }
}
