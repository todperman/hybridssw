<?php

namespace App\Services\Races;

use App\Enums\Gender;
use App\Enums\PaymentStatus;
use App\Enums\RaceEntryStatus;
use App\Exceptions\RaceException;
use App\Models\AuditLog;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCategory;
use App\Models\RaceCoupon;
use App\Models\RaceEntry;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * สมัครแข่ง ยกเลิก และปิดใบที่หมดเวลาชำระ
 *
 * กติกาที่ห้ามพัง
 * - ที่ของแต่ละประเภทไม่เกินจำนวนรับ: ล็อกแถวประเภทไว้ระหว่างนับและสร้างใบสมัคร คนกดพร้อมกันได้ที่สุดท้ายคนเดียว
 * - ราคาและส่วนลดคำนวณใหม่ในระบบตอนบันทึกเสมอ ไม่เชื่อยอดจากหน้าเว็บ แล้วเก็บไว้ที่ใบสมัคร แก้ราคาทีหลังไม่กระทบ
 * - หนึ่งคน (บัญชีหรืออีเมล) มีชื่อลงแข่งในใบที่ยังใช้งานได้เพียงใบเดียวต่องาน
 * - สมัครให้คนอื่นได้ (ครอบครัว เพื่อน ลูกทีม) หลายใบต่อเนื่อง ไม่ต้องชำระใบก่อนให้เสร็จ
 *   แต่ถือใบที่ยังไม่เสร็จพร้อมกันได้ไม่เกิน MAX_UNPAID ใบ กันกันที่ไว้มากเกิน
 * - ผู้แข่งที่ไม่ใช่เจ้าของบัญชีผู้สมัครต้องเปิดลิงก์ยืนยันข้อมูลและยอมรับกติกาด้วยตนเอง
 * - ผู้แข่งทุกคนเซ็นแบบรับทราบความเสี่ยงของตัวเองครบก่อนชำระ (ประเภทเด็กผู้ปกครองเซ็นแทน) ดู RaceConsentService
 *   ใบที่ยังรอคนอื่นเซ็นกันที่ไว้นานกว่า (consent_hold_hours) ให้เวลาคู่เปิดลิงก์มาเซ็น
 */
class RaceRegistrationService
{
    /**
     * ใบที่ยังไม่เสร็จ (รอเซ็นหรือรอชำระ) ที่ผู้สมัครหนึ่งคนถือไว้พร้อมกันได้ต่องาน
     * สมัครให้คนอื่นหลายใบได้โดยไม่ต้องชำระใบก่อนให้เสร็จ แต่ไม่ให้กันที่ไว้มากเกินจนคนอื่นสมัครไม่ได้
     */
    public const MAX_UNPAID = 5;

    /** ชื่อทีมยาวได้เท่าที่ช่องตอนสมัครรับ (ตารางผลและจอในงานตัดชื่อที่ยาวกว่านี้) */
    public const TEAM_NAME_MAX = 40;

    public function __construct(protected RaceNotifier $notify, protected RaceConsentService $consents) {}

    /**
     * ราคาที่ผู้สมัครจะจ่าย ใช้ทั้งแสดงในหน้าสมัครและตอนบันทึกจริง
     *
     * @return array{base: float, tier: ?string, regular: float, was: ?float, discount: float, amount: float, coupon: ?RaceCoupon}
     */
    public function quote(RaceCategory $category, ?string $couponCode = null): array
    {
        $price = $category->currentPrice();
        $coupon = null;
        $discount = 0.0;

        if (filled($couponCode)) {
            $coupon = RaceCoupon::findByCode($couponCode);

            if (! $coupon) {
                throw new RaceException('ไม่พบโค้ดส่วนลดนี้');
            }

            $discount = $coupon->discountForEntry($category, $price['price']);
        }

        return [
            'base' => $price['price'],
            'tier' => $price['label'],
            'regular' => $price['regular'],
            // ราคาเต็มที่แสดงขีดฆ่า เช่น เด็กฟรีแต่แสดงราคา 390
            'was' => $price['was'] ?? null,
            'discount' => $discount,
            'amount' => round($price['price'] - $discount, 2),
            'coupon' => $coupon,
        ];
    }

