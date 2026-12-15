<?php

namespace App\Support;

use App\Enums\RaceEntryStatus;
use App\Models\Race;
use App\Models\RaceEntry;
use App\Models\RacePassing;
use App\Models\RaceResult;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * ผลสดและผลทางการของงาน คำนวณจากเวลาผ่านประตู (race_passings) ของใบที่ชำระแล้ว
 *
 * - ออกตัว = START ครั้งสุดท้ายก่อนผ่านประตูอื่น (ยืนรอในคอกปล่อยตัวได้ เครื่องอ่านจะเห็นหลายครั้ง)
 * - ประตูอื่นใช้ครั้งแรกหลังออกตัว (เลน A กับ B ส่งซ้ำกันก็ใช้ครั้งแรก)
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

    /** @var Collection<string, Collection<int, RacePassing>> */
    protected Collection $passings;

    protected ?Collection $rows = null;

    public function __construct(public readonly Race $race, ?CarbonInterface $now = null)
    {
        $this->now = CarbonImmutable::instance($now ?? now());
        $this->checkpoints = RaceCourse::checkpoints($race);
        $this->order = array_column($this->checkpoints, 'order', 'code');
        $this->entries = $race->entries()
            ->where('status', RaceEntryStatus::Confirmed->value)
            ->with(['category', 'athletes'])
            ->get();
        $this->results = $race->results()->get()->keyBy('race_entry_id');
        $this->passings = $race->passings()
            ->orderBy('passed_at')
            ->orderBy('id')
            ->get(['id', 'bib', 'checkpoint', 'passed_at', 'reader'])
            ->groupBy('bib');
    }

    public function hasData(): bool
    {
        return $this->passings->isNotEmpty() || $this->results->isNotEmpty();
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
        $passings = filled($e->bib) ? ($this->passings->get((string) $e->bib) ?? collect()) : collect();
        $firstOther = $passings->first(fn (RacePassing $p) => $p->checkpoint !== RaceCourse::START);
        $start = $passings
            ->filter(fn (RacePassing $p) => $p->checkpoint === RaceCourse::START && (! $firstOther || $p->passed_at->lte($firstOther->passed_at)))
            ->last()?->passed_at;

        $times = $start ? [RaceCourse::START => $start] : [];

        foreach ($passings as $p) {
            if ($p->checkpoint === RaceCourse::START || isset($times[$p->checkpoint]) || ($start && $p->passed_at->lt($start))) {
                continue;
            }

            $times[$p->checkpoint] = $p->passed_at;
        }

        $splits = $start ? array_map(fn ($t) => (int) round($start->diffInMilliseconds($t)), $times) : [];
        $course = array_filter($times, fn ($code) => isset($this->order[$code]), ARRAY_FILTER_USE_KEY);
        $last = $course ? array_key_last(collect($course)->sortBy(fn ($t, $code) => $this->order[$code])->all()) : null;
        $finished = isset($times[RaceCourse::FINISH]) && $start;

        $row = [
            'entry' => $e,
            'bib' => $e->bib,
            'status' => $finished ? 'finished' : ($course ? 'running' : 'not_started'),
            'official' => false,
            'start_at' => $start,
            'last_code' => $last,
            'last_at' => $last ? $times[$last] : null,
            'progress' => $last !== null ? $this->order[$last] : -1,
            'splits' => $splits,
            'total_ms' => $finished ? $splits[RaceCourse::FINISH] : null,
            'elapsed_ms' => ! $finished && $start ? (int) round($start->diffInMilliseconds($this->now)) : null,
            'penalty_ms' => 0,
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
                'penalty_ms' => $official->penalty_ms,
                'splits' => $official->splits ?: $splits,
                'rank_age_group' => $official->rank_age_group,
                'given_rank' => $official->rank_category,
                'progress' => $official->status === 'finished' ? count($this->checkpoints) - 1 : $row['progress'],
            ]);
        }

        return $row;
    }

    /** เรียงในประเภทเดียวกันแล้วใส่อันดับ (เข้าเส้นชัยและกำลังแข่งเท่านั้นที่มีอันดับ) */
    protected function rank(Collection $group): Collection
    {
        $sorted = $group->sort(function (array $a, array $b) {
            return [self::STATUS_ORDER[$a['status']] ?? 9, $a['given_rank'] ?? PHP_INT_MAX, $a['total_ms'] ?? PHP_INT_MAX, -$a['progress'], $a['last_at']?->getTimestamp() ?? PHP_INT_MAX, (int) $a['bib'], $a['entry']->id]
                <=> [self::STATUS_ORDER[$b['status']] ?? 9, $b['given_rank'] ?? PHP_INT_MAX, $b['total_ms'] ?? PHP_INT_MAX, -$b['progress'], $b['last_at']?->getTimestamp() ?? PHP_INT_MAX, (int) $b['bib'], $b['entry']->id];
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
        ], RaceCourse::segments($this->race));
    }

    public function checkpointLabel(?string $code): string
    {
        if ($code === null) {
            return 'ยังไม่ออกตัว';
        }

        return collect($this->checkpoints)->firstWhere('code', $code)['label'] ?? $code;
    }

    /** @return array{not_started: int, running: int, finished: int, out: int} */
    public function counts(): array
    {
        $byStatus = $this->rows()->countBy('status');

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
     * @return list<array{label: string, kind: string, count: int}>
     */
    public function onCourse(): array
    {
        $running = $this->rows()->where('status', 'running');

        return array_map(fn (array $seg) => [
            'label' => $seg['label'],
            'kind' => $seg['kind'],
            'count' => $running->where('last_code', $seg['from'])->count(),
        ], RaceCourse::segments($this->race));
    }

    /**
     * การผ่านประตูล่าสุด พร้อมใบสมัครของ BIB นั้น (ถ้ามี)
     *
     * @return Collection<int, array{passing: RacePassing, entry: ?RaceEntry, label: string}>
     */
    public function latest(int $limit = 10): Collection
    {
        $byBib = $this->entries->filter(fn (RaceEntry $e) => filled($e->bib))->keyBy(fn (RaceEntry $e) => (string) $e->bib);

        // เลน A กับ B อ่านการ์ดเดียวกันที่ประตูเดียวกัน แสดงครั้งเดียว (ครั้งแรกที่ผ่าน)
        return $this->race->passings()
            ->latest('passed_at')
            ->latest('id')
            ->limit($limit * 4)
            ->get()
            ->reverse()
            ->unique(fn (RacePassing $p) => $p->bib.'|'.$p->checkpoint)
            ->reverse()
            ->take($limit)
            ->values()
            ->map(fn (RacePassing $p) => ['passing' => $p, 'entry' => $byBib->get($p->bib), 'label' => $this->checkpointLabel($p->checkpoint)]);
    }

    /** heartbeat ห่างเกินนี้ถือว่า Race server ขาดการติดต่อ */
    public const HEARTBEAT_STALE_SECONDS = 90;

    /**
     * สถานะการเชื่อมต่อของ Race server: heartbeat ล่าสุด การผ่านประตูล่าสุด ความหน่วงกว่าข้อมูลจะถึงเว็บ และ BIB ที่ไม่ตรงกับใบสมัคร
     *
     * @return array{token: bool, online: bool, seen_at: ?CarbonInterface, beat_at: ?CarbonInterface, status: ?array, last_passing_at: ?CarbonInterface, lag_seconds: ?int, passings: int, unmatched: list<string>}
     */
    public function timing(): array
    {
        $tokens = $this->race->timingTokens()->whereNull('revoked_at')->get();
        $beat = $tokens->filter(fn ($t) => $t->last_status_at)->sortByDesc(fn ($t) => $t->last_status_at->getTimestamp())->first();
        $latest = $this->race->passings()->latest('passed_at')->latest('id')->first(['passed_at', 'created_at']);
        $known = $this->entries->pluck('bib')->filter()->map(fn ($b) => (string) $b)->flip();

        return [
            'token' => $tokens->isNotEmpty(),
            'online' => $beat !== null && $beat->last_status_at->gt($this->now->subSeconds(self::HEARTBEAT_STALE_SECONDS)),
            'seen_at' => $tokens->max('last_used_at'),
            'beat_at' => $beat?->last_status_at,
            'status' => $beat?->last_status,
            'last_passing_at' => $latest?->passed_at,
            // ข้อมูลล่าสุดถึงเว็บช้ากว่าเวลาผ่านประตูกี่วินาที (ส่งย้อนคิวหลังเน็ตหลุดจะสูง)
            'lag_seconds' => $latest?->created_at ? max(0, (int) round($latest->passed_at->diffInSeconds($latest->created_at))) : null,
            'passings' => $this->passings->sum(fn ($g) => $g->count()),
            'unmatched' => $this->passings->keys()->reject(fn ($bib) => $known->has((string) $bib))->map(fn ($b) => (string) $b)->values()->all(),
        ];
    }
}
