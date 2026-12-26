<?php

namespace App\Support;

use App\Models\Race;
use App\Models\RaceCard;
use App\Models\RaceEntry;
use App\Models\RacePassing;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * แปลงการอ่านการ์ดทั้งหมดของงานเป็น "ใครผ่านจุดไหนเมื่อไร"
 *
 * 1. หาว่าการ์ดเป็นของใบไหน: Minor ที่ลงทะเบียนไว้ในเวลานั้น → ไม่มีก็ดู BIB ที่ส่งมา
 *    งานที่ยังไม่ลงทะเบียนการ์ดเลยถือว่า Minor = BIB พอเริ่มลงทะเบียนแล้ว Minor ที่ไม่อยู่ในทะเบียน
 *    จะไม่ถูกเดาเป็นใคร แต่ขึ้นเตือนในแดชบอร์ดแทน
 *    การ์ดใช้วนได้: แต่ละคนเป็นเจ้าของเฉพาะช่วงของตัวเอง ตั้งแต่ลงทะเบียนจนคืนหรือจนมีคนใหม่รับต่อ
 * 2. หาว่าเป็นจุดไหน: รหัสจุดที่ส่งมา → ไม่มีก็ดูจุดของเครื่องอ่าน (แก้การจับคู่แล้วผลเปลี่ยนตามย้อนหลัง)
 * 3. ออกตัว = ครั้งสุดท้ายที่ประตูออกตัวก่อนผ่านจุดอื่น จุดอื่นใช้ครั้งแรกหลังออกตัว
 *    ประตูร่วมนับเป็นเส้นชัยเมื่อผ่านจุดสุดท้ายที่มีเครื่องอ่านแล้วเท่านั้น
 *    เครื่องอ่านเส้นชัยที่เห็นการ์ดก่อนเข้าสถานีแรก (โต๊ะแจกการ์ดอยู่ใกล้เส้นชัย) ไม่นับ
 * 4. ทีมคู่หยุดเวลาเมื่อคนที่สองเข้าเส้นชัย (เจ้าของงานเลือก 25 ธ.ค. 2569) จุดอื่นใช้คนแรกที่ผ่าน
 *    แยกคนได้เมื่อสองคนถือการ์ดคนละ Minor เท่านั้น การ์ดคนที่สองอ่านไม่ติดให้เจ้าหน้าที่ใส่เวลาเองได้
 * 5. การ์ดที่ถูกอ่านในสนามต่อ หลังเจ้าของเข้าเส้นชัยหรือคืนแล้ว = น่าจะแจกให้คนใหม่ก่อนลงทะเบียน (handovers)
 *    เก็บเวลาที่ผ่านจุดออกตัวไว้ให้เจ้าหน้าที่เลือก ระบบไม่เดาว่าครั้งไหนคือออกตัวจริง
 *
 * ผลเก็บใน cache ตาม "เวอร์ชัน" ของข้อมูล คนเปิดหน้าผลสดพร้อมกันกี่คนก็คำนวณครั้งเดียวต่อข้อมูลหนึ่งชุด
 */
final class RaceTimeline
{
    /** อ่านที่ประตูเดิมห่างกันไม่เกินนี้ = ยืนอยู่ตรงนั้นครั้งเดียว */
    private const SAME_PASS_MS = 60_000;

    /** ผ่านจุดในสนามตั้งแต่กี่จุดขึ้นไปจึงถือว่ามีคนใส่วิ่งอยู่ (จุดเดียวอาจเป็นคนถือการ์ดเดินผ่าน) */
    private const WORN_POINTS = 2;

