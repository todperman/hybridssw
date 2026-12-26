<?php

namespace App\Services\Races;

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
use App\Support\RaceLiveBoard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ทะเบียนการ์ดจับเวลา: ผูก Minor กับผู้แข่ง เปลี่ยนใบ คืนใบ และออก BIB
 *
 * กันข้อผิดพลาดที่เอกสาร ESP32 เตือนไว้ (Minor ผิดแล้วขึ้นเป็นอีกคนโดยไม่มีการเตือน):
 * การ์ดหนึ่งใบอยู่กับใบสมัครเดียว ชนกับคนอื่นจะบอกชื่อคนที่ถืออยู่ และบันทึกว่าเครื่องอ่านเคยเห็นการ์ดจริงหรือยัง
 * ทุกการเปลี่ยนล็อกแถวของงานก่อน สองโต๊ะลงการ์ดใบเดียวกันพร้อมกันไม่ได้
 */
class RaceCardService
{
    /** การ์ดที่เครื่องอ่านเห็นภายในเวลานี้ถือว่าวางอยู่ตรงหน้า */
    public const NEARBY_SECONDS = 8;

    /** เครื่องอ่านเห็นภายในเวลานี้ก่อนลงทะเบียน = ยืนยันว่าเป็นการ์ดจริง */
    public const VERIFY_SECONDS = 120;

    /** ลงทะเบียนการ์ดให้ผู้แข่ง ถ้าคนนี้ถือใบอื่นอยู่ ใบเดิมถูกปิดเป็น "เปลี่ยนใบ" */
    public function register(RaceAthlete $athlete, int $minor, User $by): RaceCard
    {
        $this->authorize($by);

        if ($minor < 1 || $minor > RaceCard::MINOR_MAX) {
            throw new RaceException('เลขการ์ดต้องอยู่ระหว่าง 1 ถึง '.number_format(RaceCard::MINOR_MAX));
        }

        return DB::transaction(function () use ($athlete, $minor, $by) {
            $race = Race::whereKey($athlete->entry->race_id)->lockForUpdate()->firstOrFail();
            $entry = $race->entries()->with('athletes')->lockForUpdate()->findOrFail($athlete->race_entry_id);

            if (! $entry->isConfirmed()) {
                throw new RaceException('ใบสมัคร '.$entry->reference.' ยังไม่ได้ชำระหรือถูกยกเลิกแล้ว ลงทะเบียนการ์ดไม่ได้');
            }

            $current = $athlete->cards()->held()->first();

            if ($current?->minor === $minor) {
                return $current;
            }

            // ทีมคู่ที่ตั้งการ์ดสองใบเป็นเลขเดียวกันยังลงได้ (หน้าโต๊ะเตือนว่าแยกคนที่เส้นชัยไม่ได้) แต่ข้ามทีมไม่ได้
            foreach ($race->cards()->held()->where('minor', $minor)->where('race_entry_id', '!=', $entry->id)->with('entry.athletes', 'athlete')->get() as $other) {
                if ($other->entry?->isConfirmed()) {
                    throw new RaceException('การ์ด '.$minor.' เป็นของ '.$other->athlete->fullName().($other->entry->bib ? ' (BIB '.$other->entry->bibLabel().')' : '').' อยู่แล้ว ตรวจเลขบนการ์ดอีกครั้ง');
                }

                $this->close($other, RaceCard::RETURNED, $by);
            }

            if ($current) {
                $this->close($current, RaceCard::REPLACED, $by);
            }

            $seen = $race->cardSightings()->where('minor', $minor)->where('seen_at', '>=', now()->subSeconds(self::VERIFY_SECONDS))->exists();
            $card = $race->cards()->create([
                'race_entry_id' => $entry->id,
                'race_athlete_id' => $athlete->id,
                'minor' => $minor,
                'registered_by_user_id' => $by->id,
                'registered_at' => now(),
                'verified_at' => $seen ? now() : null,
            ]);

            if (blank($entry->bib)) {
                $entry->update(['bib' => $this->nextBib($race, $minor)]);
            }

            AuditLog::record('race_card.registered', $entry, $current ? ['card' => $current->minor] : null, ['card' => $minor, 'athlete' => $athlete->fullName(), 'bib' => $entry->bib], null, $by);

            return $card;
        });
    }

    /** ปิดการ์ดที่ถืออยู่: คืนแล้ว หรือลงผิดคน (เวลาที่อ่านไว้ไม่นับเป็นของคนนี้) */
    public function release(RaceCard $card, User $by, string $reason = RaceCard::RETURNED): void
    {
        $this->authorize($by);

        DB::transaction(function () use ($card, $by, $reason) {
            Race::whereKey($card->race_id)->lockForUpdate()->firstOrFail();
            $card->refresh();

            if ($card->released_at) {
                return;
            }

            $this->close($card, $reason, $by);
            AuditLog::record('race_card.released', $card->entry, ['card' => $card->minor], ['card' => $card->minor, 'reason' => $reason, 'athlete' => $card->athlete->fullName()], null, $by);
        });
    }

