<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * ลายเซ็นจากช่องวาด: รูป PNG แบบ data URL ขนาดสมเหตุผล และมีเส้นจริง (ไม่ใช่ช่องว่างเปล่า)
 * ช่องวาดส่งพื้นโปร่งใส เส้นหมึกทึบ จึงนับจุดที่ทึบได้
 */
class SignatureImage implements ValidationRule
{
    public const MAX_BYTES = 300_000;

    /** จำนวนจุดหมึกขั้นต่ำ (สุ่มนับทุก 2 จุด) กันกดส่งช่องว่างหรือจิ้มจุดเดียว */
    public const MIN_INK = 120;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::inspect($value)) {
            $fail('เซ็นชื่อในช่องลายเซ็นก่อน');
        }
    }

    public static function inspect(mixed $value): bool
    {
        if (! is_string($value) || ! str_starts_with($value, 'data:image/png;base64,')) {
            return false;
        }

        $data = base64_decode(substr($value, 22), true);

        if ($data === false || strlen($data) > self::MAX_BYTES) {
            return false;
        }

        $size = @getimagesizefromstring($data);

        if (! $size || $size[2] !== IMAGETYPE_PNG || $size[0] < 200 || $size[0] > 2400 || $size[1] < 60 || $size[1] > 1200) {
            return false;
        }

        if (! function_exists('imagecreatefromstring')) {
            return true;
        }

        $image = @imagecreatefromstring($data);

        if (! $image) {
            return false;
        }

        $ink = 0;

        for ($y = 0; $y < $size[1] && $ink < self::MIN_INK; $y += 2) {
            for ($x = 0; $x < $size[0]; $x += 2) {
                // alpha 0 = ทึบ 127 = โปร่งใส
                if ((imagecolorat($image, $x, $y) >> 24 & 0x7F) < 64) {
                    $ink++;
                }
            }
        }

        imagedestroy($image);

        return $ink >= self::MIN_INK;
    }
}
