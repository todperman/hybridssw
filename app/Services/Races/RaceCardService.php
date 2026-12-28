<?php

namespace App\Services\Races;

use App\Exceptions\RaceCardConfirmation;
use App\Exceptions\RaceException;
use App\Models\AuditLog;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCard;
use App\Models\RaceCardSighting;
use App\Models\RaceEntry;
use App\Models\RacePassing;
use App\Models\User;
use App\Support\RaceCourse;
use App\Support\RaceFieldDesk;
use App\Support\RaceLiveBoard;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ทะเบียนการ์ดจับเวลา: ผูก Minor กับผู้แข่ง เปลี่ยนใบ คืนใบ และออก BIB
 *
 * กันข้อผิดพลาดที่เอกสาร ESP32 เตือนไว้ (Minor ผิดแล้วขึ้นเป็นอีกคนโดยไม่มีการเตือน):
 * การ์ดหนึ่งใบอยู่กับใบสมัครเดียว ชนกับคนอื่นจะบอกชื่อคนที่ถืออยู่ และบันทึกว่าเครื่องอ่านเคยเห็นการ์ดจริงหรือยัง
 *
 * การ์ดใช้วน: ลงให้คนใหม่ได้ทันทีเมื่อคนเดิมแข่งจบแล้ว ระบบรับคืนให้เอง ถ้ายังไม่จบต้องให้เจ้าหน้าที่ยืนยันก่อน
 * (RaceCardConfirmation) เพราะพิมพ์เลขผิดหนึ่งครั้งจะตัดเวลาของคนที่กำลังวิ่งอยู่
 * ทุกการเปลี่ยนล็อกแถวของงานก่อน สองโต๊ะลงการ์ดใบเดียวกันพร้อมกันไม่ได้
 *
 * ลงทะเบียนและรับคืนทำได้จากสองที่: เจ้าหน้าที่บนเว็บ (User) และเครื่องในสนาม (RaceFieldDesk ผ่าน RaceCardFieldSync)
 * ใช้กติกาเดียวกัน ต่างกันที่ของสนามใช้เวลาที่ทำจริง และแพ้การแก้บนเว็บที่ใหม่กว่า
 */
class RaceCardService
{
    /** การ์ดที่เครื่องอ่านเห็นภายในเวลานี้ถือว่าวางอยู่ตรงหน้า */
    public const NEARBY_SECONDS = 8;

    /** เครื่องอ่านเห็นภายในเวลานี้ก่อนลงทะเบียน = ยืนยันว่าเป็นการ์ดจริง */
    public const VERIFY_SECONDS = 120;

