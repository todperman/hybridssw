<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * ขนาดโลโก้แบบสมดุลตามสายตา (optical sizing) สำหรับแถวผู้สนับสนุน
 *
 * ตั้งความสูงเท่ากันทุกโลโก้ ตราวงกลมจะดูเล็กกว่าโลโก้แนวนอนมาก จึงให้ทุกโลโก้กินพื้นที่ใกล้เคียงกันแทน
 * สูง = base / √(กว้าง/สูง) ตราวงกลมสูงเต็ม base โลโก้แนวนอนเตี้ยลงแต่กว้างขึ้น แล้วจำกัดไม่ให้กว้างเกินช่อง
 */
class LogoSize
{
    /** @var array<string, float> */
    protected static array $ratios = [];

    /** @return array{width: int, height: int} */
    public static function fit(?string $path, int $base, int $maxWidth): array
    {
        $ratio = self::ratio($path);
        $height = min($base / sqrt($ratio), $maxWidth / $ratio, $base);

        return ['width' => (int) round($height * $ratio), 'height' => (int) round($height)];
    }

    /** style สำหรับ <img>: กำหนดกว้างและสูงตรงตัว ไม่กระตุกตอนโหลด */
    public static function style(?string $path, int $base, int $maxWidth): string
    {
        $size = self::fit($path, $base, $maxWidth);

        return 'width:'.$size['width'].'px;height:'.$size['height'].'px';
    }

    /** อัตราส่วนกว้าง/สูงของไฟล์ใน disk public (อ่านไม่ได้ถือเป็นโลโก้แนวนอน 2:1) */
    public static function ratio(?string $path): float
    {
        if (blank($path)) {
            return 2.0;
        }

        return self::$ratios[$path] ??= (function () use ($path) {
            try {
                $size = @getimagesize(Storage::disk('public')->path($path));
            } catch (\Throwable) {
                $size = false;
            }

            return $size && $size[1] > 0 ? max(0.4, min(8.0, $size[0] / $size[1])) : 2.0;
        })();
    }
}
