<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** ประเภทการแข่งรับเพศไหน ประเภทคู่แบบผสมต้องมีชายหนึ่งหญิงหนึ่ง */
enum RaceGenderRule: string implements HasLabel
{
    case Male = 'male';
    case Female = 'female';
    case Mixed = 'mixed';
    case Open = 'open';

    public function label(): string
    {
        return match ($this) {
            self::Male => 'ชาย',
            self::Female => 'หญิง',
            self::Mixed => 'ผสม (ชาย + หญิง)',
            self::Open => 'ไม่จำกัดเพศ',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }

    /**
     * ตรวจเพศของผู้แข่งทั้งทีม คืนข้อความผิดพลาด หรือ null ถ้าผ่าน
     *
     * @param  array<int, string|null>  $genders
     */
    public function violation(array $genders): ?string
    {
        $genders = array_values($genders);

        return match ($this) {
            self::Male => collect($genders)->every(fn ($g) => $g === Gender::Male->value) ? null : 'ประเภทนี้สำหรับผู้ชายทุกคนในทีม',
            self::Female => collect($genders)->every(fn ($g) => $g === Gender::Female->value) ? null : 'ประเภทนี้สำหรับผู้หญิงทุกคนในทีม',
            self::Mixed => (in_array(Gender::Male->value, $genders, true) && in_array(Gender::Female->value, $genders, true))
                ? null : 'ประเภทผสมต้องมีทั้งผู้ชายและผู้หญิงในทีม',
            self::Open => null,
        };
    }
}
