<?php

namespace App\Services\Races;

use App\Enums\RaceStatus;
use App\Exceptions\RaceException;
use App\Models\AuditLog;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCategory;
use App\Models\RaceEntry;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * เปลี่ยนประเภทของใบที่ยืนยันแล้วในใบเดิม เช่น คู่ หญิง → เดี่ยว หญิง เมื่อคู่ถอนตัว (ผู้ดูแลระบบทำจากหลังบ้านเท่านั้น)
 *
 * - เลขใบสมัคร การชำระ BIB และแบบยินยอมของคนที่ยังแข่งอยู่ตามเดิม ไม่ต้องสมัครใหม่หรือใช้โค้ด
 * - คนที่ถอนตัวออกจากใบ (soft delete) แบบยินยอมของเขาถูกยกเลิกแต่ยังเก็บไว้
 * - ยอดของใบกลายเป็นราคาประเภทใหม่ (หักส่วนลดจากโค้ดเดิม) ส่วนที่จ่ายเกินคือส่วนต่างที่ต้องคืน RaceEntry::refundDue()
 * - ไม่คืนส่วนต่าง = ยอดของใบคงเท่าที่ชำระมา
 * - เพิ่มจำนวนคนไม่ได้ (เดี่ยว → คู่) เพราะคนใหม่ต้องกรอกข้อมูลและเซ็นเอง ให้สมัครใบใหม่
 */
class RaceCategoryChangeService
{
    /** สั่ง Omise คืนเข้าช่องทางเดิมทันที */
    public const OMISE = 'omise';

    /** ทีมงานโอนคืนเข้าบัญชีของผู้ชำระไปแล้ว บันทึกไว้ */
    public const TRANSFERRED = 'transferred';

    /** เปลี่ยนประเภทก่อน ค้างส่วนต่างไว้คืนด้วยปุ่ม "คืนเงิน" */
    public const LATER = 'later';

    public const NONE = 'none';

    public function __construct(
        protected RaceRegistrationService $registrations,
        protected RacePaymentService $payments,
        protected RaceNotifier $notify,
    ) {}

    /**
     * ประเภทที่ใบนี้เปลี่ยนไปได้: เปิดรับอยู่ รุ่นอายุเดียวกัน คนไม่เพิ่ม และมีผู้แข่งในใบที่ลงได้ตามเพศ
     *
     * @return Collection<int, RaceCategory>
     */
    public function options(RaceEntry $entry): Collection
    {
        if (! $entry->isConfirmed() || $entry->race->status === RaceStatus::Finished) {
            return collect();
        }

        return $entry->race->categories()->orderBy('sort_order')->get()
            ->filter(fn (RaceCategory $c) => $c->id !== $entry->race_category_id
                && $c->is_active
                && $c->requiresGuardian() === $entry->category->requiresGuardian()
                && ($c->team_size === $entry->athletes->count() || ($c->team_size === 1 && $entry->athletes->count() > 1))
                && $this->stayers($entry, $c)->isNotEmpty())
            ->each(fn (RaceCategory $c) => $c->setRelation('race', $entry->race))
            ->values();
    }

    /**
     * ผู้แข่งที่อยู่ต่อในประเภทใหม่ได้ เปลี่ยนเป็นเดี่ยว = เลือกหนึ่งคนจากคนเหล่านี้ จำนวนคนเท่าเดิม = ทุกคน
     *
     * @return Collection<int, RaceAthlete>
     */
    public function stayers(RaceEntry $entry, RaceCategory $to): Collection
    {
        return $to->team_size === $entry->athletes->count()
            ? ($to->gender_rule->violation($entry->athletes->pluck('gender')->all()) === null ? $entry->athletes->values() : collect())
            : $entry->athletes->filter(fn (RaceAthlete $a) => $to->gender_rule->violation([$a->gender]) === null)->values();
    }

    /**
     * ยอดของใบในประเภทใหม่ และส่วนต่างที่ต้องคืน ราคาใหม่แพงกว่าที่จ่ายมาไม่เก็บเพิ่ม (ยอดไม่เกินเดิม)
     *
     * @return array{base: float, tier: ?string, discount: float, amount: float, paid: float, due: float}
     */
    public function quote(RaceEntry $entry, RaceCategory $to): array
    {
        $price = $to->currentPrice();
        $base = round((float) $price['price'], 2);
        $discount = $entry->coupon ? $entry->coupon->discountFor($base) : min($base, (float) $entry->discount_amount);
        $amount = min((float) $entry->amount, round($base - $discount, 2));
        $payment = $entry->paidPayment();
        $paid = $payment && ! $payment->isRefunded() ? (float) $payment->amount : 0.0;

        return [
            'base' => $base,
            'tier' => $price['label'],
            'discount' => round($base - $amount, 2),
            'amount' => $amount,
            'paid' => $paid,
            'due' => max(0, round($paid - $amount, 2)),
        ];
    }

