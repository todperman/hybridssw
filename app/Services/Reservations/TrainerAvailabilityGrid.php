<?php

namespace App\Services\Reservations;

use App\Enums\ReservationStatus;
use App\Enums\TrainerStatus;
use App\Models\Branch;
use App\Models\Reservation;
use App\Models\Trainer;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * ตารางเวลาว่างของ Trainer ทั้งสาขาในหนึ่งวัน สำหรับหลังบ้าน: แถว = Trainer, คอลัมน์ = ชั่วโมงที่ยิมเปิด
 *
 * สถานะต่อช่อง (ตัดสินแบบเดียวกับที่ลูกค้าเห็นตอนเลือก Trainer):
 *   booked / pending = มีงานยืนยันแล้ว / รอชำระ (ลิงก์ไปการจอง)
 *   leave = ลา, off = ไม่ได้เปิดเวลาว่าง, blocked = อยู่ในเวลาว่างแต่รับงานไม่ได้ (หยุดรับงาน ใบรับรอง/สัญญาหมด)
 *   past = ผ่านไปแล้ว, free = ว่าง ลูกค้าเลือกได้
 * ถามฐานข้อมูลครั้งเดียวต่อประเภทข้อมูล ไม่ใช่ต่อช่อง
 */
class TrainerAvailabilityGrid
{
    public function __construct(protected OpeningHours $hours, protected Availability $availability) {}

    /**
     * @return array{slots: array<int, CarbonImmutable>, rows: array<int, array>, freeBySlot: array<string, int>, totals: array{free: int, booked: int, trainers: int}}
     */
    public function day(Branch $branch, CarbonInterface $date): array
    {
        $date = CarbonImmutable::parse($date)->startOfDay();
        $slots = $this->hours->slotsOn($branch, $date);
        $trainers = $this->trainers($branch, $date, $date);
        $reservations = $this->reservations($trainers, $date, $date->endOfDay());

        $rows = [];
        $freeBySlot = array_fill_keys(array_map(fn ($s) => $s->format('H:i'), $slots), 0);
        $totals = ['free' => 0, 'booked' => 0, 'trainers' => $trainers->count()];

        foreach ($trainers as $trainer) {
            $reason = $this->blockReason($trainer);
            $cells = [];
            $free = 0;
            $booked = 0;
            $seen = [];

            foreach ($slots as $slot) {
                $key = $slot->format('H:i');
                $r = $reservations->get($trainer->id, collect())->first(fn (Reservation $r) => $r->starts_at->lte($slot) && $r->ends_at->gt($slot));

                if ($r) {
                    $status = $r->status === ReservationStatus::Confirmed ? 'booked' : 'pending';
                    $cells[$key] = ['status' => $status, 'reservation' => $r, 'first' => ! isset($seen[$r->id])];
                    $seen[$r->id] = true;
                    $booked++;

                    continue;
                }

                $state = $this->availability->scheduleState($trainer, $slot);

                if ($state === 'free' && $reason) {
                    $state = 'blocked';
                } elseif ($state === 'free' && $slot->lte(now())) {
                    $state = 'past';
                }

                if ($state === 'free') {
                    $free++;
                    $freeBySlot[$key]++;
                }

                $cells[$key] = ['status' => $state, 'reservation' => null, 'first' => false];
            }

            $totals['free'] += $free;
            $totals['booked'] += $booked;

            $rows[] = [
                'trainer' => $trainer,
                'cells' => $cells,
                'free' => $free,
                'booked' => $booked,
                'reason' => $reason,
                'noSchedule' => $trainer->availabilities->isEmpty(),
            ];
        }

        return ['slots' => $slots, 'rows' => $rows, 'freeBySlot' => $freeBySlot, 'totals' => $totals];
    }

