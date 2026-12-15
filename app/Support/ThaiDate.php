<?php

namespace App\Support;

use Carbon\CarbonInterface;

/** วันที่แบบไทยสำหรับหน้าสาธารณะของงานแข่ง: เดือนภาษาไทยและปี พ.ศ. */
class ThaiDate
{
    public const MONTHS = ['มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'];

    public const SHORT = ['ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];

    public const DAYS = ['อาทิตย์', 'จันทร์', 'อังคาร', 'พุธ', 'พฤหัสบดี', 'ศุกร์', 'เสาร์'];

    /** เสาร์ 14 มีนาคม 2570 */
    public static function long(?CarbonInterface $date, bool $weekday = true): string
    {
        if (! $date) {
            return '';
        }

        return ($weekday ? self::DAYS[$date->dayOfWeek].' ' : '').$date->day.' '.self::MONTHS[$date->month - 1].' '.($date->year + 543);
    }

    /** 14 มี.ค. 70 */
    public static function short(?CarbonInterface $date): string
    {
        return $date ? $date->day.' '.self::SHORT[$date->month - 1].' '.substr((string) ($date->year + 543), -2) : '';
    }

    /** 16 ธันวาคม 2569 เวลา 14:05:09 น. (ใช้ในเอกสารที่เซ็น ต้องระบุถึงวินาที) */
    public static function longTime(?CarbonInterface $date): string
    {
        return $date ? self::long($date, false).' เวลา '.$date->format('H:i:s').' น.' : '';
    }

    /** 14 มี.ค. 70 · 18:00 น. */
    public static function shortTime(?CarbonInterface $date): string
    {
        return $date ? self::short($date).' · '.$date->format('H:i').' น.' : '';
    }
}
