<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * สถานะของงานแข่งหนึ่งครั้ง
 * เปิดรับสมัครหรือไม่ไม่ได้อยู่ที่สถานะ แต่ดูจากช่วงวันรับสมัครของงานที่ประกาศแล้ว (Race::registrationState())
 */
enum RaceStatus: string implements HasColor, HasLabel
{
    case Draft = 'draft';
    case Published = 'published';
    case Finished = 'finished';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'ร่าง (ยังไม่แสดงหน้าเว็บ)',
            self::Published => 'ประกาศแล้ว',
            self::Finished => 'จบงานแล้ว',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Published => 'success',
            self::Finished => 'info',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }

    public function getColor(): string
    {
        return $this->color();
    }
}