    /**
     * ชั่วโมงว่างรวมของ Trainer ทุกคนต่อวัน ไว้ทำแถบเลือกวันล่วงหน้า
     *
     * @return array<string, array{free: int, booked: int, closed: bool}>
     */
    public function summary(Branch $branch, CarbonInterface $from, int $days): array
    {
        $from = CarbonImmutable::parse($from)->startOfDay();
        $to = $from->addDays($days - 1);
        $trainers = $this->trainers($branch, $from, $to);
        $reservations = $this->reservations($trainers, $from, $to->endOfDay());
        $out = [];

        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $slots = $this->hours->slotsOn($branch, $d);
            $free = 0;
            $booked = 0;

            foreach ($trainers as $trainer) {
                $reason = $this->blockReason($trainer);

                foreach ($slots as $slot) {
                    if ($reservations->get($trainer->id, collect())->contains(fn (Reservation $r) => $r->starts_at->lte($slot) && $r->ends_at->gt($slot))) {
                        $booked++;
                    } elseif (! $reason && $slot->gt(now()) && $this->availability->scheduleState($trainer, $slot) === 'free') {
                        $free++;
                    }
                }
            }

            $out[$d->toDateString()] = ['free' => $free, 'booked' => $booked, 'closed' => $slots === []];
        }

