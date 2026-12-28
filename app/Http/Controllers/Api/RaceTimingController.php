<?php

namespace App\Http\Controllers\Api;

use App\Enums\RaceEntryStatus;
use App\Http\Controllers\Controller;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCard;
use App\Models\RaceCategory;
use App\Models\RaceEntry;
use App\Models\RacePassing;
use App\Models\RaceReader;
use App\Models\RaceResult;
use App\Models\RaceTimingToken;
use App\Services\Races\RaceCardFieldSync;
use App\Services\Races\RaceTimingIngest;
use App\Support\RaceCourse;
use App\Support\RaceFieldSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * API ของ Race server (ระบบจับเวลา) ดู docs/race-timing-api.md
 *
 * Race server ดึง: race (ข้อมูลงานและจุดจับเวลา) tags (ทะเบียนการ์ด) start-list (รายชื่อตาม BIB)
 * Race server ส่ง: hits หรือ passings (การอ่านการ์ดระหว่างแข่ง) results (ผลทางการ) heartbeat (สถานะเครื่อง)
 * เครื่องในสนามที่ลงทะเบียนการ์ดและแสดงผลเอง (tools/race-bridge) ใช้ sync, passings (GET) และ cards
 * ทุกการส่งเข้าส่งซ้ำได้: passings กันซ้ำด้วย id ส่วน results เขียนทับผลเดิมของ BIB นั้น
 */
class RaceTimingController extends Controller
{
    public const MAX_PASSINGS = 500;

    public const MAX_RESULTS = 1000;

    public const MAX_CARD_OPERATIONS = 100;

    /** เครื่องในสนามถามทะเบียนทุกไม่กี่วินาที เวลา "ดึงล่าสุด" บันทึกห่างกันเท่านี้ก็พอ */
    private const PULLED_EVERY_SECONDS = 10;

    protected function token(Request $request): RaceTimingToken
    {
        return $request->attributes->get('raceTimingToken');
    }

    protected function raceOf(Request $request): Race
    {
        return $this->token($request)->race;
    }

    protected static function iso(?\DateTimeInterface $at): ?string
    {
        return $at ? CarbonImmutable::instance($at)->format('Y-m-d\TH:i:s.vP') : null;
    }

    /** ใบที่ชำระแล้วของงาน คีย์ด้วย BIB */
    protected function entriesByBib(Race $race): Collection
    {
        return $race->entries()
            ->where('status', RaceEntryStatus::Confirmed->value)
            ->whereNotNull('bib')
            ->get()
            ->keyBy(fn (RaceEntry $e) => RaceEntry::bibKey($e->bib));
    }

    /** GET race: ข้อมูลงาน จุดจับเวลา ประเภท กลุ่มอายุ และเวลาเซิร์ฟเวอร์ (ไว้เทียบนาฬิกา) */
    public function race(Request $request): JsonResponse
    {
        $race = $this->raceOf($request);

        return response()->json(['data' => [
            'race' => [
                'slug' => $race->slug,
                'title' => $race->title(),
                'edition' => $race->edition,
                'starts_at' => self::iso($race->event_starts_at),
                'timezone' => config('app.timezone'),
                'results_final' => $race->results_final_at !== null,
            ],
            'checkpoints' => RaceCourse::checkpoints($race),
            // Reader ID → จุดที่ทีมงานจับคู่ไว้ในหลังบ้าน (null = ยังไม่จับคู่)
            'readers' => $race->readers()->orderBy('code')->get()->map(fn (RaceReader $r) => ['id' => $r->code, 'checkpoint' => $r->checkpoint])->values(),
            'categories' => $race->categories()->reorder()->orderBy('sort_order')->orderBy('id')->get()->map(fn (RaceCategory $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'team_size' => $c->team_size,
                'gender_rule' => $c->gender_rule?->value,
                'youth' => $c->requiresGuardian(),
                'age_grouped' => (bool) $c->age_grouped,
            ])->values(),
            'age_groups' => $race->ageGroupList(),
            'server_time' => self::iso(now()),
        ]]);
    }

