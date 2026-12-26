<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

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

    /** รูปใหญ่สุดที่รับ (ล้านพิกเซล) กล้องมือถือรุ่นใหม่สุดถ่ายได้ราว 48–50 ล้าน */
    public const MAX_PIXELS = 64_000_000;

    public const TOO_LARGE = 'รูปนี้ใหญ่เกินกว่าที่ระบบรับได้ ลองแคปหน้าจอรูปนั้นแล้วใช้ภาพที่แคป หรือเอารูปออกแล้วเพิ่มภายหลังในหน้าใบสมัคร';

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

    /**
     * ประมวลผลและบันทึกรูป คืน path บน disk public
     *
     * @param  string  $folder  โฟลเดอร์บน disk (รูปช่างภาพและร้านค้าแยกไว้ที่ race-applications)
     * @param  int|null  $fit  null = ตัดจัตุรัส SIZE (รูปหน้า) · ตัวเลข = ย่อด้านยาวไม่เกินเท่านี้ ไม่ตัด (รูปสินค้า)
     */
    public static function store(UploadedFile $file, int $raceId, string $folder = 'race-athletes', ?int $fit = null): string
    {
        // เซิร์ฟเวอร์ที่ PHP ไม่มี GD: บอกผู้ใช้ให้สมัครไปก่อน ไม่ปล่อยให้หน้าพังเป็น 500 (gym:doctor เตือนเรื่องนี้)
        if (! function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('ตอนนี้ระบบยังรับรูปไม่ได้ เอารูปออกแล้วส่งต่อไปก่อน เพิ่มรูปภายหลังได้ในหน้าใบสมัคร');
        }

        $size = @getimagesize($file->getRealPath());

        if (! $size || $size[0] < 1 || $size[1] < 1) {
            throw new \RuntimeException('อ่านรูปนี้ไม่ได้');
        }

        // รูปจากมือถือรุ่นใหม่ 24–48 ล้านพิกเซล คลายออกมาใช้หน่วยความจำหลายร้อย MB
        // PHP บน Windows นับหน่วยความจำของ GD รวมกับ memory_limit เกินแล้วพังเป็น 500 ที่ดักไม่ได้ (เจอจริง 15 ธ.ค. 2569)
        // จองหน่วยความจำตามขนาดรูปก่อนเปิด ถ้าจองไม่ได้บอกผู้ใช้แทน
        if ($size[0] * $size[1] > self::MAX_PIXELS || ! self::reserveMemory($size[0] * $size[1])) {
            throw new \RuntimeException(self::TOO_LARGE);
        }

        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));

        if (! $image) {
            throw new \RuntimeException('อ่านรูปนี้ไม่ได้');
        }

        $out = $fit ? self::contain($image, self::orientation($file), $fit) : self::square($image, self::orientation($file));
        imagedestroy($image);

        ob_start();
        imagejpeg($out, null, 85);
        $jpeg = ob_get_clean();
        imagedestroy($out);

        $path = $folder.'/'.$raceId.'/'.Str::random(40).'.jpg';
        Storage::disk(self::DISK)->put($path, $jpeg);

        return $path;
    }

    public static function url(?string $path): ?string
    {
        return PublicMedia::url($path);
    }

    /**
     * ลิงก์รูปตัวอย่างของไฟล์ที่เพิ่งเลือก ก่อนบันทึก ใช้แทน temporaryUrl() ของ Livewire
     * (ชื่อไฟล์ชั่วคราวมักมี "==" ซึ่งเซิร์ฟเวอร์จริงบล็อก ดู RacePhotoPreviewController)
     */
    public static function previewUrl(mixed $upload): ?string
    {
        if (! $upload instanceof TemporaryUploadedFile || ! $upload->isPreviewable()) {
            return null;
        }

        return URL::temporarySignedRoute('race.photo-preview', now()->addMinutes(30)->endOfHour(), ['f' => bin2hex($upload->getFilename())], absolute: false);
    }

    /** อักษรแรกของชื่อ ชื่อไทยที่ขึ้นต้นด้วยสระหน้า (เ แ โ ใ ไ) ใช้สองตัวแรก เช่น "เอ" */
    public static function initial(?string $firstName): string
    {
        $name = trim((string) $firstName);
        $first = mb_substr($name, 0, 1);
        $initial = preg_match('/^[\x{0E40}-\x{0E44}]$/u', $first) ? mb_substr($name, 0, 2) : $first;

        return mb_strtoupper($initial !== '' ? $initial : '?');
    }

    /** รูปแทนของผู้แข่งที่ยังไม่มีรูป: วงกลมพร้อมอักษรแรกของชื่อ (SVG ในหน้าเอง ไม่เรียกบริการภายนอก) */
    public static function placeholder(?string $firstName): string
    {
        $initial = e(self::initial($firstName));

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

    /**
     * ตัดสี่เหลี่ยมจัตุรัสตามรูปที่เห็น (ตรงกลางแนวนอน แนวตั้งค่อนขึ้นบนเล็กน้อย รูปคนหน้าจะไม่หลุด) ย่อเหลือ SIZE
     * แล้วค่อยหมุนรูปเล็กให้ตั้งตรง ไม่หมุนรูปเต็มขนาดที่กินหน่วยความจำอีกเท่าตัว
     * ตำแหน่งตัดคิดในรูปตามที่เห็นแล้วแปลงกลับเป็นตำแหน่งในไฟล์ก่อนหมุน (EXIF 3 = กลับหัว 6 = หมุนตามเข็ม 8 = ทวนเข็ม)
     */
    protected static function square(\GdImage $image, int $orientation): \GdImage
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $side = min($w, $h);
        $spareX = $w - $side;
        $spareY = $h - $side;

        [$x, $y] = match ($orientation) {
            3 => [intdiv($spareX, 2), (int) round($spareY * 0.7)],
            6 => [(int) round($spareX * 0.3), intdiv($spareY, 2)],
            8 => [(int) round($spareX * 0.7), intdiv($spareY, 2)],
            default => [intdiv($spareX, 2), (int) round($spareY * 0.3)],
        };

        $out = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $image, 0, 0, $x, $y, self::SIZE, self::SIZE, $side, $side);

        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle && ($rotated = imagerotate($out, $angle, 0))) {
            imagedestroy($out);
            $out = $rotated;
        }

        return $out;
    }

    /** ย่อทั้งรูปให้ด้านยาวไม่เกิน $max ไม่ตัดส่วนใด แล้วหมุนรูปเล็กให้ตั้งตรง */
    protected static function contain(\GdImage $image, int $orientation, int $max): \GdImage
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1, $max / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);

        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle && ($rotated = imagerotate($out, $angle, 0))) {
            imagedestroy($out);
            $out = $rotated;
        }

        return $out;
    }

    /** ทิศของรูปจากข้อมูลกล้อง (EXIF Orientation) เฉพาะ JPEG */
    protected static function orientation(UploadedFile $file): int
    {
        if (! function_exists('exif_read_data') || ! in_array(strtolower($file->getClientOriginalExtension() ?: $file->extension()), ['jpg', 'jpeg'], true)) {
            return 1;
        }

        return (int) (@exif_read_data($file->getRealPath())['Orientation'] ?? 1);
    }

    /**
     * เพิ่ม memory_limit ให้พอคลายรูปขนาดนี้ (GD ใช้ราว 5 ไบต์ต่อพิกเซล) เผื่อส่วนอื่นของคำขออีก 64 MB
     * false = ต้องเพิ่มแต่เซิร์ฟเวอร์ไม่ยอมให้เพิ่ม
     */
    public static function reserveMemory(int $pixels): bool
    {
        $limit = self::bytes((string) ini_get('memory_limit'));

        if ($limit <= 0) {
            return true;
        }

        $needed = memory_get_usage(true) + $pixels * 5 + 64 * 1024 * 1024;

        return $needed <= $limit || @ini_set('memory_limit', (string) $needed) !== false;
    }

    /** "128M" "1G" "512K" หรือจำนวนไบต์ เป็นไบต์ (-1 = ไม่จำกัด) */
    protected static function bytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;

        return match (strtoupper(substr($value, -1))) {
            'G' => $number * 1024 ** 3,
            'M' => $number * 1024 ** 2,
            'K' => $number * 1024,
            default => $number,
        };
    }
}