        return $out;
    }

    /**
     * มุมมองของสมาชิก: Trainer ที่รับงานได้ พร้อมชั่วโมงที่ "จองได้จริง" (Trainer ว่าง และยิมว่าง)
     * ไม่บอกว่าไม่ว่างเพราะอะไร (งานของคนอื่น ลา หรือยิมถูกจอง) เพื่อความเป็นส่วนตัว
     *
     * state ต่อชั่วโมง: free = จองได้, busy = ไม่ว่าง, mine = การจองของผู้ดูกับ Trainer คนนี้, past = ผ่านไปแล้ว, off = ไม่เปิดรับ
     * run = จำนวนชั่วโมงที่จองต่อเนื่องได้จากชั่วโมงนี้
     *
     * @return array<int, array{trainer: \App\Models\Trainer, slots: array<int, array{start: CarbonImmutable, state: string, run: int}>, free: int, opens: ?string}>
     */
    public function memberDay(Branch $branch, CarbonInterface $date, ?\App\Models\User $viewer, bool $beyondWindow = false): array
    {
        $date = CarbonImmutable::parse($date)->startOfDay();
        $grid = $this->day($branch, $date);
        $gym = collect(app(CalendarService::class)->day($branch, $date, $viewer))->keyBy(fn ($s) => $s['start']->format('H:i'));
        $out = [];

        foreach ($grid['rows'] as $row) {
            if ($row['reason'] || $row['noSchedule']) {
                continue;
            }

            $slots = [];

            foreach ($grid['slots'] as $slot) {
                $key = $slot->format('H:i');
                $cell = $row['cells'][$key];
                $gymStatus = $gym[$key]['status'] ?? 'taken';

                $state = match (true) {
                    $cell['status'] === 'off' => 'off',
                    $cell['status'] === 'past' || $slot->lte(now()) => 'past',
                    $cell['reservation'] !== null && $gymStatus === 'mine' => 'mine',
                    $cell['status'] === 'free' && $gymStatus === 'free' && ! $beyondWindow => 'free',
                    default => 'busy',
                };

                $slots[] = ['start' => $slot, 'state' => $state, 'run' => 0];
            }

            // นับชั่วโมงจองต่อเนื่องได้จากท้ายมาหน้า
            $run = 0;

            for ($i = count($slots) - 1; $i >= 0; $i--) {
                $contiguous = isset($slots[$i + 1]) && $slots[$i]['start']->addHour()->equalTo($slots[$i + 1]['start']);
                $run = $slots[$i]['state'] === 'free' ? ($contiguous ? $run + 1 : 1) : 0;
                $slots[$i]['run'] = $run;
            }

            $open = collect($slots)->reject(fn ($s) => $s['state'] === 'off');

            $out[] = [
                'trainer' => $row['trainer'],
                'slots' => $slots,
                'free' => collect($slots)->where('state', 'free')->count(),
                'opens' => $open->isEmpty() ? null : $open->first()['start']->format('H:i').'–'.$open->last()['start']->addHour()->format('H:i'),
            ];
        }

        // คนที่ว่างมากขึ้นก่อน คนที่วันนี้ไม่เปิดรับไว้ท้าย
        return collect($out)->sortBy([fn ($a, $b) => ($b['free'] <=> $a['free']), fn ($a, $b) => strcmp((string) $a['trainer']->user?->name, (string) $b['trainer']->user?->name)])->values()->all();
    }

    /**
     * สรุปรายวันสำหรับแถบเลือกวันของสมาชิก ถามฐานข้อมูลครั้งเดียวทั้งช่วง
     * trainers = จำนวน Trainer ที่มีอย่างน้อยหนึ่งชั่วโมงจองได้ (Trainer ว่างและยิมว่าง)
     * state: open = มีคนว่าง, full = มี Trainer เปิดรับแต่ถูกจองหมด, off = ไม่มี Trainer เปิดรับ (ไม่ได้ตั้งเวลาหรือลา),
     *        closed = ยิมปิด, past = วันนี้ชั่วโมงที่เหลือผ่านไปหมดแล้ว
     *
     * @return array<string, array{trainers: int, state: string, closed: bool}>
     */
    public function memberStrip(Branch $branch, CarbonInterface $from, int $days): array
    {
        $from = CarbonImmutable::parse($from)->startOfDay();
        $to = $from->addDays($days - 1);
        $trainers = $this->trainers($branch, $from, $to)->reject(fn (Trainer $t) => $this->blockReason($t) || $t->availabilities->isEmpty());
        $reservations = $this->reservations($trainers, $from, $to->endOfDay());
        $gymLocked = $this->availability->lockedSlots(\App\Models\SlotLock::GYM, $branch->id, $from, $to->endOfDay());
        $out = [];

        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $all = $this->hours->slotsOn($branch, $d);
            $future = array_filter($all, fn ($s) => $s->gt(now()));
            $count = 0;
            $scheduled = false;

            foreach ($trainers as $trainer) {
                foreach ($future as $slot) {
                    if ($this->availability->scheduleState($trainer, $slot) !== 'free') {
                        continue;
                    }

                    $scheduled = true;

                    if (! isset($gymLocked[$slot->format('Y-m-d H:i')])
                        && ! $reservations->get($trainer->id, collect())->contains(fn (Reservation $r) => $r->starts_at->lte($slot) && $r->ends_at->gt($slot))) {
                        $count++;

                        break;
                    }
                }
            }

            $state = match (true) {
                $all === [] => 'closed',
                $future === [] => 'past',
                $count > 0 => 'open',
                $scheduled => 'full',
                default => 'off',
            };

            $out[$d->toDateString()] = ['trainers' => $count, 'state' => $state, 'closed' => $all === []];
        }

        return $out;
    }

    /** เหตุผลที่ Trainer รับงานใหม่ไม่ได้ (null = รับได้) */
    public function blockReason(Trainer $trainer): ?string
    {
        return match (true) {
            ! $trainer->accepts_bookings => 'หยุดรับงานใหม่',
            $trainer->hasCertificationExpired() => 'ใบรับรองหมดอายุ',
            ! $trainer->isContractActive() => 'สัญญาไม่อยู่ในช่วง',
            default => null,
        };
    }

    /** Trainer ที่อนุมัติแล้วของสาขา พร้อมเวลาว่างและวันลาในช่วงที่ดู */
    protected function trainers(Branch $branch, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return Trainer::query()
            ->where('branch_id', $branch->id)
            ->where('status', TrainerStatus::Approved->value)
            ->with(['user', 'availabilities', 'timeOffs' => fn ($q) => $q->whereBetween('date', [$from->toDateString(), $to->toDateString()])])
            ->get()
            ->sortBy(fn (Trainer $t) => $t->user?->name)
            ->values();
    }

    /** งานที่ยังถือเวลาของ Trainer เหล่านี้ (รอชำระที่หมดเวลากันแล้วไม่นับ) จัดกลุ่มตาม Trainer */
    protected function reservations(Collection $trainers, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        if ($trainers->isEmpty()) {
            return collect();
        }

        return Reservation::query()
            ->whereIn('trainer_id', $trainers->modelKeys())
            ->where('starts_at', '<', $to)
            ->where('ends_at', '>', $from)
            ->where(fn ($q) => $q
                ->where('status', ReservationStatus::Confirmed->value)
                ->orWhere(fn ($q) => $q->where('status', ReservationStatus::PendingPayment->value)->where('hold_expires_at', '>', now())))
            ->with('payer.user')
            ->withCount('participants')
            ->get()
            ->groupBy('trainer_id');
    }
}