    /**
     * ลงทะเบียนการ์ดให้ผู้แข่ง ถ้าคนนี้ถือใบอื่นอยู่ ใบเดิมถูกปิดเป็น "เปลี่ยนใบ"
     *
     * @param  bool  $confirmed  เจ้าหน้าที่ยืนยันแล้วว่าเลขถูกและคนเดิมคืนการ์ดแล้วจริง
     *
     * @throws RaceCardConfirmation คนเดิมยังแข่งไม่จบ หรือเลขไม่อยู่ในชุดการ์ดของงาน
     */
    public function register(RaceAthlete $athlete, int $minor, User|RaceFieldDesk $by, bool $confirmed = false): RaceCard
    {
        $this->authorize($by);

        if ($minor < 1 || $minor > RaceCard::MINOR_MAX) {
            throw new RaceException('เลขการ์ดต้องอยู่ระหว่าง 1 ถึง '.number_format(RaceCard::MINOR_MAX));
        }

        return DB::transaction(function () use ($athlete, $minor, $by, $confirmed) {
            $race = Race::whereKey($athlete->entry->race_id)->lockForUpdate()->firstOrFail();
            $entry = $race->entries()->with('athletes')->lockForUpdate()->findOrFail($athlete->race_entry_id);

            if (! $entry->isConfirmed()) {
                throw new RaceException('ใบสมัคร '.$entry->reference.' ยังไม่ได้ชำระหรือถูกยกเลิกแล้ว ลงทะเบียนการ์ดไม่ได้');
            }

            $current = $athlete->cards()->held()->first();

            if ($current?->minor === $minor) {
                return $current;
            }

            $this->refuseIfOlder($race, $minor, $athlete, $by);
            $pool = $race->cardNumberList();

            if (! $confirmed && $pool !== [] && ! in_array($minor, $pool, true)) {
                throw new RaceCardConfirmation('การ์ด '.$minor.' ไม่อยู่ในชุดการ์ดของงาน ('.$race->card_numbers.') ตรวจเลขบนการ์ดอีกครั้ง', 'เลขถูกแล้ว ใช้ใบนี้');
            }

            // ทีมคู่ที่ตั้งการ์ดสองใบเป็นเลขเดียวกันยังลงได้ (หน้าโต๊ะเตือนว่าแยกคนที่เส้นชัยไม่ได้) แต่ข้ามทีมไม่ได้
            $others = $race->cards()->held()->where('minor', $minor)->where('race_entry_id', '!=', $entry->id)->with('entry.athletes', 'athlete')->get();
            $board = $others->isNotEmpty() && ! $confirmed ? $this->board($race) : null;

            foreach ($others as $other) {
                $state = $board?->cardState($other);

                if ($state && ! $state['done'] && $other->entry?->isConfirmed()) {
                    throw new RaceCardConfirmation(
                        'การ์ด '.$minor.' ยังเป็นของ '.self::holderName($other).' '.$state['label'].' ถ้าส่งต่อ เวลาของ '.$other->athlete->fullName().' จะหยุดแค่นี้',
                        $other->athlete->fullName().' คืนการ์ดแล้ว ส่งต่อได้',
                    );
                }
            }

            foreach ($others as $other) {
                $this->close($other, RaceCard::RETURNED, $by);
                AuditLog::record('race_card.released', $other->entry, ['card' => $minor], ['card' => $minor, 'reason' => RaceCard::RETURNED, 'athlete' => $other->athlete->fullName(), 'passed_to' => $athlete->fullName()], self::note($by), self::user($by));
            }

            // ใบที่คนนี้เพิ่งคืนไปและยังไม่มีใครใช้ต่อ: ถือต่อเนื่อง เวลาระหว่างนั้นไม่หาย
            $last = $current ? null : $race->cards()->real()->where('minor', $minor)->latest('id')->first();

            if ($last && $last->race_athlete_id === $athlete->id && $last->release_reason === RaceCard::RETURNED) {
                return $this->open($last, $by);
            }

            if ($current) {
                $this->close($current, RaceCard::REPLACED, $by);
            }

            $seen = $race->cardSightings()->where('minor', $minor)->where('seen_at', '>=', now()->subSeconds(self::VERIFY_SECONDS))->exists();
            $card = $race->cards()->create([
                'race_entry_id' => $entry->id,
                'race_athlete_id' => $athlete->id,
                'minor' => $minor,
                'registered_by_user_id' => self::user($by)?->id,
                'registered_at' => self::at($by),
                'verified_at' => $seen ? now() : null,
            ]);

            if (blank($entry->bib)) {
                $entry->update(['bib' => $this->nextBib($race, $minor)]);
            }

            AuditLog::record('race_card.registered', $entry, $current ? ['card' => $current->minor] : null, ['card' => $minor, 'athlete' => $athlete->fullName(), 'bib' => $entry->bib], self::note($by), self::user($by));

            return $card;
        });
    }

    /** ปิดการ์ดที่ถืออยู่: คืนแล้ว หรือลงผิดคน (เวลาที่อ่านไว้ไม่นับเป็นของคนนี้) */
    public function release(RaceCard $card, User|RaceFieldDesk $by, string $reason = RaceCard::RETURNED): void
    {
        $this->authorize($by);

        DB::transaction(function () use ($card, $by, $reason) {
            $race = Race::whereKey($card->race_id)->lockForUpdate()->firstOrFail();
            $card->refresh();

            if ($card->released_at) {
                return;
            }

            $this->refuseIfOlder($race, $card->minor, null, $by);
            $this->close($card, $reason, $by);
            AuditLog::record('race_card.released', $card->entry, ['card' => $card->minor], ['card' => $card->minor, 'reason' => $reason, 'athlete' => $card->athlete->fullName()], self::note($by), self::user($by));
        });
    }