    /**
     * entries: เวลาเป็น epoch มิลลิวินาที
     * - finishes = การ์ดแต่ละใบของทีมเข้าเส้นชัยเมื่อไร (คีย์ว่าง = ส่งมาเป็น BIB ของทีม)
     * - partner = เครื่องอ่านเห็นคนแรกเข้าเส้นชัย (at) แต่ยังไม่เห็นคนที่เหลือ
     *
     * @param  array<int, array{start: ?int, times: array<string, int>, finishes: array<int|string, int>, partner: ?array{at: int, athletes: list<int>, manual: ?int}}>  $entries
     * @param  list<string>  $timed  จุดที่จับเวลาจริง (ว่าง = ยังไม่รู้ ใช้ทุกจุด)
     * @param  list<string>  $unknownBibs
     * @param  list<int>  $unknownMinors
     * @param  list<string>  $unmappedReaders
     * @param  list<array{minor: int, previous: int, next: ?int, card: ?int, starts: list<int>, at: int}>  $handovers  previous/next = ใบสมัครก่อนหน้าและใบที่รับต่อ card = แถวทะเบียนของคนที่รับต่อ
     */
    private function __construct(
        public readonly array $entries,
        public readonly array $timed,
        public readonly int $count,
        public readonly array $unknownBibs,
        public readonly array $unknownMinors,
        public readonly array $unmappedReaders,
        public readonly array $handovers,
    ) {}

    /** @param  Collection<int, RaceEntry>  $entries  ใบที่ชำระแล้ว */
    public static function build(Race $race, Collection $entries, bool $rehearsal = false): self
    {
        $bibs = $entries->filter(fn (RaceEntry $e) => filled($e->bib))
            ->mapWithKeys(fn (RaceEntry $e) => ['#'.RaceEntry::bibKey($e->bib) => $e->id])->all();
        $readers = $race->readers()->whereNotNull('checkpoint')->pluck('checkpoint', 'code')->all();
        $from = $race->timingFrom($rehearsal)?->format('Y-m-d H:i:s');
        $order = array_column(RaceCourse::checkpoints($race), 'order', 'code');
        ksort($readers);

        $version = md5(json_encode([
            $bibs, $entries->modelKeys(), $readers, $from, array_keys($order),
            DB::table('race_passings')->where('race_id', $race->id)->max('id'),
            DB::table('race_cards')->where('race_id', $race->id)
                ->selectRaw("count(*) c, bit_xor(crc32(concat_ws('|', id, minor, registered_at, ifnull(counts_from_at, '-'), ifnull(released_at, '-'), ifnull(release_reason, '-')))) h")->first(),
        ]));

        // หนึ่งแถวต่องาน เขียนทับเมื่อข้อมูลเปลี่ยน (ระหว่างแข่งข้อมูลเปลี่ยนทุกวินาที ถ้าแยกคีย์ตามเวอร์ชันตาราง cache จะโตไม่หยุด)
        $key = "race-timeline:{$race->id}".($rehearsal ? ':rehearsal' : '');
        $cached = Cache::get($key);

        if (! is_array($cached) || ($cached['version'] ?? null) !== $version) {
            $cached = ['version' => $version, 'data' => self::compute($race, $bibs, array_flip($entries->modelKeys()), $readers, $order, $from)];
            Cache::put($key, $cached, 3600);
        }

        return new self(...$cached['data']);
    }

