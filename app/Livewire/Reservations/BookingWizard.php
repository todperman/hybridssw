<?php

namespace App\Livewire\Reservations;

use App\Exceptions\ReservationException;
use App\Models\Branch;
use App\Models\Coupon;
use App\Models\Member;
use App\Models\Reservation;
use App\Models\Trainer;
use App\Services\Reservations\Availability;
use App\Services\Reservations\MemberLookup;
use App\Services\Reservations\ReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * หน้าจองยิม ใช้ทั้ง Trainee และ Trainer
 *
 * Trainee: ผู้จองอยู่ในกลุ่มเสมอ เลือก Trainer ที่ว่างครบช่วงเอง
 * Trainer: เพิ่มลูกเทรน 1–6 คน ระบบกำหนดผู้จองเป็น Trainer ประจำการจอง
 * ทั้งสองแบบต้องเลือกผู้ชำระเงินหนึ่งคนจากผู้เข้าร่วม
 *
 * หน้านี้แค่ช่วยเลือก ตัดสินจริงทุกอย่างที่ ReservationService
 */
class BookingWizard extends Component
{
    /** trainee | trainer มาจากเส้นทางที่เปิด ห้ามเปลี่ยนจากหน้าเว็บ */
    #[Locked]
    public string $mode = 'trainee';

    public string $date = '';

    /** ใช้ตัวเดียวทั้งคำขอ เวลาเปิดที่คำนวณแล้วจะได้ไม่ถูกถามซ้ำในแต่ละส่วนของหน้า */
    protected ?Availability $availabilityService = null;
    public int $hours = 1;
    public ?string $start = null;

    /** @var array<int, int> */
    public array $memberIds = [];

    /** จำนวนคนทั้งหมดที่มา คนที่ไม่ได้เพิ่มเป็นสมาชิกนับเป็นผู้ติดตาม (ไม่ต้องมีบัญชี) */
    public int $people = 1;

    /** @var array<int, array{name: string, phone: string}> ชื่อเล่นและเบอร์ของผู้ติดตามแต่ละคน */
    public array $guestRows = [];
    public string $lookup = '';
    public ?string $lookupError = null;

    /** โค้ดที่พิมพ์ และโค้ดที่ตรวจผ่านแล้ว (ตรวจซ้ำอีกครั้งตอนบันทึกเสมอ) */
    public string $couponCode = '';
    public ?string $couponApplied = null;
    public ?string $couponError = null;

    public ?int $trainerId = null;
    public bool $noTrainer = false;

    /** ผู้จองกด "มี Trainer" เอง (หรือมาจากหน้าตาราง Trainer) ไม่ต้องสลับกลับไปเข้าใช้เองให้อีก */
    public bool $wantsTrainer = false;
    public ?int $payerId = null;

    public ?string $error = null;

    public function mount(): void
    {
        // middleware ของแต่ละกลุ่มเส้นทางกันสิทธิ์และสถานะอนุมัติไว้แล้ว
        $user = auth()->user();
        $this->mode = self::modeFor(auth()->user());

        $this->date = now()->toDateString();

        if ($this->isTrainee()) {
            $this->memberIds = [$user->member->id];
            $this->payerId = $user->member->id;
        } else {
            $this->trainerId = $user->trainer->id;
        }

        // เข้าใช้เองได้ = ตั้งต้นที่ "เข้าใช้เอง ไม่มี Trainer" ผู้จองกดเปลี่ยนเป็นมี Trainer ได้
        $this->noTrainer = $this->isTrainee() && $this->mayGoWithoutTrainer;

        $this->prefillFromQuery();
    }

    /** มาจากปฏิทิน: ?date=&start=&hours= เลือกวัน ชั่วโมง และเวลาเริ่มให้ ถ้าช่องนั้นยังว่างอยู่ */
    protected function prefillFromQuery(): void
    {
        $date = request()->query('date');
        $start = request()->query('start');
        $hours = (int) request()->query('hours', 1);

        if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return;
        }

        $this->date = $date;
        $this->hours = max(1, min($hours, (int) $this->branch->max_booking_hours));