    /**
     * สร้างใบสมัคร ยอด 0 บาทยืนยันทันที นอกนั้นรอชำระภายในเวลาที่กำหนดของงาน
     *
     * @param  array<int, array<string, mixed>>  $athletes  ข้อมูลผู้แข่งเรียงตามลำดับ ประเภทคู่ต้องครบทั้งสองคน
     * @param  bool  $registrantRaces  ผู้สมัครลงแข่งเองเป็นคนแรก (false = สมัครให้คนอื่นทั้งหมด)
     * @param  array<int, array<string, mixed>>  $consents  แบบยินยอมที่เซ็นในหน้าสมัคร ตามลำดับผู้แข่ง
     *                                                      (ของผู้สมัครเอง หรือผู้ปกครองเซ็นแทนเด็ก ของคนอื่นไม่รับ ต้องเซ็นเองผ่านลิงก์)
     * @param  array{ip?: ?string, user_agent?: ?string}  $context
     */
    public function register(
        RaceCategory $category,
        User $user,
        array $athletes,
        ?string $teamName = null,
        ?string $couponCode = null,
        bool $registrantRaces = true,
        array $consents = [],
        array $context = [],
    ): RaceEntry {
        $race = $category->race;

        if (! $race->isOpen()) {
            throw new RaceException('งานนี้ยังไม่เปิดหรือปิดรับสมัครแล้ว');
        }

        if (! $category->is_active) {
            throw new RaceException('ประเภทนี้ปิดรับสมัครแล้ว');
        }

        $athletes = array_values($athletes);

        if (count($athletes) !== $category->team_size) {
            throw new RaceException($category->isTeam()
                ? 'ประเภทคู่ต้องมีรายชื่อผู้แข่งครบทั้ง '.$category->team_size.' คน'
                : 'ประเภทนี้ต้องมีผู้แข่ง '.$category->team_size.' คน');
        }

        foreach ($athletes as $i => $a) {
            if (blank($a['first_name'] ?? null) || blank($a['last_name'] ?? null)) {
                throw new RaceException('กรอกชื่อและนามสกุลของผู้แข่งคนที่ '.($i + 1));
            }
        }

        $guardian = $category->requiresGuardian();

        if ($guardian) {
            // ประเภทเด็ก ผู้สมัครคือผู้ปกครอง ไม่ได้ลงแข่งเอง
            $registrantRaces = false;
        }

        $this->assertTeam($race, $category, $athletes);

        if (! $guardian) {
            $this->assertNotOwnEmail($user, $athletes, $registrantRaces);
        }

        $entry = DB::transaction(function () use ($category, $race, $user, $athletes, $teamName, $couponCode, $registrantRaces, $guardian, $consents, $context) {
            // ล็อกแถวงานไว้ก่อน ทุกประเภทใช้ยอดรับรวมเดียวกัน คนที่สมัครพร้อมกันคนละประเภทต้องรอกัน
            $race = Race::whereKey($race->id)->lockForUpdate()->firstOrFail();
            // ล็อกประเภทนี้ไว้ คนอื่นที่สมัครประเภทเดียวกันพร้อมกันต้องรอจนเรานับและบันทึกเสร็จ
            $category = RaceCategory::whereKey($category->id)->lockForUpdate()->firstOrFail();
            // ล็อกแถวผู้ใช้ไว้ด้วย กันกดสมัครหลายแท็บพร้อมกันแล้วนับใบค้างพลาด
            User::whereKey($user->id)->lockForUpdate()->first();

            if ($race->unpaidEntriesBy($user)->count() >= self::MAX_UNPAID) {
                throw new RaceException('คุณมีใบสมัครที่ยังรอเซ็นแบบหรือรอชำระ '.self::MAX_UNPAID.' ใบแล้ว ชำระหรือยกเลิกใบเดิมก่อนสมัครใบถัดไป');
            }

            if ($registrantRaces && ($other = $race->athleteEntryFor($user, team: $category->isTeam()))) {
                throw new RaceException('คุณลงแข่ง'.self::formatName($category).'ไว้แล้วในใบสมัคร '.$other->reference.' ลงได้อย่างละหนึ่งใบ (เดี่ยวหนึ่ง คู่หนึ่ง) ถ้าจะสมัครให้คนอื่นเลือก "สมัครให้คนอื่น"');
            }

            $this->assertEmailsFree($race, $athletes, category: $category);

            if ($race->capacity !== null && $race->takenCount() >= $race->capacity) {
                throw new RaceException('รับสมัครครบ '.number_format($race->capacity).' ที่แล้ว');
            }

            if ($category->capacity !== null && $category->takenCount() >= $category->capacity) {
                throw new RaceException('ประเภท '.$category->name.' เต็มแล้ว');
            }

            // จำนวนรับของรุ่น (เช่น ผู้ใหญ่เดี่ยว 140) ใช้ร่วมกันทุกประเภทในรุ่น นับใต้ล็อกแถวงานด้านบน
            $division = $category->division();

            if (($limit = $race->divisionCapacity($division)) !== null && $race->divisionTaken($division) >= $limit) {
                throw new RaceException('รุ่น'.Race::divisionLabel($division).'รับครบ '.number_format($limit).' ที่แล้ว');
            }

            $quote = $this->quote($category, $couponCode);
            $free = $quote['amount'] <= 0;

            $entry = RaceEntry::create([
                'race_id' => $race->id,
                'race_category_id' => $category->id,
                'user_id' => $user->id,
                'reference' => RaceEntry::newReference($race),
                'team_name' => $category->isTeam() && filled($teamName) ? trim($teamName) : null,
                // ยืนยันได้เมื่อทุกคนเซ็นแบบยินยอมครบด้วย ตรวจหลังบันทึกผู้แข่งด้านล่าง
                'status' => RaceEntryStatus::PendingPayment,
                'source' => RaceEntry::SOURCE_ONLINE,
                'price_tier' => $quote['tier'],
                'base_price' => $quote['base'],
                'race_coupon_id' => $quote['coupon']?->id,
                'discount_amount' => $quote['discount'],
                'amount' => max(0, $quote['amount']),
                'hold_expires_at' => now()->addMinutes(max(5, (int) $race->hold_minutes)),
                'confirmed_at' => null,
            ]);

            foreach ($athletes as $i => $data) {
                $self = $registrantRaces && $i === 0;
                // คู่หรือคนที่สมัครให้ เซ็นเองบนเครื่องนี้ตอนสมัคร (อยู่ด้วยกัน ไม่ต้องมีบัญชี)
                $inPerson = ! $self && ! $guardian && $race->consentEnabled() && ! empty($consents[$i]);
                // ยอมรับกติกาแล้วตอนสมัคร: ผู้สมัครที่ลงแข่งเอง ผู้ปกครองยอมรับแทนเด็ก หรือผู้แข่งเซ็นบนเครื่องนี้
                $accepted = $self || $guardian || $inPerson;

                if ($inPerson && empty($consents[$i]['accept_rules'])) {
                    throw new RaceException('ให้ '.trim((string) ($data['first_name'] ?? '')).' ติ๊กยอมรับกติกาการแข่งขันด้วย');
                }

                $athlete = $entry->athletes()->create($this->athleteAttributes($data) + [
                    'position' => $i + 1,
                    'user_id' => $self ? $user->id : null,
                    // คนที่เซ็นบนเครื่องนี้ยังได้ลิงก์ไว้ผูกบัญชีของตัวเองภายหลัง (ไม่บังคับ)
                    'claim_token' => $self || $guardian ? null : RaceAthlete::newClaimToken(),
                    'rules_version' => $accepted ? $race->rules_version : null,
                    'accepted_at' => $accepted ? now() : null,
                    'accepted_by_user_id' => $accepted ? $user->id : null,
                ]);

                // แบบยินยอมที่เซ็นในหน้าสมัคร: ของผู้สมัครเอง หรือผู้ปกครองเซ็นแทนเด็ก
                if ($accepted && $race->consentEnabled() && ! empty($consents[$i])) {
                    $this->consents->record($entry->setRelation('race', $race)->setRelation('category', $category), $athlete, $consents[$i], $user, $context);
                }
            }

            $entry->load('athletes.consents');
            $complete = $entry->consentsComplete();

            $entry->update($free && $complete
                ? ['status' => RaceEntryStatus::Confirmed, 'confirmed_at' => now()]
                // ยังรอคนอื่นเซ็น: กันที่ไว้นานพอให้เขาเปิดลิงก์มาเซ็น แล้วค่อยชำระ
                : ['hold_expires_at' => now()->addMinutes($complete ? max(5, (int) $race->hold_minutes) : $race->consentHoldMinutes())]);

            return $entry;
        });

        $entry->load('race', 'category', 'athletes')->refreshAgeGroup();

        // อีเมลขั้นแรก: ใบฟรีที่เซ็นครบยืนยันทันที นอกนั้นได้อีเมล "รอชำระ" หรือ "รอเซ็น" พร้อมเวลาที่กันที่ไว้
        // ใบที่รอคนอื่นเซ็น ส่งลิงก์ให้เขาเซ็นทันที ไม่ต้องรอชำระก่อน
        $fresh = $entry->fresh(['race', 'category', 'athletes.consents', 'user']);
        $fresh->isConfirmed() ? $this->notify->confirmed($fresh) : $this->notify->submitted($fresh);

        if ($fresh->awaitingConsent()) {
            $this->notify->inviteAthletes($fresh);
        }

        // คนที่เซ็นบนเครื่องของผู้สมัคร ได้สำเนาทางอีเมลของตัวเอง
        foreach ($fresh->athletes as $athlete) {
            if (($consent = $athlete->currentConsent()) && $consent->isInPerson()) {
                $this->notify->signedInPerson($athlete, $consent);
            }
        }

        return $entry;
    }

