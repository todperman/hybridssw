<?php

namespace App\Support;

use App\Models\Race;

/**
 * จุดจับเวลาของสนาม สร้างจากรายการสถานีของงาน
 *
 * START → ST1-IN → ST1-OUT → … → STn-IN → STn-OUT → FINISH
 * ตรงกับประตูในแผนผังของ Race server (แต่ละสถานีมีเครื่องอ่าน IN-A IN-B OUT-A OUT-B)
 * เลน A/B เป็นแค่เครื่องอ่าน ส่งเข้ามาในช่อง reader ส่วน checkpoint ใช้รหัสด้านบน
 * รหัสอื่นที่ Race server ส่งมา (เช่นประตูเข้าออกโซน) เก็บไว้ได้ แต่ไม่ใช้นับความคืบหน้า
 */
final class RaceCourse
{
    public const START = 'START';

    public const FINISH = 'FINISH';

    /** รหัสจุดที่รับได้: ตัวพิมพ์ใหญ่ ตัวเลข ขีดกลาง ขีดล่าง ไม่เกิน 32 ตัว */
    public const CODE_PATTERN = '/^[A-Z0-9][A-Z0-9_-]{0,31}$/';

    /** @return list<array{code: string, kind: string, label: string, station: ?string, order: int}> */
    public static function checkpoints(Race $race): array
    {
        $list = [['code' => self::START, 'kind' => 'start', 'label' => 'ออกตัว', 'station' => null]];

        foreach ($race->stationList() as $i => $s) {
            $n = $i + 1;
            $list[] = ['code' => "ST{$n}-IN", 'kind' => 'in', 'label' => 'เข้า '.$s['name'], 'station' => $s['name']];
            $list[] = ['code' => "ST{$n}-OUT", 'kind' => 'out', 'label' => 'ออก '.$s['name'], 'station' => $s['name']];
        }

        $list[] = ['code' => self::FINISH, 'kind' => 'finish', 'label' => 'เข้าเส้นชัย', 'station' => null];

        return array_map(fn (array $c, int $i) => $c + ['order' => $i], $list, array_keys($list));
    }

    /**
     * ช่วงเวลาที่แสดงในผล: วิ่งก่อนสถานีที่ n สถานีที่ n แล้วช่วงสุดท้ายถึงเส้นชัย
     *
     * @return list<array{key: string, label: string, kind: string, from: string, to: string}>
     */
    public static function segments(Race $race): array
    {
        $segments = [];
        $previous = self::START;

        foreach ($race->stationList() as $i => $s) {
            $n = $i + 1;
            $segments[] = ['key' => "run{$n}", 'label' => 'วิ่ง '.$n, 'kind' => 'run', 'from' => $previous, 'to' => "ST{$n}-IN"];
            $segments[] = ['key' => "st{$n}", 'label' => $s['name'], 'kind' => 'station', 'from' => "ST{$n}-IN", 'to' => "ST{$n}-OUT"];
            $previous = "ST{$n}-OUT";
        }

        $segments[] = ['key' => 'finish', 'label' => 'วิ่งเข้าเส้นชัย', 'kind' => 'run', 'from' => $previous, 'to' => self::FINISH];

        return $segments;
    }

    /** เวลาแบบผลแข่ง: 1:05:32 หรือ 58:12 (ปัดลงเป็นวินาที) */
    public static function clock(?int $ms): string
    {
        if ($ms === null) {
            return '–';
        }

        $s = intdiv(max(0, $ms), 1000);
        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);

        return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s % 60) : sprintf('%d:%02d', $m, $s % 60);
    }
}
