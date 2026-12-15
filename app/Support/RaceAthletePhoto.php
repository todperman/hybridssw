<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * รูปโปรไฟล์ผู้แข่ง ใช้แสดงบนจอในสนามวันแข่ง (เจ้าของงานขอ 15 ธ.ค. 2569)
 *
 * ตัดเป็นสี่เหลี่ยมจัตุรัสตรงกลาง ย่อเหลือ 720 พิกเซล หมุนตามข้อมูลกล้อง แล้วบันทึกเป็น JPEG ใหม่
 * (ไฟล์ใหม่ไม่มีข้อมูล EXIF เช่น พิกัดที่ถ่าย) ชื่อไฟล์สุ่ม เดาไม่ได้
 */
class RaceAthletePhoto
{
    public const DISK = 'public';

    public const SIZE = 720;

    /** ข้อความใต้ช่องอัปโหลด ใช้ทุกหน้าที่มีช่องรูป */
    public const NOTE = 'รูปนี้จะขึ้นบนจอในสนามวันแข่ง ตอนเรียกชื่อก่อนปล่อยตัวและตอนเข้าเส้นชัย ใช้รูปหน้าตรงที่เห็นหน้าชัด ไม่สวมแว่นกันแดดหรือหมวก';

    /** @return array<int, string> */
    public static function rules(): array
    {
        return ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192', 'dimensions:min_width=200,min_height=200'];
    }

    /** @return array<string, string> */
    public static function messages(string $key): array
    {
        return [
            $key.'.image' => 'ไฟล์นี้ไม่ใช่รูปภาพ',
            $key.'.mimes' => 'ใช้รูป JPG, PNG หรือ WebP',
            $key.'.max' => 'รูปต้องไม่เกิน 8 MB',
            $key.'.dimensions' => 'รูปเล็กเกินไป ใช้รูปที่กว้างและสูงอย่างน้อย 200 พิกเซล',
            $key.'.uploaded' => 'อัปโหลดรูปไม่สำเร็จ ลองใหม่อีกครั้ง',
        ];
    }

    /** ประมวลผลและบันทึกรูป คืน path บน disk public */
    public static function store(UploadedFile $file, int $raceId): string
    {
        // เซิร์ฟเวอร์ที่ PHP ไม่มี GD: บอกผู้ใช้ให้สมัครไปก่อน ไม่ปล่อยให้หน้าพังเป็น 500 (gym:doctor เตือนเรื่องนี้)
        if (! function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('ตอนนี้ระบบยังรับรูปไม่ได้ เอารูปออกแล้วส่งต่อไปก่อน เพิ่มรูปภายหลังได้ในหน้าใบสมัคร');
        }

        $data = file_get_contents($file->getRealPath());
        $image = @imagecreatefromstring($data);

        if (! $image) {
            throw new \RuntimeException('อ่านรูปนี้ไม่ได้');
        }

        $image = self::orient($image, $file);
        $w = imagesx($image);
        $h = imagesy($image);
        $side = min($w, $h);
        $out = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        // ตัดตรงกลางแนวนอน แนวตั้งค่อนขึ้นบนเล็กน้อย รูปคนหน้าจะไม่หลุด
        imagecopyresampled($out, $image, 0, 0, intdiv($w - $side, 2), (int) round(($h - $side) * 0.3), self::SIZE, self::SIZE, $side, $side);

        ob_start();
        imagejpeg($out, null, 85);
        $jpeg = ob_get_clean();
        imagedestroy($image);
        imagedestroy($out);

        $path = 'race-athletes/'.$raceId.'/'.Str::random(40).'.jpg';
        Storage::disk(self::DISK)->put($path, $jpeg);

        return $path;
    }

    public static function url(?string $path): ?string
    {
        return PublicMedia::url($path);
    }

    /**
     * รูปแทนของผู้แข่งที่ยังไม่มีรูป: วงกลมพร้อมอักษรแรกของชื่อ (SVG ในหน้าเอง ไม่เรียกบริการภายนอก)
     * ชื่อไทยที่ขึ้นต้นด้วยสระหน้า (เ แ โ ใ ไ) ใช้สองตัวแรก เช่น "เอ"
     */
    public static function placeholder(?string $firstName): string
    {
        $name = trim((string) $firstName);
        $first = mb_substr($name, 0, 1);
        $initial = preg_match('/^[\x{0E40}-\x{0E44}]$/u', $first) ? mb_substr($name, 0, 2) : $first;
        $initial = e(mb_strtoupper($initial !== '' ? $initial : '?'));

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            .'<rect width="64" height="64" fill="#e3edf2"/>'
            .'<text x="32" y="33" dy=".35em" text-anchor="middle" font-family="IBM Plex Sans Thai, Sarabun, sans-serif" font-size="26" font-weight="600" fill="#0f2a3f">'.$initial.'</text>'
            .'</svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    public static function delete(?string $path): void
    {
        if (filled($path)) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    /** หมุนรูปจากมือถือให้ตั้งตรงตามข้อมูลกล้อง */
    protected static function orient(\GdImage $image, UploadedFile $file): \GdImage
    {
        if (! function_exists('exif_read_data') || ! in_array(strtolower($file->getClientOriginalExtension() ?: $file->extension()), ['jpg', 'jpeg'], true)) {
            return $image;
        }

        $orientation = (int) (@exif_read_data($file->getRealPath())['Orientation'] ?? 1);
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        return $angle ? (imagerotate($image, $angle, 0) ?: $image) : $image;
    }
}