    /**
     * ส่วนต่างคืนทางไหนได้: สั่ง Omise ได้เฉพาะช่องทางที่ Omise คืนบางส่วนให้ และยังไม่เลยกำหนด
     */
    public function refundsOnline(RaceEntry $entry): bool
    {
        $payment = $entry->paidPayment();

        if (! $payment || $payment->isRefunded() || ! $payment->refundableOnline()) {
            return false;
        }

        $facts = $this->payments->refundFacts($payment);

        return $facts['online'] && $facts['window_open'] && $facts['partial'] !== false;
    }

    /**
     * @param  int|null  $keepAthleteId  คนที่ยังแข่ง เมื่อเปลี่ยนจากคู่เป็นเดี่ยว
     * @param  string|null  $refund  ต้องระบุเมื่อมีส่วนต่าง: OMISE, TRANSFERRED, LATER หรือ NONE
     * @return array{entry: RaceEntry, message: string, failed: ?string} failed = เปลี่ยนประเภทแล้วแต่คืนเงินไม่สำเร็จ
     */
    public function change(RaceEntry $entry, RaceCategory $to, User $admin, string $reason, ?int $keepAthleteId = null, ?string $refund = null): array
    {
        if (! $admin->isAdmin()) {
            throw new RaceException('เปลี่ยนประเภทได้เฉพาะผู้ดูแลระบบ');
        }

        if ($refund === self::OMISE && ! $this->refundsOnline($entry)) {
            throw new RaceException('ช่องทางที่ชำระมา Omise คืนส่วนต่างให้ไม่ได้ ต้องโอนคืนเอง');
        }

        $change = DB::transaction(function () use ($entry, $to, $admin, $reason, $keepAthleteId, $refund) {
            // ลำดับล็อกเดียวกับตอนสมัคร: งาน → ประเภท กันที่เต็มพร้อมกับคนที่กำลังสมัคร
            $race = Race::whereKey($entry->race_id)->lockForUpdate()->firstOrFail();
            $to = RaceCategory::whereKey($to->id)->lockForUpdate()->firstOrFail()->setRelation('race', $race);
            $e = RaceEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $e->load('athletes.user', 'athletes.consents', 'category', 'payments', 'coupon')->setRelation('race', $race);

            return $this->apply($e, $to, $admin, $reason, $keepAthleteId, $refund);
        });

        $fresh = fn () => RaceEntry::with(['race', 'category', 'athletes.user', 'user', 'payments'])->findOrFail($entry->id);
        $payment = $fresh()->paidPayment();
        $message = 'เปลี่ยนเป็น '.$to->name.' แล้ว';
        $failed = null;
        $refunded = 0.0;

        // เปลี่ยนประเภทบันทึกก่อน แล้วจึงสั่งเงิน: Omise ล่มก็ยังเห็นส่วนต่างค้างอยู่ในใบ กด "คืนเงิน" ซ้ำได้ ไม่มีเงินหาย
        if ($payment && $change['due'] > 0 && in_array($refund, [self::OMISE, self::TRANSFERRED], true)) {
            try {
                $message .= ' · '.$this->payments->refund($payment, $admin, 'เปลี่ยนจาก '.$change['from'].' เป็น '.$to->name.' คืนส่วนต่าง · '.$reason,
                    $change['due'], manual: $refund === self::TRANSFERRED);
                $refunded = $change['due'];
            } catch (RaceException $e) {
                $failed = $e->getMessage();
            }
        }

        $this->notify->categoryChanged($fresh(), $change['from'], $change['gone'], $reason, $refunded);

        return ['entry' => $fresh(), 'message' => $message, 'failed' => $failed];
    }