    /**
     * GET start-list: ใบที่ชำระแล้วทั้งหมด หนึ่งรายการต่อหนึ่ง BIB (ทีมคู่ใช้ BIB เดียว)
     * ไม่มีเบอร์โทร อีเมล หรือข้อมูลสุขภาพ รองรับ ETag: ส่ง If-None-Match มา ถ้าไม่เปลี่ยนได้ 304
     */
    public function startList(Request $request): JsonResponse|Response
    {
        $race = $this->raceOf($request);

        $entries = $race->entries()
            ->where('status', RaceEntryStatus::Confirmed->value)
            ->with(['category', 'athletes', 'heldCards'])
            ->get()
            ->sortBy(fn (RaceEntry $e) => [$e->bib === null, (int) $e->bib, (string) $e->bib, $e->reference])
            ->values();

        $usesCards = $race->cards()->exists();

        $data = $entries->map(fn (RaceEntry $e) => [
            'reference' => $e->reference,
            'bib' => $e->bib,
            'bib_label' => $e->bibLabel(),
            // การ์ดที่ลงทะเบียนไว้ งานที่ยังไม่ลงทะเบียนการ์ดเลยใช้ Minor = BIB
            'card_minor' => $usesCards ? $e->heldCards->first()?->minor : (ctype_digit((string) $e->bib) ? (int) $e->bib : null),
            'card_minors' => $e->heldCards->pluck('minor')->unique()->values(),
            'category_id' => $e->race_category_id,
            'category' => $e->category?->name,
            'team_size' => $e->category?->team_size,
            'team_name' => $e->team_name,
            'display_name' => $e->displayName(),
            'age_group' => $e->age_group,
            'checked_in' => $e->checked_in_at !== null,
            'athletes' => $e->athletes->sortBy('position')->values()->map(fn (RaceAthlete $a) => [
                'position' => $a->position,
                'first_name' => $a->first_name,
                'last_name' => $a->last_name,
                'nickname' => $a->nickname,
                'gender' => $a->gender,
                'birth_year' => $a->birth_date?->year,
                // เวลาวิ่ง 5 กม. ปกติที่ผู้แข่งกรอกตอนสมัคร (นาที) ใช้จัดรอบปล่อยตัวได้
                'run_5k_minutes' => $a->run_5k_minutes,
                'photo_url' => $a->photoUrl() ? url($a->photoUrl()) : null,
            ]),
        ])->all();

        return $this->registry($request, $data, fn () => [
            'data' => $data,
            'meta' => [
                'count' => count($data),
                'missing_bib' => $entries->whereNull('bib')->count(),
                'generated_at' => self::iso(now()),
            ],
        ]);
    }

    /**
     * POST passings: เวลาผ่านประตู ครั้งละไม่เกิน 500 รายการ
     * บอกตัวผู้แข่งด้วย minor (การ์ด) หรือ bib และบอกจุดด้วย reader (Reader ID) หรือ checkpoint อย่างใดอย่างหนึ่ง
     * รายการที่ผิดถูกปัดตกทีละรายการ (ที่เหลือเก็บตามปกติ) รายการที่ id ซ้ำนับเป็น duplicates ไม่ error
     */
    public function passings(Request $request, RaceTimingIngest $ingest): JsonResponse
    {
        $request->validate([
            'passings' => ['required', 'array', 'min:1', 'max:'.self::MAX_PASSINGS],
            'passings.*' => ['array'],
        ]);

        return response()->json($ingest->store($this->raceOf($request), $request->input('passings')) + ['server_time' => self::iso(now())]);
    }

    /** POST hits: payload ของ MQTT hyb/reader/<Reader-ID>/hit ส่งต่อมาได้ตรง ๆ {"hits": [{"r":"A1","b":45,"t":…}]} */
    public function hits(Request $request, RaceTimingIngest $ingest): JsonResponse
    {
        $request->validate([
            'hits' => ['required', 'array', 'min:1', 'max:'.self::MAX_PASSINGS],
            'hits.*' => ['array'],
        ]);

        $passings = array_map(RaceTimingIngest::fromHit(...), array_values($request->input('hits')));

        return response()->json($ingest->store($this->raceOf($request), $passings) + ['server_time' => self::iso(now())]);
    }