    /**
     * รับการ์ดคืนด้วยเลข (โต๊ะคืนการ์ดหลังแข่ง) ทีมคู่ที่ใช้เลขเดียวกันคืนทีละใบ
     *
     * @throws RaceCardConfirmation คนที่ถืออยู่ยังแข่งไม่จบ (พิมพ์เลขผิด หรือออกจากการแข่งขัน)
     */
    public function returnByMinor(Race $race, int $minor, User|RaceFieldDesk $by, bool $confirmed = false): RaceCard
    {
        $this->authorize($by);

        $card = $race->cards()->held()->where('minor', $minor)->with('entry', 'athlete')->orderBy('id')->first();

        if (! $card) {
            $last = $race->cards()->where('minor', $minor)->latest('released_at')->with('athlete')->first();

            throw new RaceException($last
                ? 'การ์ด '.$minor.' ของ '.$last->athlete->fullName().' คืนไปแล้วเมื่อ '.$last->released_at->format('H:i').' น.'
                : 'ไม่พบการ์ด '.$minor.' ในทะเบียนของงานนี้');
        }

        if (! $confirmed && $card->entry?->isConfirmed() && ($board = $this->board($race))->hasData()) {
            $state = $board->cardState($card);

            if (! $state['done']) {
                throw new RaceCardConfirmation(
                    'การ์ด '.$minor.' เป็นของ '.self::holderName($card).' '.$state['label'].' ถ้ารับคืน เวลาหลังจากนี้จะไม่นับให้',
                    'คืนจริง ไม่แข่งต่อ',
                );
            }
        }

        $this->release($card, $by);

        return $card->refresh();
    }

    /** คืนผิดใบ: ให้คนเดิมถือต่อเหมือนไม่เคยคืน ทำได้จนกว่าการ์ดจะไปอยู่กับคนอื่น */
    public function reopen(RaceCard $card, User $by): RaceCard
    {
        $this->authorize($by);

        return DB::transaction(function () use ($card, $by) {
            $race = Race::whereKey($card->race_id)->lockForUpdate()->firstOrFail();
            $card->refresh()->load('athlete', 'entry');

            if ($card->release_reason !== RaceCard::RETURNED) {
                throw new RaceException('การ์ด '.$card->minor.' ไม่ได้อยู่ในสถานะคืนแล้ว');
            }

            if ($next = $race->cards()->real()->where('minor', $card->minor)->where('id', '>', $card->id)->with('athlete')->first()) {
                throw new RaceException('การ์ด '.$card->minor.' ส่งต่อให้ '.$next->athlete->fullName().' แล้ว ให้การ์ดใบอื่นแทน');
            }

            if ($other = $card->athlete->cards()->held()->first()) {
                throw new RaceException($card->athlete->fullName().' ถือการ์ด '.$other->minor.' อยู่แล้ว');
            }

            return $this->open($card, $by);
        });
    }

    /**
     * การ์ดที่ใช้ต่อแต่ลงทะเบียนหลังออกตัว: เลือกว่านับเวลาให้คนนี้ตั้งแต่ครั้งไหนที่ผ่านจุดออกตัว
     * เลือกได้เฉพาะเวลาที่เครื่องอ่านเห็นจริง ส่ง null = ไม่ใช่ของคนนี้ นับตั้งแต่ลงทะเบียน
     */
    public function countFrom(RaceCard $card, ?int $startMs, User $by): RaceCard
    {
        $this->authorize($by);

        return DB::transaction(function () use ($card, $startMs, $by) {
            $race = Race::whereKey($card->race_id)->lockForUpdate()->firstOrFail();
            $handover = $this->board($race)->handovers()->firstWhere('card', $card->id);
            $start = $handover ? collect($handover['starts'])->first(fn (CarbonImmutable $at) => $at->getTimestampMs() === $startMs) : null;

            if (! $handover || ($startMs !== null && ! $start)) {
                throw new RaceException('ไม่มีเวลานี้ให้เลือกแล้ว เปิดใบสมัครใหม่อีกครั้ง');
            }

            $card->refresh()->update(['counts_from_at' => $start ?? $card->registered_at]);
            AuditLog::record('race_card.counts_from', $card->entry, ['card' => $card->minor], ['card' => $card->minor, 'athlete' => $card->athlete->fullName(), 'from' => $start?->format('H:i:s'), 'registered' => $card->registered_at->format('H:i:s')], null, $by);

            return $card;
        });
    }

