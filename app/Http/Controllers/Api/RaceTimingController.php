<?php

namespace App\Http\Controllers\Api;

use App\Enums\RaceEntryStatus;
use App\Http\Controllers\Controller;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCategory;
use App\Models\RaceEntry;
use App\Models\RaceResult;
use App\Models\RaceTimingToken;
use App\Support\RaceCourse;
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
 * ทางเข้า: race (ข้อมูลงานและจุดจับเวลา) start-list (รายชื่อตาม BIB)
 * ทางออก: passings (เวลาผ่านประตูระหว่างแข่ง) results (ผลทางการ) heartbeat (สถานะเครื่อง)
 * ทุกการส่งเข้าส่งซ้ำได้: passings กันซ้ำด้วย id ส่วน results เขียนทับผลเดิมของ BIB นั้น
 */
class RaceTimingController extends Controller
{
    public const MAX_PASSINGS = 500;

    public const MAX_RESULTS = 1000;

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
            ->keyBy(fn (RaceEntry $e) => (string) $e->bib);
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
     * GET start-list: ใบที่ชำระแล้วทั้งหมด หนึ่งรายการต่อหนึ่ง BIB (ทีมคู่ใช้ BIB เดียว การ์ดทั้งสองใบตั้ง Minor = BIB)
     * ไม่มีเบอร์โทร อีเมล หรือข้อมูลสุขภาพ รองรับ ETag: ส่ง If-None-Match มา ถ้าไม่เปลี่ยนได้ 304
     */
    public function startList(Request $request): JsonResponse|Response
    {
        $race = $this->raceOf($request);

        $entries = $race->entries()
            ->where('status', RaceEntryStatus::Confirmed->value)
            ->with(['category', 'athletes'])
            ->get()
            ->sortBy(fn (RaceEntry $e) => [$e->bib === null, (int) $e->bib, (string) $e->bib, $e->reference])
            ->values();

        $data = $entries->map(fn (RaceEntry $e) => [
            'reference' => $e->reference,
            'bib' => $e->bib,
            'card_minor' => ctype_digit((string) $e->bib) ? (int) $e->bib : null,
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

        $etag = '"'.md5(json_encode($data)).'"';

        if (trim((string) $request->header('If-None-Match')) === $etag) {
            return response('', 304, ['ETag' => $etag]);
        }

        return response()->json([
            'data' => $data,
            'meta' => [
                'count' => count($data),
                'missing_bib' => $entries->whereNull('bib')->count(),
                'generated_at' => self::iso(now()),
            ],
        ], 200, ['ETag' => $etag]);
    }

    /**
     * POST passings: เวลาผ่านประตู ครั้งละไม่เกิน 500 รายการ
     * รายการที่ผิดถูกปัดตกทีละรายการ (ที่เหลือเก็บตามปกติ) รายการที่ id ซ้ำนับเป็น duplicates ไม่ error
     * BIB ที่ยังไม่ตรงกับใบไหนก็เก็บไว้ (ออก BIB ทีหลังได้) และแจ้งกลับใน unmatched_bibs
     */
    public function passings(Request $request): JsonResponse
    {
        $race = $this->raceOf($request);
        $request->validate([
            'passings' => ['required', 'array', 'min:1', 'max:'.self::MAX_PASSINGS],
            'passings.*' => ['array'],
        ]);

        $earliest = ($race->event_starts_at ?? now())->copy()->subDay();
        $latest = ($race->event_starts_at ?? now())->copy()->addDays(2);
        $rows = [];
        $rejected = [];
        $now = now()->format('Y-m-d H:i:s.v');

        foreach ($request->input('passings') as $i => $p) {
            $id = trim((string) ($p['id'] ?? ''));
            $bib = trim((string) ($p['bib'] ?? ''));
            $code = strtoupper(trim((string) ($p['checkpoint'] ?? '')));
            $reason = match (true) {
                ! preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $id) => 'invalid_id',
                ! preg_match('/^[A-Za-z0-9-]{1,20}$/', $bib) => 'invalid_bib',
                ! preg_match(RaceCourse::CODE_PATTERN, $code) => 'invalid_checkpoint',
                default => null,
            };
            $at = null;

            if (! $reason) {
                try {
                    $at = CarbonImmutable::parse((string) ($p['at'] ?? ''))->setTimezone(config('app.timezone'));
                } catch (\Throwable) {
                    $reason = 'invalid_time';
                }

                if (! $reason && (blank($p['at'] ?? null) || $at->lt($earliest) || $at->gt($latest))) {
                    $reason = blank($p['at'] ?? null) ? 'invalid_time' : 'time_out_of_range';
                }
            }

            if ($reason) {
                $rejected[] = ['index' => $i, 'id' => $id ?: null, 'reason' => $reason];

                continue;
            }

            $rows[$id] = [
                'race_id' => $race->id,
                'event_id' => $id,
                'bib' => $bib,
                'checkpoint' => $code,
                'passed_at' => $at->format('Y-m-d H:i:s.v'),
                'reader' => isset($p['reader']) ? mb_substr((string) $p['reader'], 0, 40) : null,
                'card' => isset($p['card']) ? mb_substr((string) $p['card'], 0, 40) : null,
                'rssi' => isset($p['rssi']) && is_numeric($p['rssi']) ? max(-128, min(127, (int) $p['rssi'])) : null,
                'created_at' => $now,
            ];
        }

        $accepted = 0;

        foreach (array_chunk(array_values($rows), 250) as $chunk) {
            $accepted += DB::table('race_passings')->insertOrIgnore($chunk);
        }

        $known = $this->entriesByBib($race);

        return response()->json([
            'accepted' => $accepted,
            'duplicates' => count($request->input('passings')) - count($rejected) - $accepted,
            'rejected' => $rejected,
            'unmatched_bibs' => collect($rows)->pluck('bib')->unique()->reject(fn ($bib) => $known->has($bib))->values(),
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
                $entry = $known->get((string) $r['bib']);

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
        ]);

        $this->token($request)->forceFill([
            'last_status' => $data,
            'last_status_at' => now(),
            'last_used_at' => now(),
            'last_ip' => $request->ip(),
        ])->save();

        return response()->json(['ok' => true, 'server_time' => self::iso(now())]);
    }
}