    /**
     * GET tags: ทะเบียนการ์ด ชื่อช่องตรงกับกลุ่ม tags ของเอกสาร ESP32/Beacon (minor major ownerName bibNumber bibLabel)
     * หนึ่งรายการต่อหนึ่ง Minor ทีมคู่ที่ใช้เลขเดียวกันรวมชื่อเป็นรายการเดียว รองรับ ETag
     */
    public function tags(Request $request): JsonResponse|Response
    {
        $race = $this->raceOf($request);

        $tags = $race->cards()->held()->with(['entry.category', 'athlete'])->orderBy('minor')->orderBy('id')->get()
            ->filter(fn (RaceCard $c) => (bool) $c->entry?->isConfirmed())
            ->groupBy('minor')
            ->map(function (Collection $cards) {
                /** @var RaceCard $card */
                $card = $cards->first();
                $e = $card->entry;

                return [
                    'minor' => $card->minor,
                    'major' => $card->major,
                    'ownerName' => $cards->map(fn (RaceCard $c) => $c->athlete->fullName())->implode(' & '),
                    'bibNumber' => ctype_digit((string) $e->bib) ? (int) $e->bib : null,
                    'bibLabel' => $e->bibLabel(),
                    'registeredAt' => self::iso($card->registered_at),
                    'verified' => $cards->every(fn (RaceCard $c) => $c->verified_at !== null),
                    'reference' => $e->reference,
                    'teamName' => $e->team_name,
                    'categoryId' => $e->race_category_id,
                    'category' => $e->category?->name,
                ];
            })
            ->values()->all();
        $history = $this->cardHistory($race);

        return $this->registry($request, [$tags, $history], fn () => [
            'tags' => $tags,
            'history' => $history,
            'count' => count($tags),
            'refreshedAt' => self::iso(now()),
        ]);
    }

    /**
     * ใครถือการ์ดใบไหนช่วงไหน การ์ดใช้วน Minor เดียวจึงมีหลายคนในวันเดียว
     * เวลาที่อ่านได้เป็นของคนที่ from <= t < until (from ว่าง = คนแรกของการ์ดใบนั้น นับตั้งแต่ต้นวัน)
     *
     * @return list<array<string, mixed>>
     */
    protected function cardHistory(Race $race): array
    {
        return $race->cards()->real()->with(['entry', 'athlete'])->orderBy('id')->get()
            ->filter(fn (RaceCard $c) => (bool) $c->entry?->isConfirmed())
            ->groupBy('minor')->sortKeys()
            ->flatMap(function (Collection $cards) {
                $cards = $cards->sortBy(fn (RaceCard $c) => [$c->countsFrom()->getTimestamp(), $c->id])->values();

                return $cards->map(function (RaceCard $c, int $i) use ($cards) {
                    // คนใหม่รับต่อเมื่อไร ช่วงของคนก่อนจบทันที (ทีมคู่ที่ใช้เลขเดียวกันถือพร้อมกันได้)
                    $next = $cards->slice($i + 1)->first(fn (RaceCard $n) => $n->race_entry_id !== $c->race_entry_id);

                    return [
                        'minor' => $c->minor,
                        'bibNumber' => ctype_digit((string) $c->entry->bib) ? (int) $c->entry->bib : null,
                        'bibLabel' => $c->entry->bibLabel(),
                        'ownerName' => $c->athlete->fullName(),
                        'reference' => $c->entry->reference,
                        'from' => $i === 0 ? null : self::iso($c->countsFrom()),
                        'until' => self::iso(collect([$c->released_at, $next?->countsFrom()])->filter()->min()),
                    ];
                });
            })
            ->values()->all();
    }

