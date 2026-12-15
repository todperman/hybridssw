<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RaceEntryStatus: string implements HasColor, HasLabel
{
    case PendingPayment = 'pending_payment';
    case Confirmed = 'confirmed';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::PendingPayment => 'รอชำระเงิน',
            self::Confirmed => 'ยืนยันแล้ว',
            self::Expired => 'หมดเวลาชำระ',
            self::Cancelled => 'ยกเลิกแล้ว',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::PendingPayment => 'warning',
            self::Confirmed => 'success',
            self::Expired => 'gray',
            self::Cancelled => 'danger',
        };
    }

    /** ใบสมัครที่ยังถือที่อยู่ (นับในจำนวนรับ) */
    public static function holding(): array
    {
        return [self::PendingPayment->value, self::Confirmed->value];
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