    /** ตั้งเลขการ์ดที่มีทั้งหมด เช่น "1-60, 101-120" ว่าง = ไม่ตั้ง */
    public function setNumbers(Race $race, string $numbers, User $by): int
    {
        $this->authorize($by);
        $list = Race::parseCardNumbers($numbers);

        if ($list === null || mb_strlen(trim($numbers)) > 200) {
            throw new RaceException('ใส่เป็นช่วงหรือเลขคั่นด้วยจุลภาค เช่น 1-60, 101-120 (ไม่เกิน '.number_format(Race::CARD_NUMBERS_MAX).' ใบ)');
        }

        $old = $race->card_numbers;
        $race->update(['card_numbers' => $list === [] ? null : trim($numbers)]);
        AuditLog::record('race_card.numbers', $race, ['numbers' => $old], ['numbers' => $race->card_numbers], null, $by);

        return count($list);
    }

    /**
     * ใส่เวลาเข้าเส้นชัยเองเมื่อการ์ดอ่านไม่ติด: คนที่สองของทีมคู่ หรือใบที่นับรอบสุดท้ายไม่ครบ
     * ใส่ใหม่ทับของเดิมได้ เวลาว่าง = เอาเวลาที่ใส่เองออก
     * เครื่องอ่านส่งเวลาจริงที่มาก่อนตามมาทีหลัง หรือเห็นคนที่สองของทีมคู่ ใช้เวลาจริงแทนเอง
     */
    public function recordFinish(RaceEntry $entry, string $time, User $by): ?CarbonImmutable
    {
        $this->authorize($by);
        $time = trim($time);

        if ($time !== '' && ! preg_match('/^([01]?\d|2[0-3]):[0-5]\d:[0-5]\d$/', $time)) {
            throw new RaceException('ใส่เวลาเป็น ชั่วโมง:นาที:วินาที เช่น 10:42:05');
        }

        return DB::transaction(function () use ($entry, $time, $by) {
            $race = Race::whereKey($entry->race_id)->lockForUpdate()->firstOrFail();
            $event = RacePassing::STAFF_FINISH.$entry->id;
            $old = $race->passings()->where('event_id', $event)->first();

            if ($time === '') {
                if (! $old) {
                    throw new RaceException('ใบนี้ไม่มีเวลาที่ใส่เอง');
                }

                $old->delete();
                AuditLog::record('race.partner_finish', $entry, ['time' => $old->passed_at->format('H:i:s')], ['time' => null, 'bib' => $entry->bib], null, $by);

                return null;
            }

            $row = $this->board($race)->rows()->first(fn (array $r) => $r['entry']->id === $entry->id);
            $first = $row['partner']['at'] ?? null;

            if (! $first && (! $row || ! $row['start_at'] || $row['official'])) {
                throw new RaceException('ใบนี้ยังไม่ออกตัวหรือมีผลทางการแล้ว ใส่เวลาเข้าเส้นชัยไม่ได้');
            }

            // เห็นในสนามล่าสุดเมื่อไร ไม่นับเส้นชัยที่กำลังจะแก้
            $seen = $first ?? ($row['status'] === 'finished' ? $row['start_at'] : $row['last_at']);
            $at = $seen->setTimeFromTimeString($time);

            if ($at->lt($seen->startOfSecond())) {
                throw new RaceException(match (true) {
                    $first !== null => 'คนแรกเข้าเส้นชัย '.$first->format('H:i:s').' น. เวลาของคนที่สองต้องไม่ก่อนหน้านั้น',
                    $row['status'] === 'finished' => 'ใบนี้ออกตัว '.$seen->format('H:i:s').' น. เวลาเข้าเส้นชัยต้องไม่ก่อนหน้านั้น',
                    default => 'เครื่องอ่านเห็นในสนามล่าสุด '.$seen->format('H:i:s').' น. เวลาเข้าเส้นชัยต้องไม่ก่อนหน้านั้น',
                });
            }

            if ($at->isFuture()) {
                throw new RaceException('เวลานี้ยังมาไม่ถึง ตรวจอีกครั้ง');
            }

            if (! $first && $row['status'] === 'finished' && ! $row['typed'] && $at->gte($row['last_at'])) {
                throw new RaceException('เครื่องอ่านเห็นเข้าเส้นชัย '.$row['last_at']->format('H:i:s').' น. แล้ว แก้ได้เฉพาะเป็นเวลาที่ก่อนหน้านั้น');
            }

            $old?->delete();
            $race->passings()->create(['event_id' => $event, 'checkpoint' => RaceCourse::FINISH, 'passed_at' => $at, 'created_at' => now()]);
            AuditLog::record('race.partner_finish', $entry, $old ? ['time' => $old->passed_at->format('H:i:s')] : null, ['time' => $at->format('H:i:s'), 'seen' => $seen->format('H:i:s'), 'bib' => $entry->bib], null, $by);

            return $at;
        });
    }