    /** ตอบทะเบียนพร้อม ETag และจำไว้ว่า Race server ดึงไปล่าสุดเมื่อไร (แดชบอร์ดแสดงเวลาซิงก์) */
    protected function registry(Request $request, array $content, \Closure $body): JsonResponse|Response
    {
        $etag = '"'.md5(json_encode($content)).'"';
        $token = $this->token($request);

        if (! $token->registry_pulled_at?->gt(now()->subSeconds(self::PULLED_EVERY_SECONDS))) {
            $token->forceFill(['registry_pulled_at' => now()])->saveQuietly();
        }

        return trim((string) $request->header('If-None-Match')) === $etag
            ? response('', 304, ['ETag' => $etag])
            : response()->json($body(), 200, ['ETag' => $etag]);
    }

    /** GET sync: รายชื่อ ทะเบียนการ์ด จุดของเครื่องอ่าน และผลที่เจ้าหน้าที่ใส่เอง ครบในคำขอเดียว รองรับ ETag */
    public function sync(Request $request): JsonResponse|Response
    {
        $data = RaceFieldSnapshot::build($this->raceOf($request));

        return $this->registry($request, $data, fn () => ['data' => $data, 'server_time' => self::iso(now())]);
    }

    /**
     * GET passings?after=<id>: เวลาที่เว็บเก็บไว้แล้ว เรียงตามลำดับที่ได้รับ ให้เครื่องในสนามที่เพิ่งเปิดหรือเปลี่ยนเครื่องมีข้อมูลครบ
     * event ใช้กติกาเดียวกับ hits (Reader:boot:seq) เครื่องในสนามจึงรู้ว่ารายการไหนมีอยู่แล้ว
     */
    public function recordedPassings(Request $request): JsonResponse
    {
        $after = max(0, (int) $request->query('after'));
        $rows = $this->raceOf($request)->passings()
            ->where('id', '>', $after)->where('event_id', 'not like', RacePassing::STAFF_FINISH.'%')
            ->orderBy('id')->limit(self::MAX_RESULTS)->get();

        return response()->json([
            'data' => $rows->map(fn (RacePassing $p) => [
                'id' => $p->id,
                'event' => $p->event_id,
                'reader' => $p->reader,
                'minor' => $p->minor,
                'bib' => $p->bib,
                'checkpoint' => $p->checkpoint,
                'at_ms' => (int) $p->passed_at->getTimestampMs(),
            ]),
            'next' => $rows->last()?->id ?? $after,
            'more' => $rows->count() === self::MAX_RESULTS,
        ]);
    }

    /** POST cards: ลงทะเบียนและรับคืนการ์ดที่ทำบนเครื่องในสนาม ตอบผลทีละรายการ ส่งซ้ำได้ (ดู RaceCardFieldSync) */
    public function cards(Request $request, RaceCardFieldSync $sync): JsonResponse
    {
        $request->validate([
            'operations' => ['required', 'array', 'min:1', 'max:'.self::MAX_CARD_OPERATIONS],
            'operations.*' => ['array'],
        ]);

        return response()->json([
            'results' => $sync->apply($this->token($request), $request->input('operations')),
            'server_time' => self::iso(now()),
        ]);
    }

