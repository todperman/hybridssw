<?php

namespace App\Support;

use Closure;

/**
 * แปลงการอ่านที่ประตูรวมของสนามเป็นจุดของแต่ละคน: รอบวิ่งที่เท่าไร เข้าและออกสถานีไหน
 *
 * สนามเป็นลู่วน ทุกคนวิ่งผ่าน จุดนับรอบ → ทางเข้าสถานี → ทางออกสถานี → จุดออกตัว ทุกรอบ เครื่องอ่านจึงเห็นการ์ดทุกครั้ง
 * แม้ไม่ได้เข้าสถานี ตัวนี้แยก "วิ่งผ่าน" กับ "เข้าจริง" จากจำนวนรอบ และเติมให้เมื่อเครื่องอ่านพลาดบางครั้ง:
 *
 * - ออกตัว → วิ่งครบ run_laps รอบ → เข้าสถานี → ออก → … → ออกสถานีสุดท้าย → ครบ finish_laps รอบ = เข้าเส้นชัย
 * - ทางเข้านับเมื่อวิ่งครบรอบแล้ว ระหว่างอยู่ในสถานี การ์ดที่ถูกอ่านที่จุดนับรอบซึ่งอยู่ติดกันไม่นับเป็นรอบ
 * - จุดนับรอบอ่านพลาด: เห็นที่ประตูอื่นหลังผ่านจุดออกตัวแล้ว = ผ่านจุดนับรอบมาแน่ นับรอบให้
 * - ทางออกอ่านพลาด: เห็นที่จุดออกตัวแล้วจุดนับรอบ = ออกมาวิ่งแล้ว ถ้าเร็วเกินกว่าจะทำสถานีได้ = วิ่งเกินรอบ ไม่ได้เข้าสถานี
 * - เข้าสถานีทั้งที่นับรอบได้ไม่ครบ: นับให้ตอนออก และบันทึกใน short ให้กรรมการตรวจ (วิ่งไม่ครบหรือการ์ดอ่านพลาด)
 * - ทีมคู่นับแยกคน คนที่การ์ดอ่านพลาดเข้าออกสถานีตามคู่ได้ถ้าเห็นห่างกันไม่เกิน gap
 *
 * แก้ที่นี่แล้วต้องแก้ tools/race-bridge/race_board.py ให้ตรงกัน (RaceFieldBoardTest เทียบให้)
 */
final class RaceLaps
{
    /** อ่านที่ประตูเดิมห่างกันไม่ถึงเท่านี้ = ผ่านครั้งเดียว (100 เมตรเร็วสุดราว 15 วินาที) */
    public const SAME_PASS_MS = 15_000;

    /** หนึ่งรอบช้าสุดที่ยังเป็นการแข่ง นานกว่านี้ในช่วงแรก = เดินวอร์มก่อนออกตัว */
    private const SLOW_LAP_MS = 150_000;

    /** อยู่ในสถานีอย่างน้อยเท่านี้ ทางเข้ากับทางออกอยู่ติดกัน การ์ดจึงถูกอ่านทั้งสองประตูตอนเดินเข้า */
    private const MIN_STATION_MS = 20_000;

    /** กลับมาที่เดิมเร็วกว่านี้หลังผ่านทางเข้าสถานี = วิ่งต่ออีกรอบ ไม่ได้เข้า */
    private const EXTRA_LAP_MS = 60_000;

    /** วิ่งผ่านทางเข้าถึงจุดออกตัวใช้เวลาไม่เกินนี้ นานกว่านี้ = เข้าสถานีแล้ว การ์ดถูกอ่านจากในเลนที่อยู่ใกล้จุดออกตัว */
    private const PASS_BY_MS = 30_000;

    /** @var array<int|string, object> */
    private array $people = [];

    /** @var array<int, int> ช่วงวิ่งที่ => จำนวนรอบที่นับได้ เฉพาะช่วงที่ไม่ครบ */
    private array $short = [];

    private function __construct(
        private readonly int $stations,
        private readonly int $laps,
        private readonly int $final,
        private readonly bool $counting,
        private readonly int $gap,
    ) {}

