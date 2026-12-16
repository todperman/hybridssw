<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * สถานะใบสมัครช่างภาพและร้านค้า
 *
 *   ส่งใบสมัคร (submitted) → ทีมงานพิจารณา → อนุมัติ (approved รอชำระ) → ชำระแล้ว (confirmed)
 *   ไม่มีค่าธรรมเนียม: อนุมัติแล้วยืนยันทันที · สำรอง (waitlisted) อนุมัติภายหลังได้
 */
enum RaceApplicationStatus: string implements HasColor, HasLabel
{
    case Submitted = 'submitted';
    case Waitlisted = 'waitlisted';
    case Approved = 'approved';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Submitted => 'รอพิจารณา',
            self::Waitlisted => 'รายชื่อสำรอง',
            self::Approved => 'อนุมัติแล้ว รอชำระ',
            self::Confirmed => 'ยืนยันแล้ว',
            self::Rejected => 'ไม่ผ่านการพิจารณา',
            self::Withdrawn => 'ผู้สมัครยกเลิก',
            self::Expired => 'เลยกำหนดชำระ',
            self::Cancelled => 'ทีมงานยกเลิก',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Submitted => 'warning',
            self::Waitlisted => 'info',
            self::Approved => 'primary',
            self::Confirmed => 'success',
            self::Rejected, self::Cancelled => 'danger',
            self::Withdrawn, self::Expired => 'gray',
        };
    }

    /** ใบที่ยังไม่จบ (ผู้สมัครหนึ่งคนมีได้ใบเดียวต่อประเภทต่องาน) */
    public static function open(): array
    {
        return [self::Submitted->value, self::Waitlisted->value, self::Approved->value, self::Confirmed->value];
    }

    /** ใบที่ได้ที่แล้ว นับในจำนวนรับ */
    public static function holding(): array
    {
        return [self::Approved->value, self::Confirmed->value];
    }

    /** ผู้สมัครถอนเองได้ (ใบที่ชำระแล้วต้องติดต่อทีมงาน) */
    public function withdrawable(): bool
    {
        return in_array($this, [self::Submitted, self::Waitlisted, self::Approved], true);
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