    /** @return array<string, mixed> */
    private static function compute(Race $race, array $bibs, array $confirmed, array $readers, array $order, ?string $from): array
    {
        $held = $race->cards()->real()->orderBy('id')
            ->get(['id', 'race_entry_id', 'race_athlete_id', 'minor', 'registered_at', 'counts_from_at', 'released_at', 'release_reason'])
            ->sortBy(fn (RaceCard $c) => [$c->countsFrom()->getTimestamp(), $c->id])->values();
        $cards = $held->map(fn (RaceCard $c) => [$c->minor, $c->race_entry_id, $c->countsFrom()->getTimestamp() * 1000, $c->released_at ? $c->released_at->getTimestamp() * 1000 : null, $c->race_athlete_id]);
        $rows = $held->groupBy('minor')->map->values()->all();
        $teams = $cards->groupBy(1)->map->all()->all();
        $cards = $cards->groupBy(0)->map->all()->all();
        $manual = DB::table('race_passings')->where('race_id', $race->id)->where('event_id', 'like', RacePassing::STAFF_FINISH.'%')
            ->when($from, fn ($q) => $q->where('passed_at', '>=', $from))
            ->pluck('passed_at', 'event_id')
            ->mapWithKeys(fn (string $at, string $id) => [(int) substr($id, strlen(RacePassing::STAFF_FINISH)) => self::ms($at)])->all();
        $usesCards = $race->cards()->exists();
        $events = $unknownBibs = $unknownMinors = $unmapped = $seen = $loose = [];
        $count = 0;

        $passings = DB::table('race_passings')->where('race_id', $race->id)
            ->where('event_id', 'not like', RacePassing::STAFF_FINISH.'%')
            ->when($from, fn ($q) => $q->where('passed_at', '>=', $from))
            ->orderBy('passed_at')->orderBy('id')
            ->select(['bib', 'minor', 'checkpoint', 'reader', 'passed_at'])
            ->cursor();

        foreach ($passings as $p) {
            $count++;
            $code = $p->checkpoint ?? $readers[$p->reader] ?? null;

            if ($code === null) {
                $unmapped[$p->reader ?? '?'] = true;
            } elseif ($code !== RaceCourse::SHARED && isset($order[$code])) {
                $seen[$code] = true;
            }

            $at = self::ms($p->passed_at);
            $turn = $p->minor !== null ? self::turn($cards[$p->minor] ?? [], $at) : null;
            $entry = $turn !== null && self::owns($cards[$p->minor][$turn], $at) ? $cards[$p->minor][$turn][1] : null;
            $bib = $p->bib ?? ($p->minor !== null && ! $usesCards ? (string) $p->minor : null);
            $entry ??= $bib !== null ? ($bibs['#'.RaceEntry::bibKey($bib)] ?? null) : null;

            $onCourse = $code !== null && ($code === RaceCourse::SHARED || isset($order[$code]));

            if ($entry === null) {
                if ($bib !== null) {
                    $unknownBibs[$bib] = true;
                } elseif ($turn === null) {
                    $unknownMinors[$p->minor] = true;
                } elseif ($onCourse && $rows[$p->minor][$turn]->release_reason !== RaceCard::REPLACED) {
                    $loose[$p->minor][$turn][] = [$at, $code];
                }

                continue;
            }

            if ($onCourse && isset($confirmed[$entry])) {
                $events[$entry][] = [$at, $code, $p->minor, $turn];
            }
        }

        // จุดที่จับเวลาจริง: เครื่องอ่านที่จับคู่แล้ว รวมกับรหัสจุดที่ Race server ส่งมาเอง
        $timed = array_keys(array_intersect_key($order, array_flip(array_values($readers)) + $seen));
        $timed = array_values(array_diff($timed, [RaceCourse::START, RaceCourse::FINISH]));

        $entries = collect($events)->map(fn (array $e, int $id) => self::fold($e, $timed, $teams[$id] ?? [], $manual[$id] ?? null))->all();

        // การ์ดที่ยังไม่คืนแต่เจ้าของเข้าเส้นชัยแล้ว อ่านได้อีกก็ไม่ใช่เวลาของเจ้าของเดิม
        foreach ($events as $id => $list) {
            foreach ($list as [$at, $code, $minor, $turn]) {
                if ($turn !== null && $at > ($entries[$id]['finishes'][$minor] ?? PHP_INT_MAX)) {
                    $loose[$minor][$turn][] = [$at, $code];
                }
            }
        }

        return [
            'entries' => $entries,
            'timed' => $readers === [] ? [] : $timed,
            'count' => $count,
            'unknownBibs' => array_map('strval', array_keys($unknownBibs)),
            'unknownMinors' => array_map('intval', array_keys($unknownMinors)),
            'unmappedReaders' => array_map('strval', array_keys($unmapped)),
            'handovers' => self::handovers($loose, $rows, $entries),
        ];
    }

