<?php

namespace App\Support;

use App\Enums\RaceEntryStatus;
use App\Models\Race;
use App\Models\RaceCard;
use App\Models\RaceEntry;
use App\Models\RacePassing;
use App\Models\RaceReader;
use App\Models\RaceResult;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * ผลสดและผลทางการของงาน คำนวณจากการอ่านการ์ดของใบที่ชำระแล้ว (กติกาว่าใครผ่านจุดไหนเมื่อไรอยู่ใน RaceTimeline)
 *
 * - ผลทางการ (race_results) ทับผลสดของใบนั้นทั้งสถานะ เวลารวม และอันดับ
 * - อันดับนับในประเภทเดียวกัน: เข้าเส้นชัยแล้วเรียงตามเวลา ที่ยังวิ่งอยู่เรียงตามความคืบหน้า
 */
final class RaceLiveBoard
{
    /** ลำดับการเรียงตามสถานะ */
    public const STATUS_ORDER = ['finished' => 0, 'running' => 1, 'not_started' => 2, 'dnf' => 3, 'dsq' => 4, 'dns' => 5];

    public const STATUS_LABELS = [
        'finished' => 'เข้าเส้นชัย', 'running' => 'กำลังแข่ง', 'not_started' => 'ยังไม่ออกตัว',
        'dnf' => 'ไม่จบ (DNF)', 'dsq' => 'ตัดสิทธิ์ (DSQ)', 'dns' => 'ไม่ออกตัว (DNS)',
    ];

    public readonly CarbonImmutable $now;

    /** @var list<array{code: string, kind: string, label: string, station: ?string, order: int}> */
    public readonly array $checkpoints;

    /** @var array<string, int> */
    protected array $order;

    /** @var Collection<int, RaceEntry> */
    protected Collection $entries;

    /** @var Collection<int, RaceResult> */
    protected Collection $results;

    protected RaceTimeline $timeline;

    protected ?Collection $rows = null;

    protected ?array $segments = null;

    /** @param  bool  $rehearsal  ก่อนวันแข่ง แสดงข้อมูลซ้อมด้วย (เฉพาะหน้าของทีมงาน) */
    public function __construct(public readonly Race $race, ?CarbonInterface $now = null, bool $rehearsal = false)
    {
        $this->now = CarbonImmutable::instance($now ?? now());
        $this->checkpoints = RaceCourse::checkpoints($race);
        $this->order = array_column($this->checkpoints, 'order', 'code');
        $this->entries = $race->entries()
            ->where('status', RaceEntryStatus::Confirmed->value)
            ->with(['category', 'athletes'])
            ->get();
        $this->results = $race->results()->get()->keyBy('race_entry_id');
        $this->timeline = RaceTimeline::build($race, $this->entries, $rehearsal);
    }

    /** @return Collection<int, RaceEntry> ใบที่ชำระแล้วทั้งหมด */
    public function entries(): Collection
    {
        return $this->entries;
    }

    public function hasData(): bool
    {
        return $this->timeline->entries !== [] || $this->results->isNotEmpty();
    }

    public function isOfficial(): bool
    {
        return $this->race->results_final_at !== null;
    }