    /**
     * ผู้แข่งเปิดลิงก์ของตัวเอง: ผูกบัญชี ตรวจข้อมูลของตัวเอง ยอมรับกติกา และเซ็นแบบรับทราบความเสี่ยง
     *
     * @param  array<string, mixed>  $consent  แบบยินยอมที่เซ็นในหน้านี้ (ต้องมีถ้างานตั้งแบบยินยอมไว้)
     */
    public function claim(RaceAthlete $athlete, User $user, array $data, array $consent = [], array $context = []): RaceAthlete
    {
        $claimed = DB::transaction(function () use ($athlete, $user, $data, $consent, $context) {
            $entry = RaceEntry::whereKey($athlete->race_entry_id)->lockForUpdate()->with('race', 'category', 'athletes')->firstOrFail();
            $athlete = $entry->athletes->firstWhere('id', $athlete->id);

            if (! $athlete || ! $athlete->claim_token || ! in_array($entry->status->value, RaceEntryStatus::holding(), true) || ! $entry->holdsPlace()) {
                throw new RaceException('ลิงก์นี้ใช้ไม่ได้แล้ว');
            }

            if ($athlete->user_id && $athlete->user_id !== $user->id) {
                throw new RaceException('ผู้แข่งคนนี้ยืนยันด้วยบัญชีอื่นแล้ว');
            }

            if ($entry->isOwnedBy($user)) {
                throw new RaceException('คุณเป็นผู้สมัครของใบนี้ ลิงก์นี้สำหรับ '.$athlete->fullName().' ให้ส่งลิงก์ให้เขาเปิดเอง');
            }

            if ($entry->athletes->contains(fn (RaceAthlete $a) => $a->id !== $athlete->id && $a->user_id === $user->id)) {
                throw new RaceException('บัญชีนี้มีชื่อเป็นผู้แข่งอีกคนในใบนี้แล้ว ลิงก์นี้สำหรับ '.$athlete->fullName());
            }

            if ($other = $entry->race->athleteEntryFor($user, $entry->id, $entry->category->isTeam())) {
                throw new RaceException('บัญชีนี้ลงแข่ง'.self::formatName($entry->category).'ไว้แล้วในใบสมัคร '.$other->reference.' ลงได้อย่างละหนึ่งใบ (เดี่ยวหนึ่ง คู่หนึ่ง)');
            }

            $attributes = $this->athleteAttributes($data);
            $team = $entry->athletes->map(fn (RaceAthlete $a) => $a->id === $athlete->id ? $attributes : $a->only(['gender', 'birth_date', 'email', 'phone']))->all();
            $this->assertTeam($entry->race, $entry->category, $team);

            if (filled($attributes['email']) && strcasecmp($attributes['email'], (string) $athlete->email) !== 0) {
                $this->assertEmailsFree($entry->race, [$attributes], $entry->id, $entry->category);
            }

            $athlete->update($attributes + [
                'user_id' => $user->id,
                'rules_version' => $entry->race->rules_version,
                'accepted_at' => now(),
                'accepted_by_user_id' => $user->id,
            ]);

            if ($entry->race->consentEnabled()) {
                if (! $consent) {
                    throw new RaceException('อ่านและเซ็นแบบรับทราบความเสี่ยงก่อนยืนยัน');
                }

                $this->consents->record($entry, $athlete, $consent, $user, $context);
            }

            $entry->load('athletes')->refreshAgeGroup();

            return $athlete;
        });

        // เซ็นครบทั้งใบ: ใบฟรียืนยันเลย ใบที่ต้องชำระขยายเวลาชำระ อีเมลถึงผู้สมัครไปกับ athleteAccepted() ด้านล่าง
        $this->consents->afterSigned($claimed->entry, notifyOwner: false);
        $this->notify->athleteAccepted($claimed->fresh(['entry']));

        return $claimed;
    }

