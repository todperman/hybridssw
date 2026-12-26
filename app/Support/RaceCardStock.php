<?php

namespace App\Support;

use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCard;
use App\Models\RaceEntry;
use Illuminate\Support\Collection;

/**
 * การ์ดทั้งหมดของงานตอนนี้อยู่ที่ไหน และพอสำหรับช่วงปล่อยตัวถัดไปไหม (การ์ดใช้วน)
 *
 * เลขการ์ดที่มีมาจากที่ทีมงานตั้งไว้ (races.card_numbers) รวมกับใบที่เคยลงทะเบียน
 * ยังไม่ตั้งไว้ก็ใช้ได้ แต่จะรู้จักเฉพาะการ์ดที่เคยลงทะเบียนแล้ว จึงบอกไม่ได้ว่าขาดกี่ใบ
 */
final class RaceCardStock
{
    public const READY = 'ready';

    public const COLLECT = 'collect';

    public const RACING = 'racing';

    public const WAITING = 'waiting';

    public const CHECK = 'check';

    /** คนเดิมเข้าเส้นชัยหรือคืนแล้ว แต่ยังมีคนใส่วิ่งอยู่โดยไม่ได้ลงทะเบียน (RaceTimeline handovers) */
    public const LOOSE = 'loose';

    /** เรียงตามสิ่งที่โต๊ะต้องทำ: แก้ก่อน → หยิบแจกได้ → ไปตามเก็บ → รอ → ตรวจ */
    public const LABELS = [
        self::LOOSE => 'วิ่งอยู่โดยยังไม่ลงทะเบียนคนใหม่',
        self::READY => 'พร้อมแจก',
        self::COLLECT => 'เข้าเส้นชัยแล้ว รอคืน',
        self::RACING => 'อยู่ในสนาม',
        self::WAITING => 'แจกแล้ว ยังไม่ออกตัว',
        self::CHECK => 'ถูกเปลี่ยนออก ตรวจก่อนใช้ต่อ',
    ];

    /**
     * @param  array<string, list<array{minor: int, card: ?RaceCard, state: ?array, uses: int}>>  $groups
     * @param  list<array{range: ?string, title: string, people: int, waiting: int}>  $windows
     */
    private function __construct(
        public readonly array $groups,
        public readonly array $windows,
        public readonly int $total,
        public readonly int $uses,
        public readonly bool $known,
    ) {}

    public static function build(Race $race, RaceLiveBoard $board): self
    {
        $cards = $race->cards()->real()->with('entry', 'athlete')->orderBy('id')->get()
            ->filter(fn (RaceCard $c) => $c->released_at || $c->entry?->isConfirmed());
        $byMinor = $cards->groupBy('minor');
        $pool = $race->cardNumberList();
        $numbers = collect($pool)->merge($byMinor->keys())->unique()->sort()->values();
        $loose = $board->handovers()->whereNull('next')->pluck('minor')->flip();
        $groups = array_fill_keys(array_keys(self::LABELS), []);

        foreach ($numbers as $minor) {
            /** @var Collection<int, RaceCard> $history */
            $history = $byMinor->get($minor) ?? collect();
            $held = $history->first(fn (RaceCard $c) => $c->released_at === null);
            $state = $held ? $board->cardState($held) : null;
            $group = match (true) {
                $loose->has($minor) => self::LOOSE,
                $held === null => $history->sortBy(fn (RaceCard $c) => [$c->released_at->getTimestamp(), $c->id])->last()?->release_reason === RaceCard::REPLACED ? self::CHECK : self::READY,
                $state['done'] => self::COLLECT,
                $state['running'] => self::RACING,
                default => self::WAITING,
            };
            $groups[$group][] = ['minor' => (int) $minor, 'card' => $held, 'state' => $state, 'uses' => $history->count()];
        }

        usort($groups[self::COLLECT], fn (array $a, array $b) => ($a['state']['at']?->getTimestamp() ?? 0) <=> ($b['state']['at']?->getTimestamp() ?? 0));

        return new self($groups, self::windows($race, $board, $cards->pluck('race_athlete_id')->flip()), $numbers->count(), $cards->count(), $pool !== []);
    }

    public function count(string $group): int
    {
        return count($this->groups[$group]);
    }

    /**
     * ช่วงปล่อยตัวแรกที่ยังมีคนไม่ได้การ์ด พร้อมจำนวนใบที่ขาด (null = ยังไม่ตั้งเลขการ์ดที่มี จึงบอกไม่ได้)
     *
     * @return array{range: ?string, title: string, people: int, waiting: int, short: ?int}|null
     */
    public function next(): ?array
    {
        $window = collect($this->windows)->firstWhere('waiting', '>', 0);

        return $window ? $window + ['short' => $this->known ? max(0, $window['waiting'] - $this->count(self::READY)) : null] : null;
    }

    /**
     * @param  Collection<int, int>  $served  ผู้แข่งที่เคยได้การ์ดแล้ว (คีย์คือ id)
     * @return list<array{range: ?string, title: string, people: int, waiting: int}>
     */
    private static function windows(Race $race, RaceLiveBoard $board, Collection $served): array
    {
        $entries = $board->entries();
        $slots = collect($race->scheduleRows())->filter(fn (array $r) => $r['category_ids'] !== []);
        $placed = $slots->flatMap(fn (array $r) => $r['category_ids'])->flip();
        $count = function (Collection $entries, ?string $range, string $title) use ($served) {
            $athletes = $entries->flatMap->athletes;

            return ['range' => $range, 'title' => $title, 'people' => $athletes->count(), 'waiting' => $athletes->reject(fn (RaceAthlete $a) => $served->has($a->id))->count()];
        };

        return $slots
            ->map(fn (array $r) => $count($entries->whereIn('race_category_id', $r['category_ids']), $r['range'], $r['title']))
            ->push($count($entries->reject(fn (RaceEntry $e) => $placed->has($e->race_category_id)), null, 'ประเภทที่ยังไม่มีช่วงเวลา'))
            ->filter(fn (array $w) => $w['people'] > 0)
            ->values()->all();
    }
}
