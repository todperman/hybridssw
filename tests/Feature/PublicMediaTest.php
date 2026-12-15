<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\PublicMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * รูปที่อัปโหลดเปิดที่ /media เพราะ web.config บน IIS ซ่อนทุก URL ที่มี /storage (พบ 15 ธ.ค. 2569 โลโก้ผู้สนับสนุนไม่แสดง)
 * ถ้าเซิร์ฟเวอร์ยังไม่มีลิงก์ public/media Laravel ส่งไฟล์ให้แทน
 */
class PublicMediaTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function uploaded_files_are_linked_under_media_not_the_storage_path_iis_hides(): void
    {
        $this->assertSame('/media/avatars/a.jpg', PublicMedia::url('/avatars/a.jpg'));
        $this->assertNull(PublicMedia::url(null));
        $this->assertSame('/media/avatars/a.jpg', (new User(['avatar_path' => 'avatars/a.jpg']))->avatarUrl());
        $this->assertStringEndsWith('/media/races/x.png', Storage::disk('public')->url('races/x.png'));
        $this->assertArrayHasKey(public_path('media'), config('filesystems.links'));
    }

    #[Test]
    public function without_the_link_laravel_serves_the_file_itself_with_no_session_cookie(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('races/sponsors/logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));

        $response = $this->get('/media/races/sponsors/logo.png')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertStringContainsString('max-age=86400', $response->headers->get('Cache-Control'));
        $this->assertSame([], $response->headers->getCookies(), 'รูปไม่ควรเปิดเซสชันหรือส่งคุกกี้');
    }

    #[Test]
    public function only_files_inside_the_public_disk_are_served(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('.gitignore', '*');
        Storage::disk('public')->put('races/a.png', 'x');

        $this->get('/media/races/missing.png')->assertNotFound();
        $this->get('/media/races')->assertNotFound();
        $this->get('/media/.gitignore')->assertNotFound();
        $this->get('/media/races/../../.env')->assertNotFound();
        $this->get('/media/races/%2E%2E/%2E%2E/.env')->assertNotFound();
        $this->get('/media/..%2F..%2F.env')->assertNotFound();
    }
}