    /**
     * แถวผลของทุกใบ เรียงและจัดอันดับในประเภทแล้ว
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(): Collection
    {
        return $this->rows ??= $this->entries
            ->map(fn (RaceEntry $e) => $this->row($e))
            ->groupBy(fn (array $r) => $r['entry']->race_category_id)
            // เรียงประเภทตามลำดับในหลังบ้าน หน้า "ทุกประเภท" จึงขึ้นทีละประเภท
            ->sortBy(fn (Collection $group) => [$group->first()['entry']->category?->sort_order ?? PHP_INT_MAX, $group->first()['entry']->race_category_id])
            ->flatMap(fn (Collection $group) => $this->rank($group))
            ->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    public function rowsFor(?int $categoryId): Collection
    {
        return $categoryId ? $this->rows()->where('entry.race_category_id', $categoryId)->values() : $this->rows();
    }

    /** @return array<string, mixed> */
    protected function row(RaceEntry $e): array
    {
        ['start' => $startMs, 'times' => $ms, 'partner' => $partner, 'waiting' => $waiting, 'lap' => $lap, 'short' => $short, 'typed' => $typed] = $this->timeline->entries[$e->id]
            ?? ['start' => null, 'times' => [], 'partner' => null, 'waiting' => null, 'lap' => null, 'short' => [], 'typed' => false];
        $times = array_map(self::at(...), $ms);
        $start = $startMs !== null ? self::at($startMs) : null;
        $splits = $startMs !== null ? array_map(fn (int $t) => $t - $startMs, $ms) : [];
        $course = array_filter($times, fn ($code) => isset($this->order[$code]), ARRAY_FILTER_USE_KEY);
        $last = $course ? array_key_last(collect($course)->sortBy(fn ($t, $code) => $this->order[$code])->all()) : null;
        $finished = isset($times[RaceCourse::FINISH]) && $start;

        $row = [
            'entry' => $e,
            'bib' => $e->bib,
            'status' => $finished ? 'finished' : ($course || $lap ? 'running' : 'not_started'),
            'official' => false,
            'start_at' => $start,
            'last_code' => $last,
            'last_at' => $lap ? self::at($lap['at']) : ($last ? $times[$last] : null),
            // รอบวิ่งที่ครบแล้วหลังจุดล่าสุด (มีจุดนับรอบเท่านั้น) และช่วงที่นับรอบได้ไม่ครบ
            'lap' => $lap,
            'short' => $short,
            // เวลาเข้าเส้นชัยที่เจ้าหน้าที่ใส่เอง
            'typed' => $typed,
            'progress' => $last !== null ? $this->order[$last] : -1,
            'splits' => $splits,
            'total_ms' => $finished ? $splits[RaceCourse::FINISH] : null,
            'elapsed_ms' => ! $finished && $start ? (int) round($start->diffInMilliseconds($this->now)) : null,
            'penalty_ms' => 0,
            // ทีมคู่: คนแรกเข้าเส้นชัยแล้ว เครื่องอ่านยังไม่เห็นคนที่สอง (manual = เจ้าหน้าที่ใส่เวลาให้แล้ว)
            'partner' => $partner ? ['at' => self::at($partner['at']), 'manual' => $partner['manual'] ? self::at($partner['manual']) : null] + $partner : null,
            // ทีมคู่: จุดที่เห็นการ์ดยังไม่ครบสองใบ ยังไม่นับว่าผ่าน ห่างกันแค่ไม่กี่วินาทียังไม่บอก ข้อความบนจอจึงไม่สลับทุกรอบ
            'waiting' => $waiting && $this->now->getTimestampMs() - $waiting['at'] >= self::WAITING_AFTER_MS ? ['at' => self::at($waiting['at'])] + $waiting : null,
            'rank_age_group' => null,
            'given_rank' => null,
        ];

        $official = $this->results->get($e->id);

        if ($official) {
            $row = array_merge($row, [
                'status' => $official->status,
                'official' => true,
                'total_ms' => $official->status === 'finished' ? $official->total_ms : null,
                'elapsed_ms' => null,
                'partner' => null,
                'waiting' => null,
                'lap' => null,
                'penalty_ms' => $official->penalty_ms,
                'splits' => $official->splits ?: $splits,
                'rank_age_group' => $official->rank_age_group,
                'given_rank' => $official->rank_category,
                'progress' => $official->status === 'finished' ? count($this->checkpoints) - 1 : $row['progress'],
            ]);
        }

        return $row;
    }