    /**
     * ผู้แข่งที่เซ็นบนเครื่องของผู้สมัครไปแล้ว ผูกที่นั่งกับบัญชีของตัวเองภายหลัง (ไม่ต้องเซ็นซ้ำ)
     * ได้เห็นใบสมัครและ E-ticket ในบัญชีของตัวเอง และแก้ข้อมูลของตัวเองได้
     */
    public function linkAccount(RaceAthlete $athlete, User $user): RaceAthlete
    {
        return DB::transaction(function () use ($athlete, $user) {
            $entry = RaceEntry::whereKey($athlete->race_entry_id)->lockForUpdate()->with('race', 'category', 'athletes')->firstOrFail();
            $athlete = $entry->athletes->firstWhere('id', $athlete->id);

            if (! $athlete || ! $athlete->claim_token || $athlete->user_id !== null || ! $athlete->hasConfirmed()
                || ! in_array($entry->status->value, RaceEntryStatus::holding(), true) || ! $entry->holdsPlace()) {
                throw new RaceException('ลิงก์นี้ใช้ไม่ได้แล้ว');
            }

            if ($entry->isOwnedBy($user)) {
                throw new RaceException('คุณเป็นผู้สมัครของใบนี้ ลิงก์นี้สำหรับ '.$athlete->fullName());
            }

            if ($entry->athletes->contains(fn (RaceAthlete $a) => $a->id !== $athlete->id && $a->user_id === $user->id)) {
                throw new RaceException('บัญชีนี้มีชื่อเป็นผู้แข่งอีกคนในใบนี้แล้ว ลิงก์นี้สำหรับ '.$athlete->fullName());
            }

            if ($other = $entry->race->athleteEntryFor($user, $entry->id, $entry->category->isTeam())) {
                throw new RaceException('บัญชีนี้ลงแข่ง'.self::formatName($entry->category).'ไว้แล้วในใบสมัคร '.$other->reference.' ลงได้อย่างละหนึ่งใบ (เดี่ยวหนึ่ง คู่หนึ่ง)');
            }

            $athlete->update(['user_id' => $user->id]);
            AuditLog::record('race_athlete.linked', $entry, null, ['athlete' => $athlete->position], 'ผู้แข่งผูกบัญชีของตัวเองหลังเซ็นบนเครื่องของผู้สมัคร', $user);

            return $athlete;
        });
    }