    /**
     * POST results: ผลทางการ ส่งทั้งงานหรือบางส่วนก็ได้ เขียนทับผลเดิมของ BIB นั้น
     * final=true เปลี่ยนหน้าผลเป็น "ผลทางการ" final=false เปิดกลับเป็นผลสด ไม่ส่ง = คงเดิม
     */
    public function results(Request $request): JsonResponse
    {
        $race = $this->raceOf($request);
        $data = $request->validate([
            'final' => ['sometimes', 'boolean'],
            'results' => ['present', 'array', 'max:'.self::MAX_RESULTS],
            'results.*.bib' => ['required', 'regex:/^[A-Za-z0-9-]{1,20}$/'],
            'results.*.status' => ['required', Rule::in(RaceResult::STATUSES)],
            'results.*.total_ms' => ['nullable', 'integer', 'min:0', 'max:86400000', 'required_if:results.*.status,finished'],
            'results.*.penalty_ms' => ['nullable', 'integer', 'min:0', 'max:86400000'],
            'results.*.splits' => ['nullable', 'array'],
            'results.*.splits.*' => ['integer', 'min:0', 'max:86400000'],
            'results.*.rank_category' => ['nullable', 'integer', 'min:1'],
            'results.*.rank_age_group' => ['nullable', 'integer', 'min:1'],
            'results.*.note' => ['nullable', 'string', 'max:255'],
        ]);

        $known = $this->entriesByBib($race);
        $saved = 0;
        $unmatched = [];

        DB::transaction(function () use ($data, $race, $known, &$saved, &$unmatched) {
            foreach ($data['results'] as $r) {
                $entry = $known->get(RaceEntry::bibKey((string) $r['bib']));

                if (! $entry) {
                    $unmatched[] = (string) $r['bib'];

                    continue;
                }

                $splits = collect($r['splits'] ?? [])
                    ->mapWithKeys(fn ($ms, $code) => [strtoupper((string) $code) => (int) $ms])
                    ->filter(fn ($ms, $code) => preg_match(RaceCourse::CODE_PATTERN, $code))
                    ->all();

                RaceResult::updateOrCreate(
                    ['race_id' => $race->id, 'race_entry_id' => $entry->id],
                    [
                        'status' => $r['status'],
                        'total_ms' => $r['status'] === 'finished' ? $r['total_ms'] : ($r['total_ms'] ?? null),
                        'penalty_ms' => $r['penalty_ms'] ?? 0,
                        'splits' => $splits ?: null,
                        'rank_category' => $r['rank_category'] ?? null,
                        'rank_age_group' => $r['rank_age_group'] ?? null,
                        'note' => $r['note'] ?? null,
                    ],
                );
                $saved++;
            }

            if (array_key_exists('final', $data)) {
                $race->forceFill(['results_final_at' => $data['final'] ? ($race->results_final_at ?? now()) : null])->save();
            }
        });

        return response()->json([
            'saved' => $saved,
            'unmatched_bibs' => array_values(array_unique($unmatched)),
            'final' => $race->fresh()->results_final_at !== null,
            'server_time' => self::iso(now()),
        ]);
    }

    /** POST heartbeat: สถานะของ Race server แสดงในแดชบอร์ดทีมจัดงาน ตอบเวลาเซิร์ฟเวอร์กลับไปเทียบนาฬิกา */
    public function heartbeat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'readers_online' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'readers_total' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'queue_size' => ['nullable', 'integer', 'min:0'],
            'last_read_at' => ['nullable', 'date'],
            'clock_offset_ms' => ['nullable', 'integer'],
            'software' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:255'],
            // สถานะรายเครื่องจาก hyb/reader/<Reader-ID>/hb
            'readers' => ['nullable', 'array', 'max:200'],
            'readers.*.id' => ['required', 'string', 'max:40'],
            'readers.*.online' => ['nullable', 'boolean'],
            'readers.*.last_seen_at' => ['nullable', 'date'],
        ]);

        if ($readers = $data['readers'] ?? null) {
            $data['readers_online'] ??= collect($readers)->filter(fn (array $r) => $r['online'] ?? true)->count();
            $data['readers_total'] ??= count($readers);
            RaceReader::markSeen($this->raceOf($request), collect($readers)->mapWithKeys(fn (array $r) => [trim($r['id']) => [
                'seen' => match (true) {
                    filled($r['last_seen_at'] ?? null) => CarbonImmutable::parse($r['last_seen_at'])->setTimezone(config('app.timezone'))->min(now()),
                    $r['online'] ?? true => CarbonImmutable::now(),
                    default => null,
                },
                'online' => isset($r['online']) ? (bool) $r['online'] : null,
            ]])->all());
        }

        $this->token($request)->forceFill([
            'last_status' => array_diff_key($data, ['readers' => 1]),
            'last_status_at' => now(),
            'last_used_at' => now(),
            'last_ip' => $request->ip(),
        ])->save();

        return response()->json(['ok' => true, 'server_time' => self::iso(now())]);
    }
}
