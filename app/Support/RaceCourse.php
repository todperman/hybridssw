<?php

namespace App\Support;

use App\Models\Race;

/**
 * จุดจับเวลาของสนาม สร้างจากรายการสถานีของงาน
 *
 * START → ST1-IN → ST1-OUT → … → STn-IN → STn-OUT → FINISH
 * ตรงกับประตูในแผนผังของ Race server (แต่ละสถานีมีเครื่องอ่าน IN-A IN-B OUT-A OUT-B)
 * เลน A/B เป็นแค่เครื่องอ่าน ส่งเข้ามาในช่อง reader ส่วน checkpoint ใช้รหัสด้านบน
 * ไม่ส่ง checkpoint ก็ได้ เว็บดูจาก Reader ID ว่าอยู่จุดไหน (race_readers ทีมงานจับคู่ในหลังบ้าน)
 * รหัสอื่นที่ Race server ส่งมา (เช่นประตูเข้าออกโซน) เก็บไว้ได้ แต่ไม่ใช้นับความคืบหน้า
 */
final class RaceCourse
{
    public const START = 'START';

    public const FINISH = 'FINISH';

    /** ประตูเดียวใช้ทั้งออกตัวและเส้นชัย: ก่อนเข้าสถานีแรกคือออกตัว หลังออกสถานีสุดท้ายคือเส้นชัย */
    public const SHARED = 'START-FINISH';

    /** ประตูที่ใช้ร่วมกันทุกสถานี ระบบรู้ว่าเป็นรอบหรือสถานีไหนจากลำดับที่ผ่าน (RaceLaps) */
    public const LAP = 'LAP';

    public const ZONE_IN = 'STATION-IN';

    public const ZONE_OUT = 'STATION-OUT';

    public const ZONE = [self::LAP, self::ZONE_IN, self::ZONE_OUT];

    /** เครื่องอ่านที่โต๊ะลงทะเบียนการ์ด ไม่ใช่จุดจับเวลา */
    public const DESK = 'DESK';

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
     * จุดที่เลือกให้เครื่องอ่านได้ในหลังบ้าน
     *
     * @return array<string, array<string, string>>
     */
    public static function readerPoints(Race $race): array
    {
        $stations = [];

        foreach ($race->stationList() as $i => $s) {
            $n = $i + 1;
            $stations["ST{$n}-IN"] = "สถานี {$n} {$s['name']} · เข้า";
            $stations["ST{$n}-OUT"] = "สถานี {$n} {$s['name']} · ออก";
        }

        return [
            'ออกตัวและเส้นชัย' => [
                self::SHARED => 'ออกตัวและเส้นชัย (ประตูเดียวกัน)',
                self::START => 'ออกตัวอย่างเดียว',
                self::FINISH => 'เส้นชัยอย่างเดียว',
            ],
            'ประตูที่ใช้ร่วมทุกสถานี' => [
                self::LAP => 'จุดนับรอบวิ่ง',
                self::ZONE_IN => 'ทางเข้าสถานี (ทุกสถานี)',
                self::ZONE_OUT => 'ทางออกสถานี (ทุกสถานี)',
            ],
            'เฉพาะสถานี' => $stations,
            'อื่น ๆ' => [self::DESK => 'โต๊ะลงทะเบียนการ์ด (ไม่จับเวลา)'],
        ];
    }

    public static function pointLabel(Race $race, ?string $code): ?string
    {
        return $code === null ? null : (array_merge(...array_values(self::readerPoints($race)))[$code] ?? $code);
    }

    /**
     * เดาจุดจากชื่อเครื่องที่บอกจุดอยู่แล้ว เช่น ST3-IN-B หรือ START-A (ตัวท้าย A/B คือเลน)
     * ชื่ออย่าง A1 หรือ B2 บอกจุดไม่ได้ ให้ทีมงานเลือกเอง
     */
    public static function guessPoint(Race $race, string $reader): ?string
    {
        $code = preg_replace('/[-_][A-Z]$/', '', strtoupper(trim($reader)));

        return array_key_exists($code, array_merge(...array_values(self::readerPoints($race)))) ? $code : null;
    }

    /**
     * ช่วงเวลาตามจุดที่มีเครื่องอ่านจริงเท่านั้น สถานีที่ไม่มีเครื่องอ่านรวมอยู่ในช่วงเดียวกัน
     * เช่น มีเครื่องอ่านที่สถานี 1 กับ 4: วิ่ง 1 → SkiErg → วิ่ง 2–4 + สถานี 2–3 → Burpee Broad Jump → …
     *
     * @param  list<string>  $timed  รหัสจุดที่จับเวลา
     * @return list<array{key: string, label: string, kind: string, from: string, to: string}>
     */
    public static function timedSegments(Race $race, array $timed): array
    {
        $timed = array_flip([self::START, ...$timed, self::FINISH]);
        $merged = [];
        $open = null;

        foreach (self::segments($race) as $seg) {
            $open ??= ['from' => $seg['from'], 'parts' => []];
            $open['parts'][] = $seg;

            if (isset($timed[$seg['to']])) {
                $merged[] = $open + ['to' => $seg['to']];
                $open = null;
            }
        }

        $range = fn (array $n) => count($n) > 1 ? min($n).'–'.max($n) : (string) $n[0];

        return array_map(function (array $m) use ($range) {
            if (count($m['parts']) === 1) {
                return $m['parts'][0];
            }

            $runs = $stations = [];

            foreach ($m['parts'] as $p) {
                if (preg_match('/^(run|st)(\d+)$/', $p['key'], $k)) {
                    $k[1] === 'run' ? $runs[] = (int) $k[2] : $stations[] = (int) $k[2];
                }
            }

            return [
                'key' => $m['parts'][0]['key'].'-'.end($m['parts'])['key'],
                'label' => implode(' + ', array_filter([
                    $runs ? 'วิ่ง '.$range($runs) : null,
                    $stations ? 'สถานี '.$range($stations) : null,
                    end($m['parts'])['key'] === 'finish' ? 'เข้าเส้นชัย' : null,
                ])),
                'kind' => 'run',
                'from' => $m['from'],
                'to' => $m['to'],
            ];
        }, $merged);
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