    /** สมัครให้คนอื่นแต่ใส่อีเมลบัญชีตัวเอง ลิงก์ยืนยันจะวนกลับมาหาผู้สมัคร ผู้แข่งตัวจริงไม่ได้ยอมรับกติกา */
    protected function assertNotOwnEmail(User $user, array $athletes, bool $registrantRaces): void
    {
        foreach ($athletes as $i => $a) {
            if (($registrantRaces && $i === 0) || strcasecmp(trim((string) ($a['email'] ?? '')), (string) $user->email) !== 0) {
                continue;
            }

            throw new RaceException($registrantRaces
                ? 'อีเมลของผู้แข่งคนที่ '.($i + 1).' ซ้ำกับบัญชีของคุณ ใส่อีเมลของเขาเอง เพื่อให้เขายืนยันและรับ E-ticket'
                : 'อีเมลของผู้แข่งคนที่ '.($i + 1).' เป็นอีเมลบัญชีของคุณ ถ้าคุณลงแข่งเองให้เลือก "ฉันลงแข่งด้วย"');
        }
    }

    /** ผู้แข่งแก้ข้อมูลตัวเอง (หรือผู้สมัครแก้ข้อมูลผู้แข่งที่ยังไม่ยืนยัน) ได้จนถึงวันปิดแก้ไข */
    public function updateAthlete(RaceAthlete $athlete, array $data, User $actor): RaceAthlete
    {
        $entry = $athlete->entry()->with('race', 'category', 'athletes')->firstOrFail();

        if (! $entry->canEditDetails()) {
            throw new RaceException('เลยวันปิดแก้ไขข้อมูลแล้ว ติดต่อทีมงานถ้าต้องการเปลี่ยน');
        }

        $mayEdit = $athlete->user_id === $actor->id || ($entry->isOwnedBy($actor) && $athlete->user_id === null);

        if (! $mayEdit) {
            throw new RaceException('คุณแก้ข้อมูลของผู้แข่งคนนี้ไม่ได้');
        }

        $attributes = $this->athleteAttributes($data);
        $renamed = self::nameKey($attributes) !== self::nameKey($athlete->only(['first_name', 'last_name']));
        // สมัครแล้วยกเลิกไม่ได้ แต่เปลี่ยนชื่อผู้แข่งได้ตามจำนวนครั้งที่งานกำหนด (ก่อนชำระแก้ชื่อได้ไม่นับ)
        $counts = $renamed && $entry->isConfirmed();

        if ($counts && $athlete->nameChangesLeft($entry->race) <= 0) {
            throw new RaceException($entry->race->name_change_limit > 0
                ? 'เปลี่ยนชื่อผู้แข่งคนนี้ครบ '.$entry->race->name_change_limit.' ครั้งแล้ว ติดต่อทีมงานถ้าจำเป็นต้องแก้'
                : 'งานนี้เปลี่ยนชื่อผู้แข่งไม่ได้ ติดต่อทีมงานถ้าจำเป็นต้องแก้');
        }

        $team = $entry->athletes->map(fn (RaceAthlete $a) => $a->id === $athlete->id ? $attributes : $a->only(['gender', 'birth_date', 'email', 'phone']))->all();

        $this->assertTeam($entry->race, $entry->category, $team);

        if (filled($attributes['email']) && strcasecmp($attributes['email'], (string) $athlete->email) !== 0) {
            $this->assertEmailsFree($entry->race, [$attributes], $entry->id, $entry->category);
        }

        $before = $athlete->only(array_keys($attributes));
        $oldName = $athlete->fullName();
        $previousUser = $athlete->user;
        $emailChanged = strcasecmp((string) $attributes['email'], (string) $athlete->email) !== 0;
        // ผู้แข่งที่ผูกบัญชีแล้วเปลี่ยนทั้งชื่อและอีเมล = ให้คนอื่นแข่งแทน: ปลดบัญชีเดิม คนใหม่ยืนยันและยอมรับกติกาเองผ่านลิงก์
        $handover = $renamed && $emailChanged && $athlete->user_id !== null && ! $entry->category->requiresGuardian();
        // แก้อีเมลของผู้แข่งที่ยังไม่ยืนยัน: ลิงก์เดิมอาจส่งไปผิดคน จึงออกลิงก์ใหม่และส่งไปที่อีเมลใหม่
        $newLink = $handover || ($athlete->claim_token !== null && $athlete->user_id === null && $emailChanged);

        if ($handover) {
            // คนใหม่แข่งแทน แบบยินยอมของคนเดิมใช้ไม่ได้ คนใหม่เซ็นของตัวเองผ่านลิงก์
            $athlete->consents()->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_by_user_id' => $actor->id, 'revoke_reason' => 'ให้คนอื่นแข่งแทน']);
        }

        $athlete->update($attributes
            + ($newLink ? ['claim_token' => RaceAthlete::newClaimToken()] : [])
            + ($handover ? ['user_id' => null, 'rules_version' => null, 'accepted_at' => null, 'accepted_by_user_id' => null] : [])
            // ให้คนอื่นแข่งแทนโดยไม่ได้ใส่รูปใหม่: รูปเดิมเป็นของคนเก่า เอาออก
            + ($handover && ! array_key_exists('photo', $data) ? ['photo' => null] : [])
            + ($counts ? ['name_changes' => $athlete->name_changes + 1] : []));

        $note = 'ผู้แข่งคนที่ '.$athlete->position
            .($counts ? ' · เปลี่ยนชื่อครั้งที่ '.$athlete->name_changes : '')
            .($handover ? ' · ให้คนอื่นแข่งแทน' : '');
        AuditLog::record($counts ? 'race_athlete.renamed' : 'race_athlete.updated', $athlete->entry, $before, $athlete->only(array_keys($attributes)), $note, $actor);
        $entry->load('athletes')->refreshAgeGroup();

        if ($newLink && $entry->isConfirmed()) {
            $this->notify->inviteAthlete($athlete->fresh(['entry']));
        }

        if ($counts) {
            $this->notify->nameChanged($athlete->fresh(['entry']), $oldName, $actor, $handover ? $previousUser : null);
        }

        return $athlete;
    }

