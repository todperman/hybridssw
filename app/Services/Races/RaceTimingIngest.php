<?php

namespace App\Services\Races;

use App\Enums\RaceEntryStatus;
use App\Models\Race;
use App\Models\RaceCard;
use App\Models\RaceEntry;
use App\Models\RaceReader;
use App\Support\RaceCourse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * รับการอ่านการ์ดจาก Race server เข้าเว็บ ใช้ร่วมกันระหว่าง POST passings (รูปแบบของเว็บ)
 * และ POST hits (payload ของ MQTT hyb/reader/<Reader-ID>/hit ส่งต่อมาได้ทั้งก้อน)
 *
 * ผิดรายการไหนปัดตกรายการนั้น ที่เหลือเก็บตามปกติ ส่งซ้ำด้วย id เดิมเก็บครั้งเดียว
 * การ์ดที่ยังไม่อยู่ในทะเบียนและเครื่องอ่านที่ยังไม่จับคู่ก็เก็บไว้ จับคู่ทีหลังแล้วผลขึ้นให้เอง
 */
class RaceTimingIngest
{
    /** ข้อมูลจากโต๊ะลงทะเบียนที่เก่ากว่านี้ (ค้างคิวมา) ไม่ใช่การ์ดที่วางอยู่ตอนนี้ */
    private const DESK_MAX_AGE_SECONDS = 60;

    /**
     * payload hit ของเครื่องอ่าน: r=Reader ID b=Minor t=epoch ms d=ช่วงที่ตรวจพบ boot+seq=กันซ้ำ
     *
     * @return array<string, mixed>
     */
    public static function fromHit(mixed $hit): array
    {
        $hit = is_array($hit) ? $hit : [];
        $reader = trim((string) self::scalar($hit['r'] ?? ''));
        $minor = self::scalar($hit['b'] ?? null);
        $t = self::scalar($hit['t'] ?? null);

        return [
            'id' => isset($hit['boot'], $hit['seq'])
                ? $reader.':'.self::scalar($hit['boot']).':'.self::scalar($hit['seq'])
                : $reader.':'.$minor.':'.$t,
            'minor' => $minor,
            'reader' => $reader,
            'at' => is_numeric($t) ? CarbonImmutable::createFromTimestampMs((int) $t)->toIso8601ZuluString('millisecond') : null,
            'rssi' => $hit['rssi'] ?? null,
            'duration_ms' => $hit['d'] ?? null,
        ];
    }

    /**
     * @param  list<mixed>  $passings
     * @return array<string, mixed>
     */
    public function store(Race $race, array $passings): array
    {
        $now = CarbonImmutable::now();
        $event = CarbonImmutable::instance($race->event_starts_at ?? $now);
        // ซ้อมก่อนวันงานได้ แต่เวลาที่หลุดไปไกล (นาฬิกาเครื่องอ่านไม่ได้ตั้ง) ไม่รับ
        $earliest = $event->subDay()->min($now->subDay());
        $latest = $event->addDays(2)->max($now->addMinutes(5));
        $points = $race->readers()->pluck('checkpoint', 'code')->all();
        $rows = $desk = $readers = $rejected = [];

        foreach (array_values($passings) as $i => $p) {
            $row = $this->row($race, is_array($p) ? $p : [], $earliest, $latest);

            if (is_string($row)) {
                $id = is_array($p) ? trim((string) self::scalar($p['id'] ?? '')) : '';
                $rejected[] = ['index' => $i, 'id' => $id ?: null, 'reason' => $row];

                continue;
            }

            $at = $row['at'];
            $code = $row['reader'];

            if ($code !== null) {
                $seen = $at->min($now);
                $points[$code] ??= RaceCourse::guessPoint($race, $code);
                $readers[$code]['seen'] = isset($readers[$code]) ? $readers[$code]['seen']->max($seen) : $seen;
                $readers[$code]['hit'] = $readers[$code]['seen'];

                if ($row['checkpoint'] === null && $points[$code] === RaceCourse::DESK) {
                    $desk[] = $row;

                    continue;
                }
            }

            $rows[$row['event_id']] = array_merge(array_diff_key($row, ['at' => 1]), ['created_at' => $now->format('Y-m-d H:i:s.v')]);
        }

        RaceReader::markSeen($race, $readers);
        $accepted = $this->storeDesk($race, $desk, $now);

        foreach (array_chunk(array_values($rows), 250) as $chunk) {
            $accepted += DB::table('race_passings')->insertOrIgnore($chunk);
        }

        $this->confirmCards($race, $rows, $now);

        return [
            'accepted' => $accepted,
            'duplicates' => max(0, count($passings) - count($rejected) - $accepted),
            'rejected' => $rejected,
            ...$this->unmatched($race, $rows),
            'unmapped_readers' => collect($rows)->filter(fn ($r) => $r['checkpoint'] === null && ($points[$r['reader']] ?? null) === null)
                ->pluck('reader')->unique()->values()->all(),
        ];
    }