    /**
     * การ์ดที่น่าจะแจกให้คนใหม่ก่อนลงทะเบียน: ไม่มีเจ้าของแล้วแต่ยังผ่านจุดในสนาม
     * หรือคนที่รับต่อมีเวลาในสนามแต่ไม่มีเวลาออกตัว เจ้าหน้าที่ตัดสินแล้ว (counts_from_at) ไม่ขึ้นอีก
     *
     * @param  array<int, array<int, list<array{0: int, 1: string}>>>  $loose  [Minor][ลำดับเจ้าของคนก่อน]
     * @param  array<int, Collection<int, RaceCard>>  $rows
     * @param  array<int, array<string, mixed>>  $entries
     * @return list<array{minor: int, previous: int, next: ?int, card: ?int, starts: list<int>, at: int}>
     */
    private static function handovers(array $loose, array $rows, array $entries): array
    {
        $found = [];
        $gate = [RaceCourse::START => true, RaceCourse::SHARED => true];

        foreach ($loose as $minor => $turns) {
            foreach ($turns as $turn => $reads) {
                $previous = $rows[$minor][$turn];
                $next = $rows[$minor][$turn + 1] ?? null;

                if ($next?->counts_from_at || $next?->race_entry_id === $previous->race_entry_id) {
                    continue;
                }

                sort($reads);
                $last = $entries[$previous->race_entry_id]['finishes'][$minor] ?? 0;
                $lingering = $last > 0;
                $starts = $points = [];

                foreach ($reads as [$at, $code]) {
                    if (! isset($gate[$code])) {
                        if ($code !== RaceCourse::FINISH) {
                            $points[$code] = true;
                        }

                        continue;
                    }

                    // เจ้าของเดิมยืนอยู่แถวเส้นชัยหลังเข้าเส้น ไม่ใช่การออกตัวของคนใหม่
                    $lingering = $lingering && $at - $last <= self::SAME_PASS_MS;

                    if (! $lingering) {
                        $at - $last <= self::SAME_PASS_MS && $starts !== [] ? $starts[array_key_last($starts)] = $at : $starts[] = $at;
                    }

                    $last = $at;
                }

                $run = $next ? ($entries[$next->race_entry_id] ?? null) : null;
                $noStart = $run !== null && $run['start'] === null && $run['times'] !== [] && $starts !== [];

                if (count($points) >= self::WORN_POINTS || $noStart) {
                    $found[] = [
                        'minor' => (int) $minor,
                        'previous' => $previous->race_entry_id,
                        'next' => $next?->race_entry_id,
                        'card' => $next?->id,
                        'starts' => array_slice($starts, -4),
                        'at' => end($reads)[0],
                    ];
                }
            }
        }

        return $found;
    }

    private static function ms(string $at): int
    {
        return strtotime(substr($at, 0, 19)) * 1000 + (int) substr($at, 20, 3);
    }

    /**
     * ลำดับของคนที่ถือการ์ดใบนี้ล่าสุด ณ เวลานั้น คนใหม่รับต่อเมื่อไรช่วงของคนก่อนจบทันทีแม้ยังไม่กดคืน
     * เวลาก่อนลงทะเบียนครั้งแรกนับย้อนให้คนแรก
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: ?int, 4: int}>  $cards  เรียงตามเวลาที่เริ่มเป็นเจ้าของ
     */
    private static function turn(array $cards, int $at): ?int
    {
        $turn = $cards === [] ? null : 0;

        foreach ($cards as $i => $c) {
            if ($c[2] > $at) {
                break;
            }

            $turn = $i;
        }

        return $turn;
    }

    /** การ์ดที่คืนแล้วและยังไม่มีใครรับต่อไม่เป็นของใคร */
    private static function owns(array $card, int $at): bool
    {
        return $card[3] === null || $card[3] > $at;
    }