    /**
     * แก้หรือเพิ่มชื่อทีม (ประเภทคู่) เว้นว่าง = ไม่มีชื่อทีม แสดงชื่อผู้แข่งแทน
     * ผู้สมัครแก้เองได้ถึงวันปิดแก้ข้อมูลเหมือนข้อมูลผู้แข่ง · ทีมงาน ($byStaff) แก้ได้ทุกเวลา รวมวันงาน
     * แก้แค่ชื่อทีม ไม่แตะสถานะ การชำระ BIB หรือกลุ่มอายุ และไม่ส่งอีเมล
     */
    public function renameTeam(RaceEntry $entry, ?string $name, User $actor, bool $byStaff = false): RaceEntry
    {
        $entry->loadMissing('race', 'category');

        if (! $entry->category->isTeam()) {
            throw new RaceException('ประเภทนี้ไม่มีชื่อทีม');
        }

        if (! in_array($entry->status, [RaceEntryStatus::PendingPayment, RaceEntryStatus::Confirmed], true)) {
            throw new RaceException('ใบสมัครนี้แก้ชื่อทีมไม่ได้แล้ว');
        }

        if (! $byStaff) {
            if (! $entry->isOwnedBy($actor)) {
                throw new RaceException('เฉพาะผู้สมัครแก้ชื่อทีมได้');
            }

            if (! $entry->canEditDetails()) {
                throw new RaceException('เลยวันปิดแก้ไขข้อมูลแล้ว ติดต่อทีมงานถ้าต้องการเปลี่ยนชื่อทีม');
            }
        }

        $name = preg_replace('/\s+/u', ' ', trim((string) $name));
        $name = $name === '' ? null : $name;

        if ($name !== null && mb_strlen($name) > self::TEAM_NAME_MAX) {
            throw new RaceException('ชื่อทีมยาวได้ไม่เกิน '.self::TEAM_NAME_MAX.' ตัวอักษร');
        }

        $old = $entry->team_name;

        if ($name === $old) {
            return $entry;
        }

        $entry->forceFill(['team_name' => $name])->save();

        AuditLog::record('race_entry.team_renamed', $entry, ['team_name' => $old], ['team_name' => $name],
            'ชื่อทีม: '.($old ?? 'ไม่มี').' → '.($name ?? 'ไม่มี'), $actor);

        return $entry;
    }