    private static function at(int $ms): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampMs($ms, config('app.timezone'));
    }

    /** เรียงในประเภทเดียวกันแล้วใส่อันดับ (เข้าเส้นชัยและกำลังแข่งเท่านั้นที่มีอันดับ) */
    protected function rank(Collection $group): Collection
    {
        $sorted = $group->sort(function (array $a, array $b) {
            return [self::STATUS_ORDER[$a['status']] ?? 9, $a['given_rank'] ?? PHP_INT_MAX, $a['total_ms'] ?? PHP_INT_MAX, -$a['progress'], -($a['lap']['lap'] ?? 0), $a['last_at']?->getTimestamp() ?? PHP_INT_MAX, (int) $a['bib'], $a['entry']->id]
                <=> [self::STATUS_ORDER[$b['status']] ?? 9, $b['given_rank'] ?? PHP_INT_MAX, $b['total_ms'] ?? PHP_INT_MAX, -$b['progress'], -($b['lap']['lap'] ?? 0), $b['last_at']?->getTimestamp() ?? PHP_INT_MAX, (int) $b['bib'], $b['entry']->id];
        })->values();

        $leader = $sorted->first(fn ($r) => $r['status'] === 'finished')['total_ms'] ?? null;
        $position = 0;

        return $sorted->map(function (array $r) use (&$position, $leader) {
            $ranked = in_array($r['status'], ['finished', 'running'], true);

            return $r + [
                'rank' => $ranked ? ($r['given_rank'] ?? ++$position) : null,
                'gap_ms' => $r['status'] === 'finished' && $leader !== null && $r['total_ms'] !== null ? $r['total_ms'] - $leader : null,
            ];
        });
    }

    /**
     * ช่วงของสนามตามจุดที่มีเครื่องอ่านจริง สถานีที่ไม่มีเครื่องอ่านรวมอยู่ในช่วงเดียวกัน
     * (ยังไม่จับคู่เครื่องอ่าน = แสดงครบทุกช่วง)
     *
     * @return list<array{key: string, label: string, kind: string, from: string, to: string}>
     */
    public function segments(): array
    {
        return $this->segments ??= $this->timeline->timed === []
            ? RaceCourse::segments($this->race)
            : RaceCourse::timedSegments($this->race, $this->timeline->timed);
    }

    /**
     * เวลาของแต่ละช่วง (วิ่ง n สถานี n) จาก splits
     *
     * @return list<array{label: string, kind: string, ms: ?int}>
     */
    public function segmentsFor(array $row): array
    {
        $s = $row['splits'];

        return array_map(fn (array $seg) => [
            'label' => $seg['label'],
            'kind' => $seg['kind'],
            'ms' => isset($s[$seg['from']], $s[$seg['to']]) ? $s[$seg['to']] - $s[$seg['from']] : null,
        ], $this->segments());
    }

    public function checkpointLabel(?string $code): string
    {
        if ($code === null) {
            return 'ยังไม่ออกตัว';
        }

        if ($lap = RaceLaps::parse($code)) {
            return 'รอบ '.$lap['lap'].'/'.($lap['leg'] > count($this->race->stationList()) ? $this->race->finishLaps() : $this->race->runLaps());
        }

        return collect($this->checkpoints)->firstWhere('code', $code)['label'] ?? $code;
    }

    /** ข้อความความคืบหน้าของแถว: เข้าเส้นชัย รอคนที่สอง หรือจุดล่าสุดที่ผ่าน */
    public function progressLabel(array $row): string
    {
        return match (true) {
            $row['status'] === 'finished' => 'เข้าเส้นชัย',
            $row['partner'] !== null => 'รอคนที่สองเข้าเส้นชัย',
            $row['waiting'] !== null => 'รอคนที่สอง'.$this->checkpointLabel($row['waiting']['code']),
            $row['status'] !== 'running' => self::STATUS_LABELS[$row['status']] ?? '',
            default => $this->lastLabel($row),
        };
    }

    /** จุดหรือรอบล่าสุดที่ผ่าน */
    protected function lastLabel(array $row): string
    {
        return $row['lap']
            ? ($row['lap']['leg'] > count($this->race->stationList()) ? 'วิ่งเข้าเส้นชัย ' : 'วิ่งแล้ว ').$row['lap']['lap'].'/'.$row['lap']['of'].' รอบ'
            : $this->checkpointLabel($row['last_code']);
    }

    /**
     * ใบที่เข้าสถานีทั้งที่นับรอบวิ่งได้ไม่ครบ วิ่งไม่ครบหรือการ์ดอ่านพลาด ให้กรรมการตัดสิน
     *
     * @return Collection<int, array{row: array<string, mixed>, label: string}>
     */
    public function shortRuns(): Collection
    {
        $stations = array_column($this->race->stationList(), 'name');

        return $this->rows()->filter(fn (array $r) => $r['short'] !== [] && ! $r['official'])->values()->map(fn (array $r) => [
            'row' => $r,
            'label' => collect($r['short'])->map(fn (int $laps, int $leg) => $laps.'/'.$this->race->runLaps().' รอบก่อนเข้า '.($stations[$leg - 1] ?? $leg))->implode(', '),
        ]);
    }

    /**
     * แต่ละสถานีของแถวนี้ถึงไหนแล้ว: done ผ่านแล้ว · in อยู่ในสถานี · next กำลังวิ่งไป · todo ยังไม่ถึง
     * ดูจากจุดล่าสุดที่ผ่าน สถานีที่ไม่มีเครื่องอ่านจึงนับว่าผ่านเมื่อผ่านจุดถัดไป
     *
     * @return list<array{name: string, icon: string, state: string}>
     */
    public function stationStates(array $row): array
    {
        $running = $row['status'] === 'running';

        return array_map(function (array $s, int $i) use ($row, $running) {
            $in = $this->order['ST'.($i + 1).'-IN'];

            return ['name' => $s['name'], 'icon' => $s['icon'] ?? 'kettlebell', 'state' => match (true) {
                $row['progress'] > $in => 'done',
                $running && $row['progress'] === $in => 'in',
                $running && $row['progress'] === $in - 1 => 'next',
                default => 'todo',
            }];
        }, $this->race->stationList(), array_keys($this->race->stationList()));
    }

    /** วิ่งรอบสุดท้ายอยู่แต่ไม่เห็นการ์ดนานเกินนี้ น่าจะเข้าเส้นชัยไปแล้วโดยอ่านไม่ครบรอบ */
    public const FINAL_WAIT_SECONDS = 240;

    /**
     * ใบที่ค้างอยู่ช่วงสุดท้าย (มีจุดนับรอบเท่านั้น) ให้ทีมงานใส่เวลาจากนาฬิกาของกรรมการ
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function stuckAtTheEnd(): Collection
    {
        return $this->rows()
            ->filter(fn (array $r) => $r['status'] === 'running' && ! $r['partner'] && ($r['lap']['leg'] ?? 0) > count($this->race->stationList())
                && $r['last_at']->diffInSeconds($this->now) > self::FINAL_WAIT_SECONDS)
            ->sortBy(fn (array $r) => $r['last_at']->getTimestamp())->values();
    }

    /** คนแรกเข้าเส้นชัยนานเกินนี้แล้วยังไม่เห็นคนที่สอง ให้ทีมงานตรวจ (กติกาให้วิ่งไปด้วยกัน) */
    public const PARTNER_WAIT_SECONDS = 120;

    /** คู่มาช้าเกินนี้จึงขึ้นว่า "รอคนที่สอง" */
    public const WAITING_AFTER_MS = 5000;

    /**
     * ทีมคู่ที่ค้างรอคนที่สองนานผิดปกติ การ์ดใบที่สองน่าจะอ่านไม่ติด
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function stalledPairs(): Collection
    {
        return $this->rows()
            ->filter(fn (array $r) => $r['partner'] && ! $r['partner']['manual'] && $r['partner']['at']->diffInSeconds($this->now) > self::PARTNER_WAIT_SECONDS)
            ->sortBy(fn (array $r) => $r['partner']['at']->getTimestamp())->values();
    }

    /**
     * ทีมคู่ที่จุดระหว่างทางเห็นการ์ดใบเดียวนานผิดปกติ คู่อาจยังตามมาไม่ถึงหรือการ์ดอ่านไม่ติด
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function splitPairs(): Collection
    {
        return $this->rows()
            ->filter(fn (array $r) => $r['waiting'] && $r['waiting']['at']->diffInSeconds($this->now) > self::PARTNER_WAIT_SECONDS)
            ->sortBy(fn (array $r) => $r['waiting']['at']->getTimestamp())->values();
    }

    /**
     * คนที่ถือการ์ดใบนี้แข่งถึงไหนแล้ว ใช้ตัดสินว่าส่งการ์ดต่อให้คนถัดไปได้เลยหรือต้องถามก่อน
     * ทีมคู่ดูทีละคน: คนแรกที่เข้าเส้นชัยแล้วส่งการ์ดต่อได้แม้อีกคนยังไม่เข้า
     *
     * @return array{done: bool, running: bool, at: ?CarbonImmutable, label: string}
     */
    public function cardState(RaceCard $card): array
    {
        $row = $this->rows()->first(fn (array $r) => $r['entry']->id === $card->race_entry_id);

        if (! $row) {
            return ['done' => false, 'running' => false, 'at' => null, 'label' => self::STATUS_LABELS['not_started']];
        }

        $times = $this->timeline->entries[$card->race_entry_id] ?? ['times' => [], 'finishes' => []];
        $finish = $times['finishes'][$card->minor] ?? ($row['status'] === 'finished' ? $times['times'][RaceCourse::FINISH] ?? null : null);
        $at = $finish !== null ? self::at($finish) : null;
        $done = $at !== null || ! in_array($row['status'], ['running', 'not_started'], true);

        return [
            'done' => $done,
            'running' => ! $done && $row['status'] === 'running',
            'at' => $at,
            'label' => match (true) {
                $at !== null => 'เข้าเส้นชัย '.$at->format('H:i').' น.',
                $row['status'] === 'running' => 'กำลังแข่ง ล่าสุด'.$this->lastLabel($row).' '.$row['last_at']?->format('H:i').' น.',
                default => self::STATUS_LABELS[$row['status']],
            },
        ];
    }

    /**
     * การ์ดที่น่าจะแจกให้คนใหม่ไปแล้วโดยยังไม่ได้ลงทะเบียน หรือลงทะเบียนหลังออกตัว
     *
     * @return Collection<int, array{minor: int, previous: ?RaceEntry, next: ?RaceEntry, card: ?int, starts: list<CarbonImmutable>, at: CarbonImmutable}>
     */
    public function handovers(): Collection
    {
        $entries = $this->entries->keyBy('id');

        return collect($this->timeline->handovers)->map(fn (array $h) => [
            'minor' => $h['minor'],
            'previous' => $entries->get($h['previous']),
            'next' => $h['next'] ? $entries->get($h['next']) : null,
            'card' => $h['card'],
            'starts' => array_map(self::at(...), $h['starts']),
            'at' => self::at($h['at']),
        ])->sortByDesc(fn (array $h) => $h['at']->getTimestamp())->values();
    }

    /** @return array{not_started: int, running: int, finished: int, out: int} */
    public function counts(?int $categoryId = null): array
    {
        $byStatus = $this->rowsFor($categoryId)->countBy('status');

        return [
            'not_started' => (int) $byStatus->get('not_started', 0),
            'running' => (int) $byStatus->get('running', 0),
            'finished' => (int) $byStatus->get('finished', 0),
            'out' => (int) ($byStatus->get('dnf', 0) + $byStatus->get('dsq', 0) + $byStatus->get('dns', 0)),
        ];
    }

    /**
     * จำนวนที่กำลังอยู่ในแต่ละช่วงของสนาม (วิ่ง n / สถานี n) จากประตูล่าสุดที่ผ่าน
     *
     * @return list<array{label: string, kind: string, from: string, to: string, count: int}>
     */
    public function onCourse(?int $categoryId = null): array
    {
        $running = $this->rowsFor($categoryId)->where('status', 'running')->countBy('last_code');

        return array_map(fn (array $seg) => [
            'label' => $seg['label'],
            'kind' => $seg['kind'],
            'from' => $seg['from'],
            'to' => $seg['to'],
            'count' => (int) $running->get($seg['from'], 0),
        ], $this->segments());
    }

    /**
     * แผนที่สนาม: จับช่วงวิ่งกับสถานีที่วิ่งไปถึงเป็นหนึ่งช่อง ช่องสุดท้ายคือทางเข้าเส้นชัย
     *
     * @return list<array{title: string, run: ?array, station: ?array}>
     */
    public function legs(?int $categoryId = null): array
    {
        $legs = [];

        foreach ($this->onCourse($categoryId) as $seg) {
            $last = array_key_last($legs);

            if ($seg['kind'] === 'station' && $last !== null && $legs[$last]['station'] === null && $legs[$last]['run']['to'] === $seg['from']) {
                $legs[$last]['station'] = $seg;
                $legs[$last]['title'] = $seg['label'];

                continue;
            }

            $legs[] = ['title' => $seg['to'] === RaceCourse::FINISH ? 'เส้นชัย' : $this->checkpointLabel($seg['to']), 'run' => $seg, 'station' => null];
        }

        return $legs;
    }

    /**
     * การผ่านประตูล่าสุดที่นับแล้ว (เลน A กับ B อ่านซ้ำนับครั้งเดียว การ์ดที่ไม่รู้จักไม่ขึ้นจอ)
     *
     * @return Collection<int, array{entry: RaceEntry, code: string, label: string, at: CarbonImmutable}>
     */
    public function latest(int $limit = 10, ?int $categoryId = null): Collection
    {
        $entries = $this->entries->when($categoryId, fn (Collection $all) => $all->where('race_category_id', $categoryId))->keyBy('id');
        $passes = [];

        foreach (array_intersect_key($this->timeline->entries, $entries->all()) as $id => $e) {
            foreach ($e['times'] as $code => $ms) {
                $passes[] = [$ms, $id, $code];
            }
        }

        rsort($passes);

        return collect(array_slice($passes, 0, $limit))->map(fn (array $p) => [
            'entry' => $entries->get($p[1]),
            'code' => $p[2],
            'label' => $this->checkpointLabel($p[2]),
            'at' => self::at($p[0]),
        ]);
    }

    /** heartbeat ห่างเกินนี้ถือว่า Race server ขาดการติดต่อ */
    public const HEARTBEAT_STALE_SECONDS = 90;

    /**
     * สถานะการเชื่อมต่อของ Race server: heartbeat ล่าสุด การผ่านประตูล่าสุด ความหน่วงกว่าข้อมูลจะถึงเว็บ
     * และสิ่งที่ทีมงานต้องแก้ (การ์ดที่ไม่อยู่ในทะเบียน เครื่องอ่านที่ยังไม่จับคู่จุด)
     *
     * @return array<string, mixed>
     */
    public function timing(): array
    {
        $tokens = $this->race->timingTokens()->whereNull('revoked_at')->get();
        $beat = $tokens->filter(fn ($t) => $t->last_status_at)->sortByDesc(fn ($t) => $t->last_status_at->getTimestamp())->first();
        $latest = $this->race->passings()->where('event_id', 'not like', RacePassing::STAFF_FINISH.'%')->latest('passed_at')->latest('id')->first(['passed_at', 'created_at']);

        return [
            'token' => $tokens->isNotEmpty(),
            'online' => $beat !== null && $beat->last_status_at->gt($this->now->subSeconds(self::HEARTBEAT_STALE_SECONDS)),
            'seen_at' => $tokens->max('last_used_at'),
            'beat_at' => $beat?->last_status_at,
            'status' => $beat?->last_status,
            'registry_at' => $tokens->max('registry_pulled_at'),
            'last_passing_at' => $latest?->passed_at,
            // ข้อมูลล่าสุดถึงเว็บช้ากว่าเวลาผ่านประตูกี่วินาที (ส่งย้อนคิวหลังเน็ตหลุดจะสูง)
            'lag_seconds' => $latest?->created_at ? max(0, (int) round($latest->passed_at->diffInSeconds($latest->created_at))) : null,
            'passings' => $this->timeline->count,
            'unmatched' => $this->timeline->unknownBibs,
            'unknown_minors' => $this->timeline->unknownMinors,
            'unmapped_readers' => $this->timeline->unmappedReaders,
        ];
    }

    /**
     * เครื่องอ่านจัดตามจุดในสนาม เรียงตามเส้นทาง เครื่องที่ยังไม่จับคู่อยู่ท้ายสุด
     *
     * @return Collection<int, array{code: ?string, label: string, readers: Collection<int, RaceReader>}>
     */
    public function readerPoints(): Collection
    {
        $order = $this->order + [RaceCourse::SHARED => -1, RaceCourse::LAP => 0.1, RaceCourse::ZONE_IN => 0.2, RaceCourse::ZONE_OUT => 0.3, RaceCourse::DESK => 1000];

        return $this->race->readers()->orderBy('code')->get()
            ->groupBy(fn (RaceReader $r) => $r->checkpoint ?? '')
            ->map(fn (Collection $group, string $code) => [
                'code' => $code ?: null,
                'label' => $code ? RaceCourse::pointLabel($this->race, $code) : 'ยังไม่จับคู่จุด',
                'readers' => $group,
            ])
            ->sortBy(fn (array $g) => $g['code'] === null ? 2000 : ($order[$g['code']] ?? 1500))
            ->values();
    }

    /**
     * การ์ดที่แจกแล้วเทียบกับจำนวนผู้แข่ง คนที่แข่งเสร็จและคืนการ์ดแล้วนับว่าได้การ์ดแล้ว
     *
     * @return array{athletes: int, given: int, held: int, missing_checked_in: int, same_number: Collection<int, RaceEntry>}
     */
    public function cards(): array
    {
        $given = $this->race->cards()->real()->get(['race_entry_id', 'race_athlete_id', 'minor', 'released_at']);
        $held = $given->whereNull('released_at');
        $holders = $given->pluck('race_athlete_id')->flip();
        $same = $held->groupBy('race_entry_id')->filter(fn (Collection $c) => $c->count() > 1 && $c->unique('minor')->count() === 1);
        $athletes = $this->entries->flatMap->athletes;

        return [
            'athletes' => $athletes->count(),
            'given' => $athletes->filter(fn ($a) => $holders->has($a->id))->count(),
            'held' => $held->count(),
            'missing_checked_in' => $this->entries->whereNotNull('checked_in_at')
                ->filter(fn (RaceEntry $e) => $e->athletes->contains(fn ($a) => ! $holders->has($a->id)))->count(),
            // ทีมคู่ที่สองใบเลขเดียวกัน แยกไม่ออกว่าใครเข้าเส้นชัย
            'same_number' => $this->entries->whereIn('id', $same->keys())->values(),
        ];
    }
}