    /** @return array{from: string, due: float, gone: Collection<int, RaceAthlete>} */
    protected function apply(RaceEntry $e, RaceCategory $to, User $admin, string $reason, ?int $keepAthleteId, ?string $refund): array
    {
        if ($to->id === $e->race_category_id) {
            throw new RaceException('ใบนี้อยู่ประเภท '.$to->name.' แล้ว');
        }

        if (! $e->isConfirmed()) {
            throw new RaceException('เปลี่ยนประเภทได้เฉพาะใบที่ยืนยันแล้ว ใบที่ยังไม่ชำระให้ยกเลิกแล้วสมัครใหม่');
        }

        if ($e->checked_in_at) {
            throw new RaceException('ใบนี้เช็กอินแล้ว กด "ยกเลิกเช็กอิน" ก่อนเปลี่ยนประเภท');
        }

        if ($e->heldCards()->exists()) {
            throw new RaceException('ผู้แข่งในใบนี้ยังถือการ์ดจับเวลาอยู่ รับการ์ดคืนก่อนเปลี่ยนประเภท');
        }

        if (! $this->options($e)->contains('id', $to->id)) {
            throw new RaceException('ใบนี้เปลี่ยนเป็นประเภท '.$to->name.' ไม่ได้');
        }

        $stay = $this->stayers($e, $to);

        if ($to->team_size < $e->athletes->count()) {
            $stay = $stay->where('id', $keepAthleteId)->values();

            if ($stay->count() !== $to->team_size) {
                throw new RaceException('เลือกผู้แข่งที่จะลง '.$to->name);
            }
        }

        $people = $stay->map(fn (RaceAthlete $a) => $a->only(['gender', 'birth_date', 'email', 'phone']))->all();
        $this->registrations->assertTeam($e->race, $to, $people);
        $this->assertNotEnteredElsewhere($e, $to, $stay, $people);

        if ($this->isFull($e, $to)) {
            throw new RaceException('ประเภท '.$to->name.' เต็มแล้ว');
        }

        $quote = $this->quote($e, $to);

        if ($quote['due'] > 0 && ! in_array($refund, [self::OMISE, self::TRANSFERRED, self::LATER, self::NONE], true)) {
            throw new RaceException('เลือกว่าจะคืนส่วนต่าง ฿'.number_format($quote['due'], 2).' อย่างไร');
        }

        // ไม่คืนส่วนต่าง หรือเคยคืนเงินใบนี้ไปแล้ว (คืนได้ครั้งเดียวต่อรายการ): ยอดของใบคงเดิม
        $keepPrice = ($quote['due'] > 0 && $refund === self::NONE) || $e->paidPayment()?->isRefunded();
        $from = $e->category->name;
        $before = ['category' => $from, 'amount' => (string) $e->amount, 'athletes' => $e->athleteNames(', '), 'team_name' => $e->team_name];
        $gone = $e->athletes->whereNotIn('id', $stay->pluck('id'))->values();

        $this->withdraw($e, $gone, $stay, $admin, $from, $to);

        $e->update([
            'race_category_id' => $to->id,
            'team_name' => $to->isTeam() ? $e->team_name : null,
        ] + ($keepPrice ? [] : [
            'price_tier' => $quote['tier'],
            'base_price' => $quote['base'],
            'discount_amount' => $quote['discount'],
            'amount' => $quote['amount'],
        ]));

        $e->load('athletes')->setRelation('category', $to)->refreshAgeGroup();

        AuditLog::record('race_entry.category_changed', $e, $before, [
            'category' => $to->name, 'amount' => (string) $e->amount, 'athletes' => $e->athleteNames(', '),
            'due' => number_format($keepPrice ? 0 : $quote['due'], 2, '.', ''), 'refund' => $quote['due'] > 0 ? $refund : null,
        ], $from.' → '.$to->name.($gone->isEmpty() ? '' : ' · '.$gone->map(fn (RaceAthlete $a) => $a->fullName())->implode(', ').' ถอนตัว').' · '.$reason, $admin);

        return ['from' => $from, 'due' => $keepPrice ? 0.0 : $quote['due'], 'gone' => $gone];
    }

    /**
     * เอาคนที่ถอนตัวออกจากใบ แล้วเรียงลำดับคนที่เหลือใหม่จาก 1
     *
     * @param  Collection<int, RaceAthlete>  $gone
     * @param  Collection<int, RaceAthlete>  $stay
     */
    protected function withdraw(RaceEntry $e, Collection $gone, Collection $stay, User $admin, string $from, RaceCategory $to): void
    {
        $next = max(RaceAthlete::WITHDRAWN_POSITION, (int) RaceAthlete::withTrashed()->where('race_entry_id', $e->id)->max('position') + 1);

        foreach ($gone as $athlete) {
            $athlete->consents()->whereNull('revoked_at')->update([
                'revoked_at' => now(), 'revoked_by_user_id' => $admin->id, 'revoke_reason' => 'ถอนตัว เปลี่ยนจาก '.$from.' เป็น '.$to->name,
            ]);
            $athlete->update(['position' => $next++]);
            $athlete->delete();
        }

        foreach ($stay->sortBy('position')->values() as $i => $athlete) {
            $athlete->update(['position' => $i + 1]);
        }
    }

    /** ลงได้อย่างละหนึ่งใบ (เดี่ยวหนึ่ง คู่หนึ่ง) เทียบทั้งอีเมลและบัญชี */
    protected function assertNotEnteredElsewhere(RaceEntry $e, RaceCategory $to, Collection $stay, array $people): void
    {
        $clashes = $this->registrations->emailClashes($e->race, $people, $e->id, $to);

        foreach ($stay as $i => $athlete) {
            $other = $athlete->user ? $e->race->athleteEntryFor($athlete->user, $e->id, team: $to->isTeam()) : null;

            if ($other || isset($clashes[$i])) {
                throw new RaceException($athlete->fullName().' ลง'.RaceRegistrationService::formatName($to).'ของงานนี้ไว้แล้ว'
                    .($other ? 'ในใบ '.$other->reference : '').' ลงได้อย่างละหนึ่งใบ');
            }
        }
    }

    /** ใบนี้ถือที่ของงานอยู่แล้ว จึงดูแค่ที่ว่างของประเภท และของรุ่นเมื่อย้ายข้ามรุ่น */
    public function isFull(RaceEntry $e, RaceCategory $to): bool
    {
        $left = $to->division() === $e->category->division() ? null : $e->race->divisionRemaining($to->division());

        return ($to->remaining() ?? 1) <= 0 || ($left ?? 1) <= 0;
    }
}