    /** ชื่อ-นามสกุลแบบเทียบได้ ไม่สนช่องว่างเกินและตัวพิมพ์ */
    protected static function nameKey(array $a): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim(($a['first_name'] ?? '').' '.($a['last_name'] ?? ''))));
    }

    /**
     * ผู้สมัครยกเลิกใบของตัวเองที่ยังไม่ได้ชำระ คืนที่ให้คนอื่นทันที (ใบที่ชำระแล้วยกเลิกเองไม่ได้)
     * มีรายการชำระที่ค้างอยู่ (เช่น QR ที่ยังไม่หมดอายุ) ห้ามยกเลิก กันจ่ายเงินเข้ามาหลังยกเลิก
     */
    public function withdraw(RaceEntry $entry, User $user): void
    {
        DB::transaction(function () use ($entry, $user) {
            $e = RaceEntry::whereKey($entry->id)->lockForUpdate()->with('payments')->firstOrFail();

            if (! $e->isOwnedBy($user) || $e->status !== RaceEntryStatus::PendingPayment) {
                throw new RaceException('ยกเลิกได้เฉพาะใบของคุณที่ยังไม่ได้ชำระ');
            }

            // มีเงินเข้าแล้ว (เช่น ยอดไม่ตรงรอทีมงานตรวจ) ผู้สมัครยกเลิกเองไม่ได้ คืนเงินทำได้เฉพาะเจ้าหน้าที่หลังบ้าน
            if ($e->payments->contains(fn ($p) => $p->status === PaymentStatus::Succeeded)) {
                throw new RaceException('ใบนี้มีเงินเข้าแล้ว ยกเลิกเองไม่ได้ ติดต่อทีมงานเพื่อตรวจสอบ');
            }

            // รายการที่อาจยังจ่ายเข้ามาได้: QR ที่ยังไม่หมดอายุ หรือรายการอื่นที่เพิ่งเริ่มไม่เกิน 30 นาที
            $live = fn ($p) => $p->status === PaymentStatus::Pending && filled($p->provider_charge_id)
                && (isset($p->payload['expires_at']) ? now()->lt($p->payload['expires_at']) : $p->created_at?->gt(now()->subMinutes(30)));

            if ($e->payments->contains($live)) {
                throw new RaceException('ใบนี้มีรายการชำระที่ค้างอยู่ ถ้าสแกนหรือจ่ายไปแล้วรอสักครู่ให้ระบบยืนยัน ถ้ายังไม่ได้จ่าย รอให้ QR หมดอายุก่อนแล้วค่อยยกเลิก');
            }

            $e->update(['status' => RaceEntryStatus::Cancelled, 'cancelled_at' => now(), 'cancel_reason' => 'ผู้สมัครยกเลิกก่อนชำระ']);
            AuditLog::record('race_entry.withdrawn', $e, ['status' => RaceEntryStatus::PendingPayment->value], ['status' => RaceEntryStatus::Cancelled->value], 'ผู้สมัครยกเลิกก่อนชำระ', $user);
        });

        // อีเมลยืนยันการยกเลิกถึงผู้สมัครและผู้แข่งที่มีบัญชี พร้อมสำเนาผู้ดูแล เหมือนทุกขั้นตอนของการสมัคร
        $this->notify->cancelled($entry->fresh(['race', 'category', 'athletes', 'user']), 'ผู้สมัครยกเลิกก่อนชำระ');
    }

    /** ปิดใบที่หมดเวลาชำระ คืนที่ให้คนอื่น */
    public function expire(RaceEntry $entry): bool
    {
        $expired = DB::transaction(function () use ($entry) {
            $e = RaceEntry::whereKey($entry->id)->lockForUpdate()->first();

            if (! $e || $e->status !== RaceEntryStatus::PendingPayment || $e->hold_expires_at?->isFuture()) {
                return false;
            }

            $e->update(['status' => RaceEntryStatus::Expired]);

            return true;
        });

        if ($expired) {
            $this->notify->expired($entry->fresh(['race', 'user']));
        }

        return $expired;
    }

    public function expireDue(): int
    {
        return RaceEntry::query()
            ->where('status', RaceEntryStatus::PendingPayment->value)
            ->where('hold_expires_at', '<=', now())
            ->get()
            ->filter(fn (RaceEntry $e) => $this->expire($e))
            ->count();
    }

    /** ทีมงานยกเลิกใบสมัคร (คืนเงินแยกที่ RacePaymentService::refund) */
    public function cancel(RaceEntry $entry, User $admin, string $reason, bool $notify = true): void
    {
        $before = ['status' => $entry->status->value];

        $entry->update([
            'status' => RaceEntryStatus::Cancelled,
            'cancelled_at' => now(),
            'cancel_reason' => $reason,
        ]);

        AuditLog::record('race_entry.cancelled', $entry, $before, ['status' => RaceEntryStatus::Cancelled->value], $reason, $admin);

        if ($notify) {
            $this->notify->cancelled($entry->fresh(['race', 'athletes.user', 'user']), $reason);
        }
    }

    /** @return array<string, mixed> */
    protected function athleteAttributes(array $data): array
    {
        return [
            'first_name' => trim((string) ($data['first_name'] ?? '')),
            'last_name' => trim((string) ($data['last_name'] ?? '')),
            'nickname' => filled($data['nickname'] ?? null) ? trim($data['nickname']) : null,
            'gender' => (string) ($data['gender'] ?? ''),
            'birth_date' => $data['birth_date'] ?? null,
            'email' => filled($data['email'] ?? null) ? strtolower(trim((string) $data['email'])) : null,
            'phone' => filled($data['phone'] ?? null) ? (string) $data['phone'] : null,
            'shirt_size' => filled($data['shirt_size'] ?? null) ? $data['shirt_size'] : null,
            'run_5k_minutes' => is_numeric($data['run_5k_minutes'] ?? null) ? (int) $data['run_5k_minutes'] : null,
            'emergency_name' => trim((string) ($data['emergency_name'] ?? '')),
            'emergency_phone' => (string) ($data['emergency_phone'] ?? ''),
            'medical_note' => filled($data['medical_note'] ?? null) ? trim($data['medical_note']) : null,
        ]
            // รูปโปรไฟล์: เปลี่ยนเฉพาะเมื่อส่งมา (null = เอารูปออก) ไม่ส่ง = คงรูปเดิม
            + (array_key_exists('photo', $data) ? ['photo' => $data['photo']] : []);
    }

    /** เพศตามประเภท อายุขั้นต่ำ ณ วันแข่ง และอีเมลในทีมต้องไม่ซ้ำกัน */
    public function assertTeam(Race $race, RaceCategory $category, array $athletes): void
    {
        $genders = array_map(fn ($a) => $a['gender'] ?? null, $athletes);

        foreach ($genders as $g) {
            if (! in_array($g, [Gender::Male->value, Gender::Female->value], true)) {
                throw new RaceException('ระบุเพศชายหรือหญิงของผู้แข่งทุกคน เพื่อจัดประเภทและน้ำหนัก');
            }
        }

        if ($message = $category->gender_rule->violation($genders)) {
            throw new RaceException($message);
        }

        $eventDay = $race->event_starts_at ?? now();
        $min = $category->min_age ?? (int) $race->min_age;
        $max = $category->max_age;

        foreach (array_values($athletes) as $i => $a) {
            $age = $this->ageOn($a['birth_date'] ?? null, $eventDay);
            $who = count($athletes) > 1 ? 'ผู้แข่งคนที่ '.($i + 1).' ' : 'ผู้แข่ง';

            if ($age === null || $age < $min || ($max !== null && $age > $max)) {
                throw new RaceException($who.($age !== null ? 'อายุ '.$age.' ปี ณ วันแข่ง ' : '')
                    .'ประเภท '.$category->name.' รับ'.($max !== null ? 'อายุ '.$min.'–'.$max.' ปี' : 'อายุ '.$min.' ปีขึ้นไป').' ณ วันแข่ง');
            }

            if (! $category->requiresGuardian() && (blank($a['email'] ?? null) || blank($a['phone'] ?? null))) {
                throw new RaceException('กรอกอีเมลและเบอร์มือถือของ'.trim($who));
            }
        }

        $emails = array_filter(array_map(fn ($a) => strtolower((string) ($a['email'] ?? '')), $athletes));

        if (count($emails) !== count(array_unique($emails))) {
            throw new RaceException('ผู้แข่งแต่ละคนต้องใช้อีเมลของตัวเอง');
        }
    }

    /**
     * อีเมลของผู้แข่งต้องไม่อยู่ในใบสมัครอื่นที่ยังใช้งานได้ของงานเดียวกันแบบเดียวกัน
     * ลงได้อย่างละหนึ่งใบ: เดี่ยวหนึ่ง คู่หนึ่ง ($category ใช้ดูว่าใบนี้เป็นเดี่ยวหรือคู่ ไม่ส่งมา = ห้ามซ้ำทุกแบบ)
     */
    protected function assertEmailsFree(Race $race, array $athletes, ?int $exceptEntryId = null, ?RaceCategory $category = null): void
    {
        if ($clashes = $this->emailClashes($race, $athletes, $exceptEntryId, $category)) {
            throw new RaceException('อีเมล '.reset($clashes).' ลงแข่ง'.($category ? self::formatName($category) : '').'ของงานนี้ไว้แล้ว ลงได้อย่างละหนึ่งใบ (เดี่ยวหนึ่ง คู่หนึ่ง)');
        }
    }

    /**
     * ผู้แข่งที่อีเมลมีชื่อในใบอื่นของงานนี้แบบเดียวกันอยู่แล้ว ใช้บอกในขั้นกรอกข้อมูลก่อนถึงขั้นเซ็น
     *
     * @return array<int, string> ลำดับผู้แข่ง => อีเมล
     */
    public function emailClashes(Race $race, array $athletes, ?int $exceptEntryId = null, ?RaceCategory $category = null): array
    {
        $emails = collect($athletes)->map(fn ($a) => strtolower(trim((string) ($a['email'] ?? ''))))->filter();

        if ($emails->isEmpty()) {
            return [];
        }

        $taken = RaceAthlete::query()
            ->whereIn('email', $emails->unique()->values()->all())
            ->whereHas('entry', fn ($q) => $q->where('race_id', $race->id)
                ->when($exceptEntryId, fn ($q) => $q->whereKeyNot($exceptEntryId))
                ->when($category, fn ($q) => $q->whereHas('category', fn ($c) => $category->isTeam() ? $c->where('team_size', '>', 1) : $c->where('team_size', 1)))
                ->where(function ($q) {
                    $q->where('status', RaceEntryStatus::Confirmed->value)
                        ->orWhere(fn ($q) => $q->where('status', RaceEntryStatus::PendingPayment->value)->where('hold_expires_at', '>', now()));
                }))
            ->pluck('email')
            ->map(fn ($e) => strtolower(trim((string) $e)))
            ->all();

        return $emails->filter(fn ($e) => in_array($e, $taken, true))->all();
    }

    /** "ประเภทคู่" หรือ "ประเภทเดี่ยว" ใช้ในข้อความที่บอกว่าลงซ้ำแบบเดียวกันไม่ได้ */
    public static function formatName(RaceCategory $category): string
    {
        return $category->isTeam() ? 'ประเภทคู่' : 'ประเภทเดี่ยว';
    }

    protected function ageOn(mixed $birthDate, CarbonInterface $day): ?int
    {
        if (blank($birthDate)) {
            return null;
        }

        try {
            return (int) floor(Carbon::parse($birthDate)->startOfDay()->diffInYears($day->copy()->startOfDay(), false));
        } catch (\Throwable) {
            return null;
        }
    }
}
