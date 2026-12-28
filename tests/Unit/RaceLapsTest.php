<?php

namespace Tests\Unit;

use App\Support\RaceCourse;
use App\Support\RaceLaps;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * สนามจำลองตามผังจริง: ลู่วน 100 เมตร จุดนับรอบ → ทางเข้า → ทางออก → จุดออกตัว อยู่ติดลู่ทั้งหมด
 * การ์ดจึงถูกอ่านทุกประตูทุกรอบ รวมทั้งตอนเดินผ่านจุดนับรอบไปสถานีล่าง
 */
class RaceLapsTest extends TestCase
{
    private const LAP_S = 32;

    /** จุดนับรอบ → ทางเข้า → ทางออก → จุดออกตัว ห่างกันกี่วินาทีเมื่อวิ่ง */
    private const TO_IN = 3;

    private const TO_OUT = 4;

    private const TO_START = 10;

    /** สถานีที่ปากเลนอยู่ใกล้จุดนับรอบ */
    private const NEAR_LAP = [4, 6, 7];

    /**
     * @param  callable(string $gate, int $leg, int $lap): bool  $miss  เครื่องอ่านพลาดครั้งนี้ไหม (lap 0 = เข้าหรือออกจริง)
     * @param  array<int, int>  $run  ช่วงที่ => จำนวนรอบที่วิ่งจริง (ปกติ 5)
     * @return array{0: list<array{0: int, 1: string, 2: ?int, 3: ?int}>, 1: array<string, int>} การอ่าน และเวลาจริงของแต่ละจุด
     */
    private function race(callable $miss, array $run = [], int $stationS = 90, int $minor = 1001, int $from = 0): array
    {
        $reads = $truth = [];
        $t = 1_000_000 + $from;
        $see = function (string $gate, int $at, int $leg, int $lap) use (&$reads, $miss, $minor) {
            $miss($gate, $leg, $lap) || $reads[] = [$at * 1000, $gate, $minor, 0];
        };

        $truth['START'] = $t;
        $see('START', $t, 1, 0);

        for ($leg = 1; $leg <= 9; $leg++) {
            // ออกตัวหรือออกจากสถานีแล้ววิ่งไปถึงจุดนับรอบ
            $t += self::LAP_S - ($leg === 1 ? self::TO_START : self::TO_OUT);
            $laps = $run[$leg] ?? 5;

            if ($leg > 1) {
                $see('START', $t - self::LAP_S + self::TO_START, $leg, 99);
            }

            for ($lap = 1; $lap <= $laps; $lap++) {
                $see('LAP', $t, $leg, $lap);

                if ($lap < $laps) {
                    $see('STATION-IN', $t + self::TO_IN, $leg, $lap);
                    $see('STATION-OUT', $t + self::TO_OUT, $leg, $lap);
                    $see('START', $t + self::TO_START, $leg, $lap);
                    $t += self::LAP_S;
                }
            }

            if ($leg === 9) {
                $truth['FINISH'] = $t;
                break;
            }

            $t += self::TO_IN;
            $truth["ST{$leg}-IN"] = $t;
            $see('STATION-IN', $t, $leg, 0);
            $see('STATION-OUT', $t + 1, $leg, 100);

            if (in_array($leg, self::NEAR_LAP, true)) {
                foreach ([6, 30, 50, $stationS - 5] as $n) {
                    $see('LAP', $t + $n, $leg, 100);
                }
            } elseif ($leg <= 3) {
                $see('START', $t + 40, $leg, 100);
            }

            $t += $stationS;
            $see('STATION-IN', $t - 1, $leg, 101);
            $truth["ST{$leg}-OUT"] = $t;
            $see('STATION-OUT', $t, $leg, 0);
        }

        return [$reads, $truth];
    }

    /** @return array{0: array<string, int>, 1: array<int, int>} เวลาครั้งแรกของแต่ละจุดเป็นวินาที และช่วงที่รอบไม่ครบ */
    private function place(array $reads, ?callable $who = null, int $final = 5): array
    {
        usort($reads, fn ($a, $b) => $a[0] <=> $b[0]);
        [$events, $short] = RaceLaps::place($reads, $who ?? fn () => null, 8, 5, $final, true, 60_000);
        $times = [];

        foreach ($events as [$at, $code]) {
            $code === 'START' ? $times[$code] = intdiv($at, 1000) : $times[$code] ??= intdiv($at, 1000);
        }

        return [$times, $short];
    }

    private function points(array $times): array
    {
        $times = array_filter($times, fn (string $code) => RaceLaps::parse($code) === null, ARRAY_FILTER_USE_KEY);
        asort($times);

        return $times;
    }

    #[Test]
    public function running_past_the_station_gates_is_not_entering_a_station(): void
    {
        [$reads, $truth] = $this->race(fn () => false);
        [$times, $short] = $this->place($reads);

        $this->assertSame($truth, $this->points($times), 'ทุกจุดตรงเวลาจริง แม้ถูกอ่านทุกประตูทุกรอบ');
        $this->assertSame([], $short);
        $this->assertSame(8 * 5 + 4, count($times) - count($truth), 'รอบสุดท้ายของช่วงสุดท้ายคือเส้นชัย');
    }

