<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Symfony\Component\HttpFoundation\Response;

/**
 * รูปตัวอย่างของรูปโปรไฟล์ที่เพิ่งเลือก ก่อนกดบันทึก (ไฟล์ชั่วคราวของ Livewire)
 *
 * ใช้แทน temporaryUrl() ของ Livewire เพราะชื่อไฟล์ชั่วคราวมีชื่อไฟล์เดิมแบบ base64 ที่มักลงท้ายด้วย "=="
 * เซิร์ฟเวอร์จริง (IIS/Plesk) ตอบ 403 ทุก URL ที่มี "==" รูปตัวอย่างจึงขึ้นเป็นรูปเสีย (เจอ 15 ธ.ค. 2569)
 * ที่นี่ส่งชื่อไฟล์เป็นเลขฐานสิบหก (มีแค่ 0-9 a-f) พร้อมลายเซ็นของ URL
 */
class RacePhotoPreviewController extends Controller
{
    protected const TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    public function __invoke(Request $request): Response
    {
        abort_unless($request->hasValidRelativeSignature(), 401);

        $hex = (string) $request->query('f');
        abort_unless($hex !== '' && strlen($hex) % 2 === 0 && ctype_xdigit($hex), 404);

        // ชื่อไฟล์อย่างเดียว ห้ามมีโฟลเดอร์
        $name = basename((string) hex2bin($hex));
        $type = self::TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
        $storage = FileUploadConfiguration::storage();
        $path = FileUploadConfiguration::path($name);

        abort_unless($type && $storage->exists($path), 404);

        return response($storage->get($path), 200, [
            'Content-Type' => $type,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