    /** ออก BIB ให้ทุกใบที่ชำระแล้วและยังไม่มี เรียงตามประเภทแล้วตามเวลาที่ยืนยัน คืนจำนวนที่ออก */
    public function issueBibs(Race $race, User $by): int
    {
        $this->authorize($by);

        return DB::transaction(function () use ($race, $by) {
            $race = Race::whereKey($race->id)->lockForUpdate()->firstOrFail();
            $entries = $race->entries()->with('category')->get()
                ->filter(fn (RaceEntry $e) => $e->isConfirmed() && blank($e->bib))
                ->sortBy(fn (RaceEntry $e) => [$e->category?->sort_order ?? PHP_INT_MAX, $e->race_category_id, $e->confirmed_at?->getTimestamp() ?? PHP_INT_MAX, $e->id]);
            $used = $this->usedBibs($race);
            $n = 1;

            foreach ($entries as $e) {
                while (isset($used['#'.$n])) {
                    $n++;
                }

                $e->update(['bib' => (string) $n]);
                $used['#'.$n] = true;
            }

            if ($entries->isNotEmpty()) {
                AuditLog::record('race.bibs_issued', $race, null, ['count' => $entries->count()], null, $by);
            }

            return $entries->count();
        });
    }

    /**
     * การ์ดที่วางอยู่บนเครื่องอ่านโต๊ะลงทะเบียนตอนนี้ ใกล้ที่สุดก่อน
     *
     * @return Collection<int, array{minor: int, rssi: ?int, holder: ?RaceCard, free: bool}> free = ว่าง หรือคนเดิมแข่งจบแล้ว แตะใช้ต่อได้เลย
     */
    public function nearby(Race $race, int $limit = 4, ?RaceLiveBoard $board = null): Collection
    {
        $sightings = $race->cardSightings()
            ->where('seen_at', '>=', now()->subSeconds(self::NEARBY_SECONDS))
            ->orderByRaw('rssi is null')->orderByDesc('rssi')->orderByDesc('seen_at')
            ->get()->unique('minor')->take($limit)->values();
        $held = $race->cards()->held()->whereIn('minor', $sightings->pluck('minor'))->with('entry', 'athlete')->get()->groupBy('minor');

        $board ??= $held->isNotEmpty() ? $this->board($race) : null;

        return $sightings->map(function (RaceCardSighting $s) use ($held, $board) {
            $holders = $held->get($s->minor) ?? collect();

            return ['minor' => $s->minor, 'rssi' => $s->rssi, 'holder' => $holders->first(), 'free' => $holders->every(fn (RaceCard $c) => $board->cardState($c)['done'])];
        });
    }