    #[Test]
    public function one_missed_read_anywhere_never_loses_a_station_or_the_finish(): void
    {
        [$all, $truth] = $this->race(fn () => false);

        foreach (array_keys($all) as $gone) {
            [$at, $gate] = $all[$gone];
            [$times, $short] = $this->place(array_values(array_diff_key($all, [$gone => 1])));
            $why = "พลาด {$gate} ที่ ".($at / 1000 - 1_000_000).' วินาที';
            $lost = array_search(intdiv($at, 1000), $truth, true);

            if ($lost === 'START') {
                continue; // ไม่เห็นออกตัว: ดูเทสต์ถัดไป
            }

            if ($lost === 'FINISH') {
                $this->assertSame(array_diff_key($truth, ['FINISH' => 1]), $this->points($times), $why);

                continue;
            }

            // เวลาของจุดที่พลาดว่างไว้ (หรือประมาณจากตอนเดินเข้า) จุดอื่นถูกทั้งหมด
            $this->assertSame(array_diff_key($truth, [$lost => 1]), array_diff_key($this->points($times), [$lost => 1]), $why);
            $this->assertSame([], $short, $why);
        }
    }

    #[Test]
    public function a_missed_start_is_flagged_instead_of_silently_wrong(): void
    {
        [$reads, $truth] = $this->race(fn (string $gate, int $leg, int $lap) => $gate === 'START' && $leg === 1 && $lap === 0);
        [$times, $short] = $this->place($reads);

        $this->assertGreaterThan($truth['START'], $times['START']);
        $this->assertSame([1 => 4], $short, 'นับได้ 4 รอบในช่วงแรก ทีมงานเห็นว่าต้องตรวจ');
        $this->assertSame($truth['FINISH'], $times['FINISH']);
    }

    #[Test]
    public function running_too_few_laps_is_flagged_and_too_many_is_not_a_station(): void
    {
        [$reads, $truth] = $this->race(fn () => false, [3 => 4, 5 => 6]);
        [$times, $short] = $this->place($reads);

        $this->assertSame($truth, $this->points($times));
        $this->assertSame([3 => 4], $short);
    }

    #[Test]
    public function walking_around_before_the_start_does_not_count(): void
    {
        [$reads, $truth] = $this->race(fn () => false);
        $warm = array_map(fn (array $r) => [(1_000_000 + $r[0]) * 1000, $r[1], 1001, 0], [
            [-3000, 'LAP'], [-2990, 'STATION-IN'], [-2900, 'START'], [-2600, 'LAP'], [-1500, 'START'], [-1450, 'LAP'], [-1440, 'STATION-OUT'], [-1420, 'START'], [-300, 'LAP'],
        ]);
        [$times, $short] = $this->place([...$warm, ...$reads]);

        $this->assertSame($truth, $this->points($times));
        $this->assertSame([], $short);
    }

    #[Test]
    public function the_race_can_end_right_after_the_last_station(): void
    {
        [$reads, $truth] = $this->race(fn () => false);
        $times = $this->points($this->place($reads, final: 0)[0]);

        $this->assertSame($truth['ST8-OUT'], $times['FINISH']);
    }

    #[Test]
    public function partners_help_each_other_when_a_card_is_missed(): void
    {
        // คนที่สองตามหลัง 2 วินาที รอบที่ 5 ก่อนสถานี 2 อ่านพลาดทั้งจุดนับรอบและจุดออกตัว
        [$a, $truth] = $this->race(fn () => false);
        [$b] = $this->race(fn (string $gate, int $leg, int $lap) => $leg === 2 && (($gate === 'LAP' && $lap === 5) || ($gate === 'START' && $lap === 4)), minor: 1002, from: 2);
        $reads = [...$a, ...$b];
        usort($reads, fn ($x, $y) => $x[0] <=> $y[0]);
        [$events, $short] = RaceLaps::place($reads, fn (?int $minor) => $minor, 8, 5, 5, true, 60_000);
        $second = collect($events)->where(2, 1002)->mapWithKeys(fn (array $e) => [$e[1] => intdiv($e[0], 1000)])->all();

        $this->assertSame([], $short);
        $this->assertSame(array_map(fn (int $t) => $t + 2, $truth), array_intersect_key($second, $truth));
    }

    #[Test]
    public function a_whole_field_with_unreliable_readers_still_ranks(): void
    {
        mt_srand(9012027);
        $right = 0;

        for ($n = 1; $n <= 400; $n++) {
            [$reads, $truth] = $this->race(fn (string $gate, int $leg, int $lap) => ! ($gate === 'START' && $leg === 1 && $lap === 0) && ! ($gate === 'LAP' && $leg === 9 && $lap === 5) && mt_rand(1, 100) <= 5, stationS: mt_rand(45, 240));
            [$times] = $this->place($reads);
            $ok = ($times['FINISH'] ?? null) === $truth['FINISH'] && $times['START'] === $truth['START'];
            $right += $ok ? 1 : 0;
            // เวลาที่ได้ต้องถูก ไม่อย่างนั้นต้องไม่มีเวลาให้เจ้าหน้าที่ใส่เอง ห้ามขึ้นเวลาผิดเงียบ ๆ
            $this->assertContains($times['FINISH'] ?? null, [$truth['FINISH'], null], "ใบที่ {$n}");
        }

        $this->assertGreaterThanOrEqual(392, $right, 'อ่านพลาด 5% ทุกประตู');
    }

    #[Test]
    public function without_a_lap_reader_the_gates_are_taken_in_order(): void
    {
        $reads = array_map(fn (array $r) => [$r[0] * 1000, $r[1], 7, 0], [[100, RaceCourse::START], [300, 'STATION-IN'], [301, 'STATION-OUT'], [400, 'STATION-OUT'], [401, 'STATION-IN'], [600, 'STATION-IN'], [700, 'STATION-OUT'], [900, 'FINISH']]);
        [$events] = RaceLaps::place($reads, fn () => null, 8, 5, 5, false, 60_000);

        $this->assertSame([[100, 'START'], [300, 'ST1-IN'], [400, 'ST1-OUT'], [600, 'ST2-IN'], [700, 'ST2-OUT'], [900, 'FINISH']], array_map(fn (array $e) => [intdiv($e[0], 1000), $e[1]], $events));
    }
}
