<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Storage;
use League\Flysystem\PathTraversalDetected;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * ส่งไฟล์จาก disk public ที่ /media/{path} เมื่อเซิร์ฟเวอร์ยังไม่มีลิงก์ public/media
 * ถ้ามีลิงก์แล้ว เว็บเซิร์ฟเวอร์ส่งไฟล์เองโดยไม่ผ่านตัวนี้ (ดู App\Support\PublicMedia)
 *
 * ส่งได้เฉพาะไฟล์ใน storage/app/public ซึ่งเป็นไฟล์ที่ตั้งใจให้เปิดดูได้อยู่แล้ว
 * กัน ../ ออกนอกโฟลเดอร์ และไม่ส่งไฟล์ที่ขึ้นต้นด้วยจุด เช่น .gitignore
 */
class PublicMediaController extends Controller
{
    public function __invoke(string $path): BinaryFileResponse
    {
        $disk = Storage::disk('public');

        abort_if(collect(explode('/', $path))->contains(fn (string $part) => $part === '' || str_starts_with($part, '.')), 404);

        try {
            abort_unless($disk->fileExists($path), 404);
        } catch (PathTraversalDetected) {
            abort(404);
        }

        return response()->file($disk->path($path), [
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            // ไฟล์ที่ผู้ใช้อัปโหลด ห้ามรันสคริปต์แม้จะเปิดตรง ๆ
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ]);
    }
}
