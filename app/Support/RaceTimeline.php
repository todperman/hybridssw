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
 * 2. หาว่าเป็นจุดไหน: รหัสจุดที่ส่งมา → ไม่มีก็ดูจุดของเครื่องอ่าน (แก้การจับคู่แล้วผลเปลี่ยนตามย้อนหลัง)
 * 3. ออกตัว = ครั้งสุดท้ายที่ประตูออกตัวก่อนผ่านจุดอื่น จุดอื่นใช้ครั้งแรกหลังออกตัว
 *    ประตูร่วมนับเป็นเส้นชัยเมื่อผ่านจุดสุดท้ายที่มีเครื่องอ่านแล้วเท่านั้น
 * 4. ทีมคู่หยุดเวลาเมื่อคนที่สองเข้าเส้นชัย (เจ้าของงานเลือก 25 ธ.ค. 2569) จุดอื่นใช้คนแรกที่ผ่าน
 *    แยกคนได้เมื่อสองคนถือการ์ดคนละ Minor เท่านั้น การ์ดคนที่สองอ่านไม่ติดให้เจ้าหน้าที่ใส่เวลาเองได้
 *
 * ผลเก็บใน cache ตาม "เวอร์ชัน" ของข้อมูล คนเปิดหน้าผลสดพร้อมกันกี่คนก็คำนวณครั้งเดียวต่อข้อมูลหนึ่งชุด
 */
final class RaceTimeline
{
    /**
     * @param  array<int, array{start: ?int, times: array<string, int>, partner: ?array{at: int, athletes: list<int>, manual: ?int}}>  $entries  เวลาเป็น epoch มิลลิวินาที
     *                                                                                                                                           partner = เครื่องอ่านเห็นคนแรกเข้าเส้นชัย (at) แต่ยังไม่เห็นคนที่เหลือ
     * @param  list<string>  $timed  จุดที่จับเวลาจริง (ว่าง = ยังไม่รู้ ใช้ทุกจุด)
     * @param  list<string>  $unknownBibs
     * @param  list<int>  $unknownMinors
     * @param  list<string>  $unmappedReaders
     */
    private function __construct(
        public readonly array $entries,
        public readonly array $timed,
        public readonly int $count,
        public readonly array $unknownBibs,
        public readonly array $unknownMinors,
        public readonly array $unmappedReaders,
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
            DB::table('race_cards')->where('race_id', $race->id)->selectRaw('count(*) c, max(id) m, count(released_at) r')->first(),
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
        $cards = $race->cards()->where(fn ($q) => $q->whereNull('release_reason')->orWhere('release_reason', '!=', RaceCard::MISTAKE))
            ->orderBy('registered_at')->orderBy('id')
            ->get(['id', 'race_entry_id', 'race_athlete_id', 'minor', 'registered_at', 'released_at'])
            ->map(fn (RaceCard $c) => [$c->minor, $c->race_entry_id, $c->registered_at->getTimestamp() * 1000, $c->released_at ? $c->released_at->getTimestamp() * 1000 : null, $c->race_athlete_id]);
        $teams = $cards->groupBy(1)->map->all()->all();
        $cards = $cards->groupBy(0)->map->all()->all();
        $manual = DB::table('race_passings')->where('race_id', $race->id)->where('event_id', 'like', RacePassing::STAFF_FINISH.'%')
            ->when($from, fn ($q) => $q->where('passed_at', '>=', $from))
            ->pluck('passed_at', 'event_id')
            ->mapWithKeys(fn (string $at, string $id) => [(int) substr($id, strlen(RacePassing::STAFF_FINISH)) => self::ms($at)])->all();
        $usesCards = $race->cards()->exists();
        $events = $unknownBibs = $unknownMinors = $unmapped = $seen = [];
        $count = 0;

        $rows = DB::table('race_passings')->where('race_id', $race->id)
            ->where('event_id', 'not like', RacePassing::STAFF_FINISH.'%')
            ->when($from, fn ($q) => $q->where('passed_at', '>=', $from))
            ->orderBy('passed_at')->orderBy('id')
            ->select(['bib', 'minor', 'checkpoint', 'reader', 'passed_at'])
            ->cursor();

        foreach ($rows as $p) {
            $count++;
            $code = $p->checkpoint ?? $readers[$p->reader] ?? null;

            if ($code === null) {
                $unmapped[$p->reader ?? '?'] = true;
            } elseif ($code !== RaceCourse::SHARED && isset($order[$code])) {
                $seen[$code] = true;
            }

            $at = self::ms($p->passed_at);
            $entry = $p->minor !== null ? self::holder($cards[$p->minor] ?? [], $at) : null;
            $bib = $p->bib ?? ($p->minor !== null && ! $usesCards ? (string) $p->minor : null);
            $entry ??= $bib !== null ? ($bibs['#'.RaceEntry::bibKey($bib)] ?? null) : null;

            if ($entry === null) {
                $bib !== null ? $unknownBibs[$bib] = true : $unknownMinors[$p->minor] = true;

                continue;
            }

            if ($code !== null && isset($confirmed[$entry]) && ($code === RaceCourse::SHARED || isset($order[$code]))) {
                $events[$entry][] = [$at, $code, $p->minor];
            }
        }

        // จุดที่จับเวลาจริง: เครื่องอ่านที่จับคู่แล้ว รวมกับรหัสจุดที่ Race server ส่งมาเอง
        $timed = array_keys(array_intersect_key($order, array_flip(array_values($readers)) + $seen));
        $timed = array_values(array_diff($timed, [RaceCourse::START, RaceCourse::FINISH]));

        return [
            'entries' => collect($events)->map(fn (array $e, int $id) => self::fold($e, $timed, $teams[$id] ?? [], $manual[$id] ?? null))->all(),
            'timed' => $readers === [] ? [] : $timed,
            'count' => $count,
            'unknownBibs' => array_map('strval', array_keys($unknownBibs)),
            'unknownMinors' => array_map('intval', array_keys($unknownMinors)),
            'unmappedReaders' => array_map('strval', array_keys($unmapped)),
        ];
    }

