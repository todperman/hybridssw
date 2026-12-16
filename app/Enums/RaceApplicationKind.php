<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** ใบสมัครร่วมงานที่ไม่ใช่ผู้แข่ง: ช่างภาพ และร้านค้าในงาน (เจ้าของงานขอ 16 ธ.ค. 2569 "แบบมือโปร") */
enum RaceApplicationKind: string implements HasColor, HasLabel
{
    case Photographer = 'photographer';
    case Vendor = 'vendor';

    public function label(): string
    {
        return match ($this) {
            self::Photographer => 'ช่างภาพ',
            self::Vendor => 'ร้านค้า',
        };
    }

    /** ส่วนของ URL เช่น /race/hybrid-race-1/photographers */
    public function slug(): string
    {
        return match ($this) {
            self::Photographer => 'photographers',
            self::Vendor => 'vendors',
        };
    }

    public static function fromSlug(string $slug): self
    {
        return collect(self::cases())->first(fn (self $k) => $k->slug() === $slug) ?? abort(404);
    }

    /** ผู้ที่ถูกพามาสร้างบัญชี/เข้าสู่ระบบจากหน้ารับสมัคร (url.intended) จะสมัครเป็นอะไร */
    public static function fromIntended(?string $url = null): ?self
    {
        $path = parse_url((string) ($url ?? session('url.intended')), PHP_URL_PATH) ?? '';

        return collect(self::cases())->first(fn (self $k) => preg_match('~/race/[^/]+/'.$k->slug().'$~', $path) === 1);
    }

    /** ต้นเลขที่ใบสมัคร (อ่านให้ทีมงานฟังได้ ไม่ปนกับ HR ของผู้แข่ง) */
    public function prefix(): string
    {
        return match ($this) {
            self::Photographer => 'PH',
            self::Vendor => 'VD',
        };
    }

    /** ชื่อบัตรที่ได้เมื่อยืนยันแล้ว */
    public function passName(): string
    {
        return match ($this) {
            self::Photographer => 'บัตรช่างภาพ',
            self::Vendor => 'บัตรร้านค้า',
        };
    }

    /** ชื่อเรียกค่าธรรมเนียม */
    public function feeName(): string
    {
        return match ($this) {
            self::Photographer => 'ค่าลงทะเบียนช่างภาพ',
            self::Vendor => 'ค่าบูธ',
        };
    }

    /** ชื่อหมายเลขที่ทีมงานกำหนดให้ (บูธ หรือ เลขช่างภาพ) */
    public function slotName(): string
    {
        return match ($this) {
            self::Photographer => 'เลขช่างภาพ',
            self::Vendor => 'เลขบูธ',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Photographer => 'lucide-camera',
            self::Vendor => 'lucide-store',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Photographer => 'info',
            self::Vendor => 'warning',
        };
    }
}