        if (is_string($start) && preg_match('/^\d{2}:\d{2}$/', $start)) {
            $open = collect($this->startTimes)->contains(fn ($t) => $t->format('H:i') === $start);

            if ($open) {
                $this->start = $start;

                // มาจากหน้าตาราง Trainer: เลือก Trainer ให้เลย ถ้ายังว่างครบช่วงนั้น
                $trainer = (int) request()->query('trainer');

                if ($trainer && $this->isTrainee()) {
                    if ($this->trainers->contains('id', $trainer)) {
                        $this->trainerId = $trainer;
                        $this->noTrainer = false;
                        $this->wantsTrainer = true;
                    } else {
                        $this->error = 'Trainer ที่เลือกไม่ว่างช่วงนี้แล้ว เลือก Trainer คนอื่นได้เลย';
                    }
                }
            } else {
                $this->error = 'ช่วง '.$start.' ถูกจองไปแล้วหรือเลยเวลา เลือกเวลาอื่นได้เลย';
            }
        }
    }

    public function isTrainee(): bool
    {
        return $this->mode === 'trainee';
    }

    #[Computed]
    public function branch(): Branch
    {
        $user = auth()->user();

        return $this->isTrainee() ? $user->member->branch : $user->trainer->branch;
    }

    /** @return Collection<int, CarbonImmutable> */
    #[Computed]
    public function days(): Collection
    {
        $today = CarbonImmutable::today();

        return collect(range(0, (int) $this->branch->booking_window_days))
            ->map(fn (int $i) => $today->addDays($i));
    }

    /** @return array<int, CarbonImmutable> */
    #[Computed]
    public function startTimes(): array
    {
        $times = $this->availability()->gymStartTimes($this->branch, CarbonImmutable::parse($this->date), $this->hours);

        // Trainer จองให้ลูกเทรน ต้องแสดงเฉพาะเวลาที่ตัวเองว่างด้วย
        if (! $this->isTrainee()) {
            $times = $this->availability()->trainerStartTimes(auth()->user()->trainer, $times, $this->hours);
        }

        return $times;
    }

    #[Computed]
    public function startAt(): ?CarbonImmutable
    {
        return $this->start ? CarbonImmutable::parse($this->date.' '.$this->start) : null;
    }

    /** @return Collection<int, Member> */
    #[Computed]
    public function participants(): Collection
    {
        $members = Member::with(['user', 'memberType'])->whereKey($this->memberIds)->get()->keyBy('id');

        return collect($this->memberIds)->map(fn ($id) => $members->get($id))->filter()->values();
    }

    /** Trainer ที่ว่างครบทุกชั่วโมงของช่วงที่เลือก */
    #[Computed]
    public function trainers(): Collection
    {
        if (! $this->startAt) {
            return collect();
        }

        return $this->availability()->availableTrainers($this->branch, $this->startAt, $this->hours);
    }

    #[Computed]
    public function mayGoWithoutTrainer(): bool
    {
        return $this->participants->isNotEmpty()
            && app(ReservationService::class)->mayGoWithoutTrainer($this->participants, $this->guests(), $this->branch);
    }

    /**
     * สิ่งที่ยังต้องเลือกก่อนกดจองได้ แสดงในแถบล่างแทนการปิดปุ่มเงียบ ๆ
     * ชื่อ/เบอร์ผู้ติดตามไม่อยู่ในนี้ ตรวจตอนกดแล้วขึ้นข้อความใต้ช่อง
     *
     * @return array<int, string>
     */
    public function missingSteps(): array
    {
        return array_values(array_filter([
            ! $this->priced ? 'สาขายังไม่ได้ตั้งราคา' : null,
            ! $this->start ? 'เลือกเวลาเริ่ม' : null,
            count($this->memberIds) === 0 ? 'เพิ่มผู้เข้าร่วม' : null,
            count($this->memberIds) > 0 && ! $this->payerId ? 'เลือกผู้ชำระเงิน' : null,
            $this->isTrainee() && $this->start && ! $this->trainerId && ! $this->noTrainer
                // ไม่มีใครว่างเลยต้องบอกตรง ๆ ไม่งั้นคนจองจะนึกว่าระบบค้าง ถ้าเข้าใช้เองได้ให้ชี้ทางนั้นแทน
                ? match (true) {
                    $this->mayGoWithoutTrainer && $this->trainers->isEmpty() => 'ไม่มี Trainer ว่างเวลานี้ เลือก "เข้าใช้เอง ไม่มี Trainer" ได้',
                    $this->mayGoWithoutTrainer => 'เลือก Trainer หรือเข้าใช้เอง',
                    $this->trainers->isEmpty() => 'ไม่มี Trainer ว่างเวลานี้ ลองเลือกเวลาอื่น',
                    default => 'เลือก Trainer',
                }
                : null,
        ]));
    }

    /** ผู้ติดตาม = คนที่มาทั้งหมด − สมาชิกที่เพิ่มไว้ */
    public function guests(): int
    {
        return max(0, $this->people - count($this->memberIds));
    }

    /** เลือกจำนวนคนที่มา ไม่น้อยกว่าสมาชิกที่เพิ่มไว้ และไม่เกินจำนวนสูงสุดของสาขา */
    public function setPeople(int $people): void
    {
        $this->people = max(max(1, count($this->memberIds)), min($people, max(1, (int) $this->branch->max_trainees)));
        $this->afterGroupChanged();
    }

    /** ลูกทีมของ Trainer ที่ยังไม่อยู่ในกลุ่ม แตะเพิ่มได้เลยไม่ต้องพิมพ์รหัส */
    #[Computed]
    public function teamShortcuts(): Collection
    {
        if ($this->isTrainee()) {
            return collect();
        }

        return auth()->user()->trainer->teamMembers()->with('user')->get()
            ->reject(fn (Member $m) => in_array($m->id, $this->memberIds, true) || ! $m->canJoinReservations())
            ->values();
    }

    /** กลุ่มลูกทีมที่ Trainer สร้างไว้ แตะครั้งเดียวเพิ่มทั้งกลุ่ม */
    #[Computed]
    public function groups(): Collection
    {
        if ($this->isTrainee()) {
            return collect();
        }

        return auth()->user()->trainer->memberGroups()->active()->with('members')->orderBy('name')->get()
            ->filter(fn ($g) => $g->members->isNotEmpty())
            ->values();
    }

    /** ราคาตามจำนวนคนที่เลือกอยู่ และว่าไปกับ Trainer หรือไม่ */
    #[Computed]
    public function quote(): \App\Support\PriceQuote
    {
        $withTrainer = $this->isTrainee() ? ! $this->noTrainer : true;
        $month = $this->startAt ?? CarbonImmutable::parse($this->date);
        $free = app(ReservationService::class)->freeHoursFor($this->participants, $month, $this->hours);
        $quote = $this->branch->priceTable()->quote(max(1, $this->people, count($this->memberIds)), $withTrainer, $this->hours, $free);

        if ($this->couponApplied) {
            $payer = $this->participants->firstWhere('id', $this->payerId) ?? $this->participants->first();
            $coupon = Coupon::findByCode($this->couponApplied);

            try {
                if (! $coupon || ! $payer) {
                    throw new ReservationException('ไม่พบโค้ดส่วนลดนี้', 'coupon_unknown');
                }

                $quote = $coupon->apply($quote, $this->branch, $payer);
                $this->couponError = null;
            } catch (ReservationException $e) {
                // เงื่อนไขเปลี่ยน (เช่นเปลี่ยนจำนวนคน) จนโค้ดใช้ไม่ได้แล้ว บอกและถอดออก
                $this->couponError = $e->getMessage();
                $this->couponApplied = null;
            }
        }

        return $quote;
    }

    #[Computed]
    public function priced(): bool
    {
        return $this->branch->priceTable()->isSet();
    }

    // --- การเลือก ---

    public function selectDay(string $date): void
    {
        $this->date = $date;
        $this->resetTime();
    }

    public function setHours(int $hours): void
    {
        $this->hours = max(1, min($hours, (int) $this->branch->max_booking_hours));
        $this->resetTime();
    }

    public function pickStart(string $time): void
    {
        $this->start = $time;
        $this->error = null;

        if ($this->isTrainee()) {
            $this->trainerId = null;
        }

        unset($this->trainers);
    }

    public function chooseTrainer(?int $id): void
    {
        // ไม่มีสิทธิ์ก็เลือกเข้าใช้เองไม่ได้ ต่อให้ส่งค่ามาเองจากหน้าเว็บ
        if ($id === null && ! $this->mayGoWithoutTrainer) {
            return;
        }

        $this->trainerId = $id;
        $this->noTrainer = $id === null;
        $this->wantsTrainer = $id !== null;
        unset($this->quote);
    }

    /** กลับมาเลือก Trainer หลังจากเคยเลือกเข้าใช้เอง */
    public function chooseWithTrainer(): void
    {
        $this->noTrainer = false;
        $this->wantsTrainer = true;
        unset($this->quote);
    }

    public function addMember(MemberLookup $lookup): void
    {
        $this->lookupError = null;
        $max = (int) $this->branch->max_trainees;

        if (count($this->memberIds) >= $max) {
            $this->lookupError = "กลุ่มเต็มแล้ว ({$max} คน)";

            return;
        }

        $member = $lookup->find($this->branch, $this->lookup);

        if (! $member) {
            $this->lookupError = 'ไม่พบสมาชิกที่ใช้รหัสหรือเบอร์นี้ หรือยังเพิ่มในการจองไม่ได้';

            return;
        }

        $this->pushMember($member);
        $this->lookup = '';
    }

    public function addFromTeam(int $memberId): void
    {
        $member = $this->teamShortcuts->firstWhere('id', $memberId);

        if ($member && count($this->memberIds) < (int) $this->branch->max_trainees) {
            $this->pushMember($member);
        }
    }

    /**
     * เพิ่มทุกคนในกลุ่มที่ยังไม่อยู่ในการจอง ข้ามคนที่ยังเพิ่มไม่ได้
     * ถ้าเกินจำนวนต่อการจอง เพิ่มเท่าที่ใส่ได้แล้วบอกว่าเหลือกี่คน
     */
    public function addGroup(int $groupId): void
    {
        $this->lookupError = null;
        $group = $this->groups->firstWhere('id', $groupId);

        if (! $group) {
            return;
        }

        $max = (int) $this->branch->max_trainees;
        $candidates = $group->members
            ->reject(fn (Member $m) => in_array($m->id, $this->memberIds, true))
            ->filter(fn (Member $m) => $m->branch_id === $this->branch->id && $m->canJoinReservations())
            ->values();

        $room = $max - count($this->memberIds);
        $candidates->take(max(0, $room))->each(fn (Member $m) => $this->pushMember($m));

        if ($candidates->count() > $room) {
            $this->lookupError = 'เพิ่มได้ '.max(0, $room).' คน กลุ่มนี้มีคนเกินจำนวนต่อการจอง ('.$max.' คน)';
        }
    }

    public function removeMember(int $memberId): void
    {
        // Trainee เอาตัวเองออกจากกลุ่มไม่ได้ ผู้จองต้องอยู่ในการจองเสมอ
        if ($this->isTrainee() && $memberId === auth()->user()->member->id) {
            return;
        }

        $this->memberIds = array_values(array_diff($this->memberIds, [$memberId]));

        // เอาคนออก = มาน้อยลงหนึ่งคน (จำนวนผู้ติดตามคงเดิม)
        $this->people = max(1, count($this->memberIds), $this->people - 1);

        if ($this->payerId === $memberId) {
            $this->payerId = $this->memberIds[0] ?? null;
        }

        $this->afterGroupChanged();
    }

    public function choosePayer(int $memberId): void
    {
        if (in_array($memberId, $this->memberIds, true)) {
            $this->payerId = $memberId;
        }
    }

    public function applyCoupon(): void
    {
        $this->couponError = null;
        $code = Coupon::normalize($this->couponCode);

        if ($code === '') {
            return;
        }

        $this->couponApplied = $code;
        unset($this->quote);

        // quote ตรวจเงื่อนไขให้ ถ้าไม่ผ่านจะถอดโค้ดและใส่ข้อความใน couponError
        $this->quote;

        if ($this->couponApplied) {
            $this->couponCode = '';
        }
    }

    public function removeCoupon(): void
    {
        $this->couponApplied = null;
        $this->couponError = null;
        unset($this->quote);
    }

    // --- ยืนยัน ---

    public function submit(ReservationService $reservations): void
    {
        $this->error = null;

        if (! $this->startAt) {
            $this->error = 'เลือกเวลาเริ่มก่อน';

            return;
        }

        if (! $this->payerId) {
            $this->error = 'เลือกผู้ชำระเงินก่อน';

            return;
        }

        $this->syncGuestRows();

        if ($this->guests() > 0) {
            $this->validate([
                'guestRows.*.name' => ['required', 'string', 'max:60'],
                'guestRows.*.phone' => ['required', 'string', new \App\Rules\ThaiPhone],
            ], [
                'guestRows.*.name.required' => 'กรอกชื่อเล่นของผู้ติดตาม',
                'guestRows.*.phone.required' => 'กรอกเบอร์ของผู้ติดตาม',
            ]);
        }

        $trainer = $this->trainerId ? Trainer::find($this->trainerId) : null;

        try {
            $reservation = $reservations->create(
                $this->branch,
                $this->startAt,
                $this->hours,
                $this->memberIds,
                $this->payerId,
                $trainer,
                auth()->user(),
                $this->isTrainee() ? Reservation::VIA_TRAINEE : Reservation::VIA_TRAINER,
                $this->couponApplied,
                $this->guestRows,
            );
        } catch (ReservationException $e) {
            $this->error = $e->getMessage();
            unset($this->startTimes, $this->trainers);

            return;
        }

        $this->redirectRoute('reservations.show', $reservation->reference, navigate: true);
    }

    protected function pushMember(Member $member): void
    {
        if (! in_array($member->id, $this->memberIds, true)) {
            $this->memberIds[] = $member->id;
        }

        // เพิ่มสมาชิกเกินจำนวนที่เลือกไว้ = มาเพิ่มอีกคน ถ้ายังมีผู้ติดตามอยู่ สมาชิกคนนี้แทนที่ผู้ติดตามหนึ่งคน
        $this->people = max($this->people, count($this->memberIds));

        $this->payerId ??= $member->id;
        $this->afterGroupChanged();
    }

    /** ให้จำนวนแถวผู้ติดตามเท่ากับจำนวนผู้ติดตาม เก็บค่าที่กรอกไว้แล้ว ตัดแถวท้ายเมื่อลดคน */
    protected function syncGuestRows(): void
    {
        $n = $this->guests();
        $rows = array_slice(array_values($this->guestRows), 0, $n);

        while (count($rows) < $n) {
            $rows[] = ['name' => '', 'phone' => ''];
        }

        $this->guestRows = $rows;
    }

    protected function afterGroupChanged(): void
    {
        $this->syncGuestRows();

        unset($this->participants, $this->mayGoWithoutTrainer, $this->teamShortcuts, $this->groups, $this->quote);

        // กลุ่มเปลี่ยนแล้วไม่มีสิทธิ์ไปแบบไม่มี Trainer แล้ว ต้องกลับมาเลือก Trainer
        if ($this->noTrainer && ! $this->mayGoWithoutTrainer) {
            $this->noTrainer = false;
        }

        // กลับมามีสิทธิ์เข้าใช้เอง (เช่นเอาผู้ติดตามออก) และผู้จองยังไม่ได้ขอ Trainer: กลับไปที่ค่าตั้งต้น
        if (! $this->noTrainer && ! $this->wantsTrainer && ! $this->trainerId && $this->isTrainee() && $this->mayGoWithoutTrainer) {
            $this->noTrainer = true;
        }
    }

    protected function resetTime(): void
    {
        $this->start = null;
        $this->error = null;

        // เปลี่ยนวันหรือชั่วโมงแล้ว Trainer ที่เลือกไว้อาจไม่ว่าง ต้องเลือกใหม่
        // แต่การเลือกเข้าใช้เองไม่ขึ้นกับเวลา จึงคงไว้
        if ($this->isTrainee()) {
            $this->trainerId = null;
        }

        unset($this->startTimes, $this->trainers, $this->startAt, $this->quote);
    }

    /** ใช้เส้นทางที่เปิดก่อน ถ้าไม่มี (เช่นถูกฝังในหน้าอื่น) ดูจากโปรไฟล์ที่ผู้ใช้มี */
    public static function modeFor(\App\Models\User $user): string
    {
        $mode = match (true) {
            request()->routeIs('trainer.*') => 'trainer',
            request()->routeIs('member.*') => 'trainee',
            default => $user->member ? 'trainee' : 'trainer',
        };

        abort_if($mode === 'trainer' ? $user->trainer === null : $user->member === null, 403);

        return $mode;
    }

    protected function availability(): Availability
    {
        return $this->availabilityService ??= app(Availability::class);
    }

    public function render()
    {
        return view('livewire.reservations.booking-wizard')->layout('layouts.app');
    }
}