    private function board(Race $race): RaceLiveBoard
    {
        return new RaceLiveBoard($race, rehearsal: true);
    }

    private static function holderName(RaceCard $card): string
    {
        return $card->athlete->fullName().($card->entry->bib ? ' (BIB '.$card->entry->bibLabel().')' : '');
    }

    private function open(RaceCard $card, User|RaceFieldDesk $by): RaceCard
    {
        $card->update(['released_at' => null, 'release_reason' => null, 'released_by_user_id' => null]);
        AuditLog::record('race_card.reopened', $card->entry, null, ['card' => $card->minor, 'athlete' => $card->athlete->fullName()], self::note($by), self::user($by));

        return $card;
    }

    private function close(RaceCard $card, string $reason, User|RaceFieldDesk $by): void
    {
        $card->update(['released_at' => self::at($by), 'release_reason' => $reason, 'released_by_user_id' => self::user($by)?->id]);
    }

    /** รายการที่ค้างส่งจากสนาม: ถ้าการ์ดใบนี้หรือผู้แข่งคนนี้ถูกแก้หลังจากนั้น ของที่ใหม่กว่าชนะ */
    private function refuseIfOlder(Race $race, int $minor, ?RaceAthlete $athlete, User|RaceFieldDesk $by): void
    {
        if (! $by instanceof RaceFieldDesk) {
            return;
        }

        $newer = $race->cards()
            ->where(fn ($q) => $q->where('minor', $minor)->when($athlete, fn ($q) => $q->orWhere('race_athlete_id', $athlete->id)))
            ->where(fn ($q) => $q->where('registered_at', '>', $by->at)->orWhere('released_at', '>', $by->at))
            ->with('athlete')->latest('id')->first();

        if ($newer) {
            $at = collect([$newer->registered_at, $newer->released_at])->filter()->max();

            throw new RaceException('รายการนี้ทำไว้ '.$by->at->format('H:i:s').' น. แต่การ์ด '.$newer->minor.' ของ '.$newer->athlete->fullName().' ถูกแก้ใหม่กว่าเมื่อ '.$at->format('H:i:s').' น. ใช้ของที่ใหม่กว่า');
        }
    }

    private static function user(User|RaceFieldDesk $by): ?User
    {
        return $by instanceof User ? $by : null;
    }

    private static function at(User|RaceFieldDesk $by): CarbonInterface
    {
        return $by instanceof RaceFieldDesk ? $by->at : now();
    }

    private static function note(User|RaceFieldDesk $by): ?string
    {
        return $by instanceof RaceFieldDesk ? $by->note() : null;
    }

    /** แผนผังของสนามตั้ง Minor = BIB จึงใช้เลขการ์ดเป็น BIB ก่อนถ้าว่างและไม่เกิน 3 หลัก ไม่อย่างนั้นใช้เลขถัดไปที่ว่าง */
    private function nextBib(Race $race, int $minor): string
    {
        $used = $this->usedBibs($race);

        if ($minor <= 999 && ! isset($used['#'.$minor])) {
            return (string) $minor;
        }

        $n = 1;

        while (isset($used['#'.$n])) {
            $n++;
        }

        return (string) $n;
    }

    /** @return array<string, true> */
    private function usedBibs(Race $race): array
    {
        return $race->entries()->whereNotNull('bib')->pluck('bib')
            ->mapWithKeys(fn (string $bib) => ['#'.RaceEntry::bibKey($bib) => true])->all();
    }

    private function authorize(User|RaceFieldDesk $by): void
    {
        // เครื่องในสนามผ่านโทเคนของงานมาแล้ว (race.timing)
        if ($by instanceof RaceFieldDesk) {
            return;
        }

        if (! $by->is_active || ! $by->isBackOfficeStaff()) {
            throw new RaceException('ลงทะเบียนการ์ดได้เฉพาะเจ้าหน้าที่หลังบ้าน');
        }
    }
}
