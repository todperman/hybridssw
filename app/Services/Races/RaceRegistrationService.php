<?php

namespace App\Services\Races;

use App\Enums\Gender;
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
 * - สมัครให้คนอื่นได้ (ครอบครัว เพื่อน ลูกทีม) แต่ค้างชำระได้ทีละใบ ต้องชำระหรือรอหมดเวลาก่อนสมัครใบถัดไป
 * - ผู้แข่งที่ไม่ใช่เจ้าของบัญชีผู้สมัครต้องเปิดลิงก์ยืนยันข้อมูลและยอมรับกติกาด้วยตนเอง
 */
class RaceRegistrationService
{
    public function __construct(protected RaceNotifier $notify) {}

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
     */
    public function register(
        RaceCategory $category,
        User $user,
        array $athletes,
        ?string $teamName = null,
        ?string $couponCode = null,
        bool $registrantRaces = true,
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

        $entry = DB::transaction(function () use ($category, $race, $user, $athletes, $teamName, $couponCode, $registrantRaces, $guardian) {
            // ล็อกแถวงานไว้ก่อน ทุกประเภทใช้ยอดรับรวมเดียวกัน คนที่สมัครพร้อมกันคนละประเภทต้องรอกัน
            $race = Race::whereKey($race->id)->lockForUpdate()->firstOrFail();
            // ล็อกประเภทนี้ไว้ คนอื่นที่สมัครประเภทเดียวกันพร้อมกันต้องรอจนเรานับและบันทึกเสร็จ
            $category = RaceCategory::whereKey($category->id)->lockForUpdate()->firstOrFail();
            // ล็อกแถวผู้ใช้ไว้ด้วย กันกดสมัครสองแท็บพร้อมกันแล้วได้ใบค้างชำระสองใบ
            User::whereKey($user->id)->lockForUpdate()->first();

            if ($unpaid = $race->unpaidEntryBy($user)) {
                throw new RaceException('คุณมีใบสมัคร '.$unpaid->reference.' ที่ยังไม่ได้ชำระ ชำระหรือรอให้หมดเวลาก่อนสมัครใบถัดไป');
            }

            if ($registrantRaces && ($other = $race->athleteEntryFor($user))) {
                throw new RaceException('คุณมีชื่อลงแข่งในใบสมัคร '.$other->reference.' แล้ว ถ้าจะสมัครให้คนอื่นเลือก "สมัครให้คนอื่น"');
            }

            $this->assertEmailsFree($race, $athletes);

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
                'status' => $free ? RaceEntryStatus::Confirmed : RaceEntryStatus::PendingPayment,
                'source' => RaceEntry::SOURCE_ONLINE,
                'price_tier' => $quote['tier'],
                'base_price' => $quote['base'],
                'race_coupon_id' => $quote['coupon']?->id,
                'discount_amount' => $quote['discount'],
                'amount' => max(0, $quote['amount']),
                'hold_expires_at' => now()->addMinutes(max(5, (int) $race->hold_minutes)),
                'confirmed_at' => $free ? now() : null,
            ]);

            foreach ($athletes as $i => $data) {
                $self = $registrantRaces && $i === 0;
                // ยอมรับกติกาแล้วตอนสมัคร: ผู้สมัครที่ลงแข่งเอง หรือผู้ปกครองยอมรับแทนเด็ก
                $accepted = $self || $guardian;

                $entry->athletes()->create($this->athleteAttributes($data) + [
                    'position' => $i + 1,
                    'user_id' => $self ? $user->id : null,
                    'claim_token' => $accepted ? null : RaceAthlete::newClaimToken(),
                    'rules_version' => $accepted ? $race->rules_version : null,
                    'accepted_at' => $accepted ? now() : null,
                    'accepted_by_user_id' => $accepted ? $user->id : null,
                ]);
            }

            return $entry;
        });

        $entry->load('race', 'category', 'athletes')->refreshAgeGroup();

        // อีเมลขั้นแรก: ใบฟรียืนยันทันที ใบที่ต้องจ่ายได้อีเมล "รอชำระ" พร้อมเวลาที่กันที่ไว้
        $fresh = $entry->fresh(['race', 'category', 'athletes', 'user']);
        $entry->isConfirmed() ? $this->notify->confirmed($fresh) : $this->notify->submitted($fresh);

        return $entry;
    }

    /** ผู้แข่งเปิดลิงก์ของตัวเอง: ผูกบัญชี ตรวจข้อมูลของตัวเอง และยอมรับกติกา */
    public function claim(RaceAthlete $athlete, User $user, array $data): RaceAthlete
    {
        $claimed = DB::transaction(function () use ($athlete, $user, $data) {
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

            if ($other = $entry->race->athleteEntryFor($user, $entry->id)) {
                throw new RaceException('บัญชีนี้มีชื่อลงแข่งในใบสมัคร '.$other->reference.' ของงานนี้แล้ว');
            }

            $attributes = $this->athleteAttributes($data);
            $team = $entry->athletes->map(fn (RaceAthlete $a) => $a->id === $athlete->id ? $attributes : $a->only(['gender', 'birth_date', 'email', 'phone']))->all();
            $this->assertTeam($entry->race, $entry->category, $team);

            if (filled($attributes['email']) && strcasecmp($attributes['email'], (string) $athlete->email) !== 0) {
                $this->assertEmailsFree($entry->race, [$attributes], $entry->id);
            }

            $athlete->update($attributes + [
                'user_id' => $user->id,
                'rules_version' => $entry->race->rules_version,
                'accepted_at' => now(),
                'accepted_by_user_id' => $user->id,
            ]);

            $entry->load('athletes')->refreshAgeGroup();

            return $athlete;
        });

        $this->notify->athleteAccepted($claimed->fresh(['entry']));

        return $claimed;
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
            $this->assertEmailsFree($entry->race, [$attributes], $entry->id);
        }

        $before = $athlete->only(array_keys($attributes));
        $oldName = $athlete->fullName();
        $previousUser = $athlete->user;
        $emailChanged = strcasecmp((string) $attributes['email'], (string) $athlete->email) !== 0;
        // ผู้แข่งที่ผูกบัญชีแล้วเปลี่ยนทั้งชื่อและอีเมล = ให้คนอื่นแข่งแทน: ปลดบัญชีเดิม คนใหม่ยืนยันและยอมรับกติกาเองผ่านลิงก์
        $handover = $renamed && $emailChanged && $athlete->user_id !== null && ! $entry->category->requiresGuardian();
        // แก้อีเมลของผู้แข่งที่ยังไม่ยืนยัน: ลิงก์เดิมอาจส่งไปผิดคน จึงออกลิงก์ใหม่และส่งไปที่อีเมลใหม่
        $newLink = $handover || ($athlete->claim_token !== null && $athlete->user_id === null && $emailChanged);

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

    /** ชื่อ-นามสกุลแบบเทียบได้ ไม่สนช่องว่างเกินและตัวพิมพ์ */
    protected static function nameKey(array $a): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim(($a['first_name'] ?? '').' '.($a['last_name'] ?? ''))));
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

    /** อีเมลของผู้แข่งต้องไม่อยู่ในใบสมัครอื่นที่ยังใช้งานได้ของงานเดียวกัน */
    protected function assertEmailsFree(Race $race, array $athletes, ?int $exceptEntryId = null): void
    {
        $emails = array_values(array_filter(array_map(fn ($a) => strtolower(trim((string) ($a['email'] ?? ''))), $athletes)));

        $taken = RaceAthlete::query()
            ->whereIn('email', $emails)
            ->whereHas('entry', fn ($q) => $q->where('race_id', $race->id)
                ->when($exceptEntryId, fn ($q) => $q->whereKeyNot($exceptEntryId))
                ->where(function ($q) {
                    $q->where('status', RaceEntryStatus::Confirmed->value)
                        ->orWhere(fn ($q) => $q->where('status', RaceEntryStatus::PendingPayment->value)->where('hold_expires_at', '>', now()));
                }))
            ->value('email');

        if ($taken) {
            throw new RaceException('อีเมล '.$taken.' มีใบสมัครของงานนี้อยู่แล้ว');
        }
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