    private static function ms(string $at): int
    {
        return strtotime(substr($at, 0, 19)) * 1000 + (int) substr($at, 20, 3);
    }

    /**
     * ใบที่ถือการ์ดใบนี้ ณ เวลานั้น การ์ดที่ลงทะเบียนช้ากว่าเวลาวิ่งครั้งแรกนับย้อนให้
     * การ์ดที่คืนแล้วและยังไม่มีใครรับต่อไม่เป็นของใคร
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: ?int, 4: int}>  $cards  เรียงตามเวลาลงทะเบียน
     */
    private static function holder(array $cards, int $at): ?int
    {
        $current = null;

        foreach ($cards as $c) {
            if ($c[2] > $at) {
                break;
            }

            $current = $c;
        }

        $current ??= $cards[0] ?? null;

        return $current && ($current[3] === null || $current[3] > $at) ? $current[1] : null;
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
     * @param  list<array{0: int, 1: string, 2: ?int}>  $events  เรียงตามเวลา
     * @param  list<string>  $timed
     * @param  list<array{0: int, 1: int, 2: int, 3: ?int, 4: int}>  $cards  การ์ดของใบสมัครนี้
     * @param  ?int  $manual  เวลาเข้าเส้นชัยที่เจ้าหน้าที่ใส่ให้ทีม ใช้เมื่อเครื่องอ่านไม่เห็นคนที่สองเท่านั้น
     * @return array{start: ?int, times: array<string, int>, partner: ?array{at: int, athletes: list<int>, manual: ?int}}
     */
    private static function fold(array $events, array $timed, array $cards, ?int $manual): array
    {
        $gate = [RaceCourse::START => true, RaceCourse::SHARED => true];
        $start = null;

        foreach ($events as [$at, $code]) {
            if (! isset($gate[$code])) {
                break;
            }

            $start = $at;
        }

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
                $finishes[$minor ?? ''] ??= $at;
            } else {
                $times[$code] ??= $at;
            }
        }

        if ($finishes === []) {
            return ['start' => $start, 'times' => $times, 'partner' => null];
        }

        $first = min($finishes);
        $carried = self::carried($cards, $first);
        $missing = array_diff_key($carried, $finishes);
        $partner = null;

        if (count($carried) < 2 || isset($finishes[''])) {
            // เดี่ยว แยกคนไม่ได้ หรือ Race server ส่งมาเป็น BIB ของทีม
            $times[RaceCourse::FINISH] = $finishes[''] ?? $first;
        } elseif ($missing === []) {
            $times[RaceCourse::FINISH] = max(array_intersect_key($finishes, $carried));
        } else {
            $partner = ['at' => $first, 'athletes' => array_values($missing), 'manual' => $manual !== null ? max($manual, $first) : null];

            if ($manual !== null) {
                $times[RaceCourse::FINISH] = $partner['manual'];
            }
        }

        return ['start' => $start, 'times' => $times, 'partner' => $partner];
    }
}
