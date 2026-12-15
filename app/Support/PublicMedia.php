<?php

namespace App\Support;

/**
 * URL ของไฟล์ที่อัปโหลดไว้ใน disk public (รูปผู้แข่ง โลโก้ผู้สนับสนุน รูปสถานี รูปโปรไฟล์)
 *
 * เปิดที่ /media/... ไม่ใช่ /storage/... ตามแบบ Laravel เพราะ public/web.config บน IIS
 * ซ่อนทุก URL ที่มีส่วน "storage" ไว้กันไฟล์ลับหลุดถ้า root ถูกตั้งผิด เซิร์ฟเวอร์จริงจึงตอบ 404
 * ทุกรูป (พบ 15 ธ.ค. 2569 โลโก้ผู้สนับสนุนไม่แสดง) และ web.config เป็นไฟล์ที่ Plesk แก้เองด้วย จึงไม่แตะ
 *
 * ปกติ public/media เป็นลิงก์ไปที่ storage/app/public (php artisan storage:link) เว็บเซิร์ฟเวอร์ส่งไฟล์ตรง
 * ถ้ายังไม่มีลิงก์ PublicMediaController ส่งไฟล์ให้แทน รูปจึงขึ้นเสมอ
 *
 * คืน path แบบสัมพัทธ์ ไม่เติม APP_URL ด้วยเหตุผลเดียวกับ User::avatarUrl() เดิม (APP_URL ไม่ตรงแล้วรูปแตกทั้งระบบ)
 */
final class PublicMedia
{
    public const PREFIX = 'media';

    public static function url(?string $path): ?string
    {
        return blank($path) ? null : '/'.self::PREFIX.'/'.ltrim($path, '/');
    }
}