    /**
     * รับการ์ดคืนด้วยเลข (โต๊ะคืนการ์ดหลังแข่ง) ทีมคู่ที่ใช้เลขเดียวกันคืนทีละใบ
     */
    public function returnByMinor(Race $race, int $minor, User $by): RaceCard
    {
        $this->authorize($by);

        $card = $race->cards()->held()->where('minor', $minor)->with('entry', 'athlete')->orderBy('id')->first();

        if (! $card) {
            $last = $race->cards()->where('minor', $minor)->latest('released_at')->with('athlete')->first();

            throw new RaceException($last
                ? 'การ์ด '.$minor.' ของ '.$last->athlete->fullName().' คืนไปแล้วเมื่อ '.$last->released_at->format('H:i').' น.'
                : 'ไม่พบการ์ด '.$minor.' ในทะเบียนของงานนี้');
        }

        $this->release($card, $by);

        return $card->refresh();
    }

    /**
     * ใส่เวลาที่คนที่สองของทีมคู่เข้าเส้นชัย เมื่อเครื่องอ่านไม่เห็นการ์ดใบที่สอง (หลุด แบตหมด)
     * ใส่ใหม่ทับของเดิมได้ และถ้าเครื่องอ่านส่งเวลาจริงตามมาทีหลัง เวลาจริงใช้แทนเอง
     */
    public function recordPartnerFinish(RaceEntry $entry, string $time, User $by): CarbonImmutable
    {
        $this->authorize($by);

        if (! preg_match('/^([01]?\d|2[0-3]):[0-5]\d:[0-5]\d$/', trim($time))) {
            throw new RaceException('ใส่เวลาเป็น ชั่วโมง:นาที:วินาที เช่น 10:42:05');
        }

        return DB::transaction(function () use ($entry, $time, $by) {
            $race = Race::whereKey($entry->race_id)->lockForUpdate()->firstOrFail();
            $row = (new RaceLiveBoard($race, rehearsal: true))->rows()->first(fn (array $r) => $r['entry']->id === $entry->id);
            $first = $row['partner']['at'] ?? null;

            if (! $first) {
                throw new RaceException('ใบนี้ไม่ได้รอเวลาของคนที่สอง');
            }

            $at = $first->setTimeFromTimeString(trim($time));

            if ($at->lt($first->startOfSecond())) {
                throw new RaceException('คนแรกเข้าเส้นชัย '.$first->format('H:i:s').' น. เวลาของคนที่สองต้องไม่ก่อนหน้านั้น');
            }

            if ($at->isFuture()) {
                throw new RaceException('เวลานี้ยังมาไม่ถึง ตรวจอีกครั้ง');
            }

            $event = RacePassing::STAFF_FINISH.$entry->id;
            $old = $race->passings()->where('event_id', $event)->first();
            $old?->delete();
            $race->passings()->create(['event_id' => $event, 'checkpoint' => RaceCourse::FINISH, 'passed_at' => $at, 'created_at' => now()]);
            AuditLog::record('race.partner_finish', $entry, $old ? ['time' => $old->passed_at->format('H:i:s')] : null, ['time' => $at->format('H:i:s'), 'first' => $first->format('H:i:s'), 'bib' => $entry->bib], null, $by);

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
     * @return Collection<int, array{minor: int, rssi: ?int, holder: ?RaceCard}>
     */
    public function nearby(Race $race, int $limit = 4): Collection
    {
        $sightings = $race->cardSightings()
            ->where('seen_at', '>=', now()->subSeconds(self::NEARBY_SECONDS))
            ->orderByRaw('rssi is null')->orderByDesc('rssi')->orderByDesc('seen_at')
            ->get()->unique('minor')->take($limit)->values();
        $held = $race->cards()->held()->whereIn('minor', $sightings->pluck('minor'))->with('entry', 'athlete')->get()->groupBy('minor');

        return $sightings->map(fn (RaceCardSighting $s) => ['minor' => $s->minor, 'rssi' => $s->rssi, 'holder' => $held->get($s->minor)?->first()]);
    }

    private function close(RaceCard $card, string $reason, User $by): void
    {
        $card->update(['released_at' => now(), 'release_reason' => $reason, 'released_by_user_id' => $by->id]);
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

    private function authorize(User $by): void
    {
        if (! $by->is_active || ! $by->isBackOfficeStaff()) {
            throw new RaceException('ลงทะเบียนการ์ดได้เฉพาะเจ้าหน้าที่หลังบ้าน');
        }
    }
}