    /**
     * @param  list<array{0: int, 1: string, 2: ?int, 3: ?int}>  $events  [เวลา, ประตู, Minor, ลำดับเจ้าของการ์ด] เรียงตามเวลา
     * @param  Closure(?int, int): ?int  $who  การ์ดใบนี้เป็นของใครในทีม
     * @param  bool  $counting  มีจุดนับรอบ ไม่มี = เชื่อทางเข้าออกตามลำดับ
     * @return array{0: list<array{0: int, 1: string, 2: ?int, 3: ?int}>, 1: array<int, int>}
     */
    public static function place(array $events, Closure $who, int $stations, int $laps, int $final, bool $counting, int $gap): array
    {
        $self = new self($stations, $laps, $final, $counting, $gap);

        foreach ($events as $e) {
            $self->read($self->person($who($e[2], $e[0]) ?? ''), $e);
        }

        $placed = array_merge(...array_map(fn (object $p) => $p->events, array_values($self->people)));
        usort($placed, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return [$placed, $self->short];
    }

    public static function code(int $leg, int $lap): string
    {
        return "R{$leg}-L{$lap}";
    }

    /** @return ?array{leg: int, lap: int} */
    public static function parse(string $code): ?array
    {
        return preg_match('/^R(\d+)-L(\d+)$/', $code, $m) ? ['leg' => (int) $m[1], 'lap' => (int) $m[2]] : null;
    }

    /**
     * ลำดับของทุกจุดรวมรอบวิ่ง รอบวิ่งอยู่ระหว่างจุดก่อนหน้ากับจุดถัดไป
     *
     * @param  array<string, int>  $order
     * @return array<string, int|float>
     */
    public static function order(array $order, int $stations, int $laps, int $final): array
    {
        for ($leg = 1; $leg <= $stations + 1; $leg++) {
            $of = $leg > $stations ? $final : $laps;
            $from = $order[$leg === 1 ? RaceCourse::START : 'ST'.($leg - 1).'-OUT'];

            for ($lap = 1; $lap <= $of; $lap++) {
                $order[self::code($leg, $lap)] = $from + $lap / ($of + 1);
            }
        }

        return $order;
    }

    private function person(int|string $key): object
    {
        return $this->people[$key] ??= (object) [
            'started' => false, 'done' => false, 'leg' => 1, 'laps' => 0,
            'in' => null,       // เข้าสถานีเมื่อ
            'back' => false,    // เห็นที่จุดออกตัวหลังเข้าสถานี
            'half' => false,    // ผ่านจุดออกตัวแล้ว ยังไม่เห็นที่จุดนับรอบ
            'startAt' => null, 'lapAt' => null, 'legAt' => null, 'outAt' => null,
            'full' => null,     // ผ่านจุดนับรอบครั้งล่าสุดที่ครบรอบแล้ว
            'pass' => null, 'left' => null, // เห็นที่ทางเข้า/ทางออกแต่ยังไม่นับ
            'events' => [],
        ];
    }

    private function read(object $p, array $e): void
    {
        if (! $p->done) {
            match ($e[1]) {
                RaceCourse::START, RaceCourse::SHARED => $this->atStart($p, $e),
                RaceCourse::LAP => $this->atLap($p, $e),
                RaceCourse::ZONE_IN => $this->atEntrance($p, $e),
                RaceCourse::ZONE_OUT => $this->atExit($p, $e),
                // มีจุดนับรอบ เส้นชัยคือรอบสุดท้าย เครื่องอ่านอื่นบนลู่เห็นการ์ดทุกรอบจึงใช้ไม่ได้
                default => $this->counting ? null : $p->events[] = $e,
            };
        }
    }

    private function atStart(object $p, array $e): void
    {
        $at = $e[0];

        if (! $this->counting) {
            $p->events[] = $e;

            if ($p->leg === 1 && $p->in === null) {
                $p->legAt = $p->full = $at;
            }

            return;
        }

        if ($p->in !== null) {
            $p->back = true;

            return;
        }

        if ($p->pass !== null && $at - $p->pass[0] > self::PASS_BY_MS) {
            return;
        }

        $idle = $at - max($p->startAt ?? 0, $p->lapAt ?? 0) > self::SLOW_LAP_MS;

        if (! $p->started || ($p->leg === 1 && ($p->laps === 0 || $idle))) {
            // ออกตัว หรือกลับมาเข้าแถวใหม่หลังเดินวอร์ม
            $p->events = $p->laps > 0 ? [] : $p->events;
            $p->started = true;
            $p->laps = 0;
            $p->lapAt = $p->full = null;
            $this->emit($p, $e, RaceCourse::START);
        } elseif ($p->half && $at - $p->startAt >= self::SAME_PASS_MS) {
            $this->lap($p, $e);
        }

        $p->half = true;
        $p->startAt = $at;
        $p->pass = $p->left = null;
    }

    private function atLap(object $p, array $e): void
    {
        $at = $e[0];

        if (! $p->started) {
            return;
        }

        if ($p->in !== null) {
            if (! $p->back) {
                return;
            }

            if ($at - $p->in < self::EXTRA_LAP_MS) {
                $p->events = array_values(array_filter($p->events, fn (array $x) => $x[1] !== "ST{$p->leg}-IN"));
                $p->in = null;
                $p->back = false;
            } else {
                $this->leave($p, $e, seen: false);
            }
        } elseif ($p->lapAt !== null && $at - $p->lapAt < self::SAME_PASS_MS) {
            $p->lapAt = $at;

            return;
        } elseif ($p->leg === 1 && $p->laps === 0 && $at - $p->startAt > self::SLOW_LAP_MS) {
            // ผ่านจุดออกตัวไว้นานแล้ว ยังไม่ได้ออกตัวจริง
            $p->started = false;
            $p->events = [];

            return;
        } elseif ($p->laps >= $this->need($p) && ! $p->half) {
            // ครบรอบแล้วและยังไม่ผ่านจุดออกตัวอีก = อยู่ในสถานีใกล้จุดนับรอบ
            $p->lapAt = $at;

            return;
        }

        if (! $p->done) {
            $this->lap($p, $e);
        }

        $p->lapAt = $at;
        $p->half = false;
        $p->pass = $p->left = null;
    }

    private function atEntrance(object $p, array $e): void
    {
        // ครบรอบแล้วต้องเข้าสถานีทันที เห็นที่ทางเข้าหลังจากนั้นนาน = กำลังเดินออก (ตอนเข้าอ่านพลาด)
        $leaving = $this->counting && $p->started && $p->laps >= $this->need($p) && $e[0] - $p->full >= self::MIN_STATION_MS;

        if ($p->in !== null || $leaving || ! $this->arrive($p, $e)) {
            return;
        }

        if ($p->leg <= $this->stations && ($this->counting ? $p->laps >= $this->need($p) : $p->legAt === null || $e[0] - $p->legAt >= self::MIN_STATION_MS)) {
            $this->enter($p, $e);

            return;
        }

        foreach ($this->people as $other) {
            if ($other->in !== null && $other->leg >= $p->leg && $this->gap >= $e[0] - $other->in) {
                $p->leg = $other->leg;
                $this->enter($p, $e);

                return;
            }
        }

        $p->pass ??= $e;
    }

    private function atExit(object $p, array $e): void
    {
        $at = $e[0];

        if ($this->counting && ! $p->started) {
            return;
        }

        foreach ($this->people as $other) {
            if ($other->outAt !== null && $other->leg > $p->leg && $at - $other->outAt <= $this->gap) {
                $p->leg = $other->leg - 1;
                $this->leave($p, $e);

                return;
            }
        }

        if ($p->in !== null) {
            if ($at - $p->in >= self::MIN_STATION_MS) {
                $this->leave($p, $e);
            }

            return;
        }

        $short = $p->laps < $this->need($p);
        $from = $short ? $p->pass[0] ?? null : $p->full;

        // อยู่แถวนี้มานานพอโดยไม่ได้วิ่งต่อ = เข้าสถานีไปแล้ว
        if ($p->leg > $this->stations || $from === null || $at - $from < ($short ? self::EXTRA_LAP_MS : self::MIN_STATION_MS) || ($short && $p->half)) {
            if ($this->arrive($p, $e)) {
                $p->left = $e;
            }

            return;
        }

        if ($p->pass !== null && $at - $p->pass[0] >= self::MIN_STATION_MS) {
            $this->emit($p, $p->pass, "ST{$p->leg}-IN");
        }

        if ($short) {
            $this->short[$p->leg] = max($this->short[$p->leg] ?? 0, $p->laps);
        }

        $this->leave($p, $e);
    }

    /** มาถึงประตูสถานีระหว่างวิ่ง: ผ่านจุดออกตัวมาแล้วแปลว่าผ่านจุดนับรอบมาด้วยแม้เครื่องไม่เห็น */
    private function arrive(object $p, array $e): bool
    {
        if ($this->counting && ! $p->started) {
            return false;
        }

        if ($p->half) {
            $since = $e[0] - $p->startAt;

            if ($since < self::SAME_PASS_MS || $since > self::SLOW_LAP_MS) {
                return false;
            }

            $this->lap($p, $e);
            $p->half = false;
            $p->pass = $p->left = null;
        } elseif ($last = $p->pass ?? $p->left) {
            // วนกลับมาที่ประตูสถานีอีกครั้ง จุดออกตัวและจุดนับรอบพลาดทั้งคู่
            if ($e[0] - $last[0] >= self::SAME_PASS_MS && $e[0] - $last[0] < self::EXTRA_LAP_MS) {
                $this->lap($p, $e);
                $p->pass = $p->left = null;
            }
        }

        return ! $p->done;
    }

    private function enter(object $p, array $e): void
    {
        $this->emit($p, $e, "ST{$p->leg}-IN");
        $p->in = $e[0];
        $p->back = false;
        $p->pass = $p->left = null;

        foreach ($this->people as $other) {
            if ($other->pass !== null && $other->in === null && $other->leg <= $p->leg && $e[0] - $other->pass[0] < self::SAME_PASS_MS) {
                $other->leg = $p->leg;
                $this->enter($other, $other->pass);
            }
        }
    }

    private function leave(object $p, array $e, bool $seen = true): void
    {
        if ($seen) {
            $this->emit($p, $e, "ST{$p->leg}-OUT");
        }

        $left = $p->leg++;
        $p->laps = 0;
        $p->in = $p->lapAt = $p->pass = $p->left = null;
        $p->half = $p->back = false;
        $p->outAt = $p->legAt = $seen ? $e[0] : null;
        $p->full = $this->counting ? null : $e[0];

        if ($this->counting && $p->leg > $this->stations && $this->final === 0) {
            $this->emit($p, $e, RaceCourse::FINISH);
            $p->done = true;
        }

        foreach ($seen ? $this->people : [] as $other) {
            if ($other->left !== null && $other->leg <= $left && $e[0] - $other->left[0] < self::SAME_PASS_MS) {
                $other->leg = $left;
                $this->leave($other, $other->left);
            }
        }
    }

    private function lap(object $p, array $e): void
    {
        $p->laps++;
        $need = $this->need($p);

        if ($p->leg <= $this->stations && $p->laps === 2 * $need) {
            // วิ่งครบอีกหนึ่งช่วงโดยไม่เคยเห็นที่ประตูสถานีเลย สถานีก่อนหน้านี้อ่านพลาดทั้งเข้าและออก
            $p->leg++;
            $p->laps = $need;
            $need = $this->need($p);
        }

        if ($p->leg > $this->stations && $p->laps >= $need) {
            $this->emit($p, $e, RaceCourse::FINISH);
            $p->done = true;
        } elseif ($p->laps <= $need) {
            $this->emit($p, $e, self::code($p->leg, $p->laps));
        }

        $p->full = $p->laps >= $need ? $e[0] : null;
    }

    private function need(object $p): int
    {
        return ! $this->counting ? 0 : ($p->leg > $this->stations ? $this->final : $this->laps);
    }

    private function emit(object $p, array $e, string $code): void
    {
        $p->events[] = [$e[0], $code, $e[2], $e[3]];
    }
}