    /**
     * การ์ดที่คนในทีมถืออยู่ ณ เวลานั้น คนละเลขเท่านั้นที่แยกคนได้ (สองใบเลขเดียวกันเหลือรายการเดียว)
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: ?int, 4: int}>  $cards  ของใบสมัครเดียว เรียงตามเวลาลงทะเบียน
     * @return array<int, int> Minor => id ผู้แข่ง
     */
    private static function carried(array $cards, int $at): array
    {
        $current = [];

        foreach ($cards as [$minor, , $from, $until, $athlete]) {
            // ลงทะเบียนหลังเข้าเส้นชัยนับย้อนให้เฉพาะคนที่ไม่เคยมีใบก่อนหน้า
            if ($from <= $at || ! array_key_exists($athlete, $current)) {
                $current[$athlete] = $until === null || $until > $at ? $minor : null;
            }
        }

        return array_flip(array_filter($current));
    }

    /**
     * @param  list<array{0: int, 1: string, 2: ?int, 3: ?int}>  $events  เรียงตามเวลา
     * @param  list<string>  $timed
     * @param  list<array{0: int, 1: int, 2: int, 3: ?int, 4: int}>  $cards  การ์ดของใบสมัครนี้
     * @param  ?int  $manual  เวลาเข้าเส้นชัยที่เจ้าหน้าที่ใส่ให้ทีม ใช้เมื่อเครื่องอ่านไม่เห็นคนที่สองเท่านั้น
     * @return array{start: ?int, times: array<string, int>, finishes: array<int|string, int>, partner: ?array{at: int, athletes: list<int>, manual: ?int}}
     */
    private static function fold(array $events, array $timed, array $cards, ?int $manual): array
    {
        $gate = [RaceCourse::START => true, RaceCourse::SHARED => true];
        $station = fn (int $from = 0) => collect($events)->first(fn (array $e) => $e[0] >= $from && ! isset($gate[$e[1]]) && $e[1] !== RaceCourse::FINISH)[0] ?? null;
        $first = $station();
        $start = null;

        foreach ($events as [$at, $code]) {
            // การ์ดที่เพิ่งรับต่อใกล้เส้นชัยถูกอ่านก่อนคนใหม่ออกตัว ไม่ใช่การเข้าเส้นชัย
            if ($code === RaceCourse::FINISH && ($start === null || ($first !== null && $at < $first))) {
                continue;
            }

            if (! isset($gate[$code])) {
                break;
            }

            $start = $at;
        }

        $first = $station($start ?? 0);

        $times = $start !== null ? [RaceCourse::START => $start] : [];
        $last = end($timed) ?: null;
        $finishes = [];

        foreach ($events as [$at, $code, $minor]) {
            if ($code === RaceCourse::START || ($start !== null && $at < $start)) {
                continue;
            }

            if ($code === RaceCourse::SHARED) {
                if ($start === null || $last === null || ! isset($times[$last])) {
                    continue;
                }

                $code = RaceCourse::FINISH;
            }

            if ($code === RaceCourse::FINISH) {
                if ($first === null ? $start === null : $at < $first) {
                    continue;
                }

                $finishes[$minor ?? ''] ??= $at;
            } else {
                $times[$code] ??= $at;
            }
        }

        if ($finishes === []) {
            return ['start' => $start, 'times' => $times, 'finishes' => [], 'partner' => null];
        }

        $earliest = min($finishes);
        $carried = self::carried($cards, $earliest);
        $missing = array_diff_key($carried, $finishes);
        $partner = null;

        if (count($carried) < 2 || isset($finishes[''])) {
            // เดี่ยว แยกคนไม่ได้ หรือ Race server ส่งมาเป็น BIB ของทีม
            $times[RaceCourse::FINISH] = $finishes[''] ?? $earliest;
        } elseif ($missing === []) {
            $times[RaceCourse::FINISH] = max(array_intersect_key($finishes, $carried));
        } else {
            $partner = ['at' => $earliest, 'athletes' => array_values($missing), 'manual' => $manual !== null ? max($manual, $earliest) : null];

            if ($manual !== null) {
                $times[RaceCourse::FINISH] = $partner['manual'];
            }
        }

        return ['start' => $start, 'times' => $times, 'finishes' => $finishes, 'partner' => $partner];
    }
}