    /** @return array<string, mixed>|string แถวพร้อมเก็บ หรือเหตุผลที่ปัดตก */
    private function row(Race $race, array $p, CarbonImmutable $earliest, CarbonImmutable $latest): array|string
    {
        $id = trim((string) self::scalar($p['id'] ?? ''));
        $bib = trim((string) self::scalar($p['bib'] ?? ''));
        $minor = self::scalar($p['minor'] ?? null);
        $code = strtoupper(trim((string) self::scalar($p['checkpoint'] ?? '')));
        $reader = mb_substr(trim((string) self::scalar($p['reader'] ?? '')), 0, 40);

        // staff: สงวนไว้ให้เวลาที่เจ้าหน้าที่ใส่เอง
        if (! preg_match('/^(?!staff:)[A-Za-z0-9._:-]{1,64}$/', $id)) {
            return 'invalid_id';
        }

        if ($minor !== null && $minor !== '' && ! (ctype_digit((string) $minor) && (int) $minor >= 1 && (int) $minor <= RaceCard::MINOR_MAX)) {
            return 'invalid_minor';
        }

        $minor = $minor === null || $minor === '' ? null : (int) $minor;

        if ($bib === '' ? $minor === null : ! preg_match('/^[A-Za-z0-9-]{1,20}$/', $bib)) {
            return 'invalid_bib';
        }

        // ไม่ส่งรหัสจุดได้เมื่อบอก Reader ID มา เว็บดูจุดจากการจับคู่เครื่องอ่านให้
        if ($code === '' ? $reader === '' : ! preg_match(RaceCourse::CODE_PATTERN, $code)) {
            return 'invalid_checkpoint';
        }

        try {
            $at = blank($p['at'] ?? null) ? null : CarbonImmutable::parse((string) self::scalar($p['at']))->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            $at = null;
        }

        if (! $at) {
            return 'invalid_time';
        }

        if ($at->lt($earliest) || $at->gt($latest)) {
            return 'time_out_of_range';
        }

        $number = fn ($v, int $min, int $max) => is_numeric($v = self::scalar($v)) ? max($min, min($max, (int) $v)) : null;

        return [
            'at' => $at,
            'race_id' => $race->id,
            'event_id' => $id,
            'bib' => $bib === '' ? null : RaceEntry::bibKey($bib),
            'minor' => $minor,
            'checkpoint' => $code === '' ? null : $code,
            'passed_at' => $at->format('Y-m-d H:i:s.v'),
            'reader' => $reader === '' ? null : $reader,
            'card' => filled($p['card'] ?? null) ? mb_substr((string) self::scalar($p['card']), 0, 40) : null,
            'rssi' => $number($p['rssi'] ?? null, -128, 127),
            'duration_ms' => $number($p['duration_ms'] ?? null, 0, 86400000),
        ];
    }

    /** การ์ดที่ลงทะเบียนโดยพิมพ์เลขเอง แล้วเครื่องอ่านจุดไหนก็ได้เห็นหลังจากนั้น = เลขตรงกับการ์ดจริง */
    private function confirmCards(Race $race, array $rows, CarbonImmutable $now): void
    {
        $seen = [];

        foreach ($rows as $row) {
            if ($row['minor'] !== null) {
                $seen[$row['minor']] = max($seen[$row['minor']] ?? '', $row['passed_at']);
            }
        }

        $cards = $seen === [] ? collect() : $race->cards()->held()->whereNull('verified_at')->whereIn('minor', array_keys($seen))->get()
            ->filter(fn (RaceCard $c) => $c->registered_at->format('Y-m-d H:i:s.v') <= $seen[$c->minor]);

        if ($cards->isNotEmpty()) {
            RaceCard::whereKey($cards->modelKeys())->update(['verified_at' => $now]);
        }
    }

    /** การ์ดที่โต๊ะลงทะเบียนเห็น: เก็บแค่ครั้งล่าสุด และยืนยันการ์ดที่ลงทะเบียนไว้แล้วว่ามีจริง */
    private function storeDesk(Race $race, array $desk, CarbonImmutable $now): int
    {
        $latest = [];

        foreach ($desk as $row) {
            $key = $row['reader'].'|'.$row['minor'];

            if ($row['minor'] !== null && $row['at']->gte($now->subSeconds(self::DESK_MAX_AGE_SECONDS)) && (! isset($latest[$key]) || $row['at']->gte($latest[$key]['at']))) {
                $latest[$key] = $row;
            }
        }

        if ($latest !== []) {
            DB::table('race_card_sightings')->upsert(array_map(fn (array $r) => [
                'race_id' => $race->id,
                'reader' => $r['reader'],
                'minor' => $r['minor'],
                'rssi' => $r['rssi'],
                'seen_at' => $r['at']->min($now)->format('Y-m-d H:i:s.v'),
            ], array_values($latest)), ['race_id', 'reader', 'minor'], ['rssi', 'seen_at']);

            $race->cards()->held()->whereNull('verified_at')->whereIn('minor', array_column($latest, 'minor'))->update(['verified_at' => $now]);
        }

        return count($desk);
    }

    /** @return array{unmatched_bibs: list<string>, unmatched_minors: list<int>} */
    private function unmatched(Race $race, array $rows): array
    {
        $rows = collect($rows);
        $bibs = $race->entries()->where('status', RaceEntryStatus::Confirmed->value)->whereNotNull('bib')->pluck('bib')
            ->mapWithKeys(fn (string $b) => ['#'.RaceEntry::bibKey($b) => true]);
        $minors = $race->cards()->distinct()->pluck('minor')->flip();
        $known = fn (array $r) => $r['minor'] !== null && ($minors->has($r['minor']) || ($minors->isEmpty() && $bibs->has('#'.$r['minor'])));

        return [
            'unmatched_bibs' => $rows->filter(fn ($r) => $r['bib'] !== null && ! $bibs->has('#'.$r['bib']) && ! $known($r))->pluck('bib')->unique()->map(fn ($b) => (string) $b)->values()->all(),
            'unmatched_minors' => $rows->filter(fn ($r) => $r['bib'] === null && ! $known($r))->pluck('minor')->unique()->values()->all(),
        ];
    }

    private static function scalar(mixed $v): string|int|float|bool|null
    {
        return is_scalar($v) ? $v : null;
    }
}
