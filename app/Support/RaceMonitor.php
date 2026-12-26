<?php

namespace App\Support;

use App\Enums\PaymentStatus;
use App\Enums\RaceEntryStatus;
use App\Models\Payment;
use App\Models\Race;
use App\Models\RaceCategory;
use App\Models\RaceEntry;
use App\Models\RacePayment;
use App\Services\Payments\Omise\PaymentMethods;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * ตัวเลขของแดชบอร์ดงานแข่ง (/race/{slug}/monitor) จากใบสมัคร การชำระ และการเช็กอินจริง
 *
 * โหลดใบสมัครทั้งงานครั้งเดียว (งานละไม่กี่ร้อยใบ) แล้วนับในหน่วยความจำ
 * ใช้นิยามเดียวกับส่วนอื่นของระบบ:
 * - ถือที่ = ยืนยันแล้ว หรือรอชำระที่ยังไม่หมดเวลา (RaceCategory::holdingQuery)
 * - เงินเข้า = ชำระสำเร็จหักยอดที่คืนแล้ว (RaceResource::revenue)
 */
final class RaceMonitor
{
    public const PHASE_REGISTRATION = 'registration';

    public const PHASE_RACE_DAY = 'race_day';

    public const PHASE_AFTER = 'after';

    /** แนวโน้มคิดจากยอดยืนยันกี่วันล่าสุด */
    public const PACE_DAYS = 7;

    /** รอชำระที่จะหมดเวลาภายในกี่นาทีถึงขึ้นเตือน */
    public const EXPIRING_MINUTES = 10;

    /** เหลือกี่วันถึงวันแข่งจึงเริ่มเตือนใบสมัครที่ยังไม่มี BIB */
    public const BIB_WARNING_DAYS = 7;

    public readonly CarbonImmutable $now;

    /** @var Collection<int, RaceEntry> */
    protected Collection $entries;

    /** @var Collection<int, RaceCategory> */
    protected Collection $categories;

    protected ?Collection $confirmed = null;

    protected ?Collection $holding = null;

    public function __construct(public readonly Race $race, ?CarbonInterface $now = null)
    {
        $this->now = CarbonImmutable::instance($now ?? now());
        $this->entries = $race->entries()->with(['category', 'athletes', 'payments'])->get();
        $this->categories = $race->categories()->reorder()->orderBy('sort_order')->orderBy('id')->get();
    }

    public function phase(): string
    {
        $start = $this->race->event_starts_at;

        return match (true) {
            $start === null => self::PHASE_REGISTRATION,
            $start->toDateString() === $this->now->toDateString() => self::PHASE_RACE_DAY,
            $start->lt($this->now->startOfDay()) => self::PHASE_AFTER,
            default => self::PHASE_REGISTRATION,
        };
    }

    /** @return Collection<int, RaceEntry> */
    public function confirmed(): Collection
    {
        return $this->confirmed ??= $this->entries
            ->filter(fn (RaceEntry $e) => $e->status === RaceEntryStatus::Confirmed)
            ->values();
    }

    /** รอชำระที่ยังไม่หมดเวลา จึงยังถือที่อยู่ */
    public function holding(): Collection
    {
        return $this->holding ??= $this->entries
            ->filter(fn (RaceEntry $e) => $e->status === RaceEntryStatus::PendingPayment && $e->hold_expires_at?->gt($this->now))
            ->values();
    }

    /** ที่รับรวมของงาน ถ้าไม่ได้ตั้งไว้ใช้ผลรวมของประเภท (ทุกประเภทต้องจำกัดจำนวน) null = ไม่จำกัด */
    public function capacity(): ?int
    {
        if ($this->race->capacity !== null) {
            return (int) $this->race->capacity;
        }

        $active = $this->categories->where('is_active', true);

        return $active->isNotEmpty() && $active->every(fn (RaceCategory $c) => $c->capacity !== null)
            ? (int) $active->sum('capacity')
            : null;
    }

    /** @return array{capacity: ?int, confirmed: int, holding: int, open: ?int} */
    public function places(): array
    {
        $capacity = $this->capacity();
        $confirmed = $this->confirmed()->count();
        $holding = $this->holding()->count();

        return [
            'capacity' => $capacity,
            'confirmed' => $confirmed,
            'holding' => $holding,
            'open' => $capacity === null ? null : max(0, $capacity - $confirmed - $holding),
        ];
    }

    /**
     * ช่องของกริดสตาร์ท หนึ่งช่องต่อหนึ่งที่
     * ช่วงรับสมัคร: ยืนยันแล้ว (ตามลำดับที่ยืนยัน) ต่อด้วยรอชำระ แล้วที่ว่างจนครบจำนวนรับ
     * วันแข่งและหลังจากนั้น: หนึ่งช่องต่อใบที่ยืนยันแล้ว เรียงตาม BIB เช็กอินแล้วหรือยัง
     *
     * @return list<array{state: string, shape: string, title: ?string}>
     */
    public function grid(): array
    {
        if ($this->phase() !== self::PHASE_REGISTRATION) {
            return $this->confirmed()
                ->sort(fn (RaceEntry $a, RaceEntry $b) => [$a->bib === null, (int) $a->bib, $a->bib, $a->id] <=> [$b->bib === null, (int) $b->bib, $b->bib, $b->id])
                ->map(fn (RaceEntry $e) => $this->cell($e, $e->checked_in_at ? 'checked' : 'waiting'))
                ->values()
                ->all();
        }

        $cells = $this->confirmed()
            ->sort(fn (RaceEntry $a, RaceEntry $b) => [$a->confirmed_at?->getTimestamp() ?? 0, $a->id] <=> [$b->confirmed_at?->getTimestamp() ?? 0, $b->id])
            ->map(fn (RaceEntry $e) => $this->cell($e, 'confirmed'))
            ->concat($this->holding()->sortBy('id')->map(fn (RaceEntry $e) => $this->cell($e, 'holding')))
            ->values();

        $open = max(0, ($this->capacity() ?? 0) - $cells->count());

        return $cells->concat(array_fill(0, $open, ['state' => 'open', 'shape' => 'solo', 'title' => null]))->all();
    }

    protected function cell(RaceEntry $e, string $state): array
    {
        $c = $e->category;

        return [
            'state' => $state,
            'shape' => $c?->requiresGuardian() ? 'youth' : ($c?->isTeam() ? 'team' : 'solo'),
            'title' => ($e->bib ? 'BIB '.$e->bibLabel().' · ' : '').$e->displayName().' · '.$c?->name,
        ];
    }

    /** จำนวนวันจากวันนี้ถึงวันนั้น (ติดลบ = ผ่านมาแล้ว) */
    public function daysUntil(?CarbonInterface $date): ?int
    {
        return $date ? (int) round($this->now->startOfDay()->diffInDays(CarbonImmutable::instance($date)->startOfDay(), false)) : null;
    }

    /**
     * ความเร็วการสมัครจากยอดยืนยัน PACE_DAYS วันล่าสุด (เปิดรับยังไม่ถึงก็ใช้เท่าที่เปิด)
     * และคาดการณ์ว่าเต็มเมื่อไร หรือถึงวันปิดรับจะได้ราวกี่ที่
     *
     * @return array{per_day: float, days: int, fill_date: ?CarbonImmutable, at_close: ?int, fills_before_close: ?bool}
     */
    public function pace(): array
    {
        $opens = $this->race->registration_opens_at;
        $days = $opens ? (int) max(1, min(self::PACE_DAYS, ceil($opens->diffInMinutes($this->now) / 1440))) : self::PACE_DAYS;
        $since = $this->now->subDays($days);
        $perDay = $this->confirmed()->filter(fn (RaceEntry $e) => $e->confirmed_at?->gte($since))->count() / $days;

        $places = $this->places();
        $close = $this->race->registration_closes_at;
        $fillDate = $perDay > 0 && $places['open'] ? $this->now->addDays((int) ceil($places['open'] / $perDay)) : null;
        $atClose = null;

        if ($close?->gt($this->now)) {
            $projected = (int) round($places['confirmed'] + $places['holding'] + $perDay * $this->now->diffInMinutes($close) / 1440);
            $atClose = $places['capacity'] === null ? $projected : min($places['capacity'], $projected);
        }

        return [
            'per_day' => round($perDay, 1),
            'days' => $days,
            'fill_date' => $fillDate,
            'at_close' => $atClose,
            'fills_before_close' => $fillDate && $close ? $fillDate->lte($close) : null,
        ];
    }

    /**
     * ยอดยืนยันสะสมรายวัน ตั้งแต่วันเปิดรับ (หรือใบแรก ถ้าก่อนหน้านั้น) ถึงวันนี้หรือวันปิดรับ
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable, domain_end: CarbonImmutable, days: list<array{date: CarbonImmutable, added: int, total: int}>}
     */
    public function signups(): array
    {
        $byDay = $this->confirmed()
            ->filter(fn (RaceEntry $e) => $e->confirmed_at !== null)
            ->countBy(fn (RaceEntry $e) => $e->confirmed_at->toDateString());

        $today = $this->now->startOfDay();
        $first = $byDay->keys()->sort()->first();
        $start = $this->race->registration_opens_at ? CarbonImmutable::instance($this->race->registration_opens_at)->startOfDay() : $today;
        $start = $first && $first < $start->toDateString() ? CarbonImmutable::parse($first) : $start;
        $close = $this->race->registration_closes_at ? CarbonImmutable::instance($this->race->registration_closes_at)->startOfDay() : null;
        $end = $close && $close->lt($today) ? $close : $today;
        $end = $end->lt($start) ? $start : $end;

        $days = [];
        $total = 0;

        for ($d = $start; $d->lte($end); $d = $d->addDay()) {
            $added = (int) $byDay->get($d->toDateString(), 0);
            $total += $added;
            $days[] = ['date' => $d, 'added' => $added, 'total' => $total];
        }

        return [
            'start' => $start,
            'end' => $end,
            'domain_end' => $close && $close->gt($end) ? $close : $end,
            'days' => $days,
        ];
    }

    /**
     * กราฟยอดสะสม คิดพิกัดไว้ในกรอบ 1000 × 300 (SVG ยืดเต็มกล่อง เส้นไม่ยืดตาม)
     * ป้ายแกนและจุดวางเป็น HTML ด้วยเปอร์เซ็นต์ ตัวหนังสือจึงไม่บิดเมื่อจอแคบ
     */
    public function chart(): array
    {
        $s = $this->signups();
        $span = max(1, (int) round($s['start']->diffInDays($s['domain_end'])));
        $capacity = $this->capacity();
        $pace = $this->pace();
        $open = $this->race->isOpen();
        $peak = max($capacity ?? 0, collect($s['days'])->max('total') ?? 0, $open ? ($pace['at_close'] ?? 0) : 0, 10);
        $step = self::niceStep($peak / 3);
        $top = (int) (ceil($peak / $step) * $step);

        $x = fn (CarbonInterface $d) => round($s['start']->diffInDays(CarbonImmutable::instance($d)->startOfDay()) / $span * 1000, 2);
        $y = fn (float $v) => round(300 - $v / $top * 300, 2);

        $points = collect($s['days'])->map(fn (array $d) => [
            'x' => $x($d['date']),
            'y' => $y($d['total']),
            'date' => $d['date']->day.' '.ThaiDate::SHORT[$d['date']->month - 1],
            'total' => $d['total'],
            'added' => $d['added'],
        ]);

        $line = $points->map(fn ($p, $i) => ($i ? 'L' : 'M').$p['x'].' '.$p['y'])->implode(' ');
        $last = $points->last();
        $close = $this->race->registration_closes_at;

        // เส้นประคาดการณ์: ถ้าเต็มก่อนปิดรับ หยุดที่วันที่คาดว่าเต็ม ไม่งั้นลากถึงวันปิดรับ
        $projection = null;

        if ($open && $last && $close && $pace['per_day'] > 0 && $pace['at_close'] !== null) {
            $fills = $pace['fills_before_close'] && $capacity;
            $endX = $fills ? $x($pace['fill_date']) : $x($close);
            $endY = $fills ? $y($capacity) : $y($pace['at_close']);
            $projection = [
                'x1' => $last['x'], 'y1' => $last['y'], 'x2' => $endX, 'y2' => $endY,
                'left' => $endX / 10, 'top' => $endY / 3,
                'label' => $fills
                    ? 'เต็มราว '.$pace['fill_date']->day.' '.ThaiDate::SHORT[$pace['fill_date']->month - 1]
                    : 'ราว '.number_format($pace['at_close']).' ที่',
            ];
        }

        $tickCount = min(5, $span + 1);
        $xTicks = collect(range(0, $tickCount - 1))
            ->map(fn ($i) => $s['start']->addDays((int) round($span * $i / max(1, $tickCount - 1))))
            ->unique(fn ($d) => $d->toDateString())
            ->map(fn ($d) => ['left' => $x($d) / 10, 'label' => $d->day.' '.ThaiDate::SHORT[$d->month - 1]])
            ->values();

        return [
            'points' => $points->values()->all(),
            'line' => $line,
            'area' => $last ? $line.' L'.$last['x'].' 300 L'.$points->first()['x'].' 300 Z' : '',
            'last' => $last,
            'top' => $top,
            'y_ticks' => collect(range(0, $top, $step))->map(fn ($v) => ['value' => $v, 'top' => $y($v) / 3])->all(),
            'x_ticks' => $xTicks->all(),
            'capacity' => $capacity ? ['value' => $capacity, 'top' => $y($capacity) / 3] : null,
            'close' => $close ? ['left' => $x($close) / 10, 'label' => $close->day.' '.ThaiDate::SHORT[$close->month - 1]] : null,
            'projection' => $projection,
        ];
    }

    /** ระยะห่างของเส้นแกนที่อ่านง่าย 1 2 2.5 5 คูณสิบยกกำลัง */
    public static function niceStep(float $raw): int
    {
        $raw = max(1, $raw);
        $magnitude = 10 ** floor(log10($raw));

        foreach ([1, 2, 2.5, 5, 10] as $m) {
            if ($m * $magnitude >= $raw) {
                return (int) max(1, round($m * $magnitude));
            }
        }

        return (int) (10 * $magnitude);
    }

    /**
     * @return array{collected: float, awaiting: float, awaiting_count: int, discounts: float, free: int, average: ?float, review: float, review_count: int, methods: list<array{label: string, amount: float, count: int}>}
     */
    public function money(): array
    {
        $paid = $this->entries->flatMap->payments->filter(fn (RacePayment $p) => $p->status === PaymentStatus::Succeeded);
        $net = fn (Collection $ps) => (float) $ps->sum(fn (RacePayment $p) => (float) $p->amount - (float) $p->refunded_amount);
        $review = $this->reviewPayments();
        $paidEntries = $this->confirmed()->filter(fn (RaceEntry $e) => (float) $e->amount > 0)->count();
        $collected = $net($paid);

        return [
            'collected' => $collected,
            'awaiting' => (float) $this->holding()->sum(fn (RaceEntry $e) => (float) $e->amount),
            'awaiting_count' => $this->holding()->filter(fn (RaceEntry $e) => (float) $e->amount > 0)->count(),
            'discounts' => (float) $this->confirmed()->sum(fn (RaceEntry $e) => (float) $e->discount_amount),
            'free' => $this->confirmed()->filter(fn (RaceEntry $e) => (float) $e->amount <= 0)->count(),
            'average' => $paidEntries ? $collected / $paidEntries : null,
            'review' => $net($review),
            'review_count' => $review->count(),
            'methods' => $paid
                ->groupBy(fn (RacePayment $p) => $p->provider === Payment::PROVIDER_MANUAL ? 'บันทึกโดยทีมงาน' : PaymentMethods::label((string) $p->method))
                ->map(fn (Collection $g, string $label) => ['label' => $label, 'amount' => $net($g), 'count' => $g->count()])
                ->sortByDesc('amount')
                ->values()
                ->all(),
        ];
    }

    /** เงินเข้าแล้วแต่ยืนยันใบสมัครให้ไม่ได้ (เช่นจ่ายหลังเต็ม) และยังไม่ได้คืน (คืนครั้งเดียวต่อรายการ จะคืนเต็มหรือหักค่าธรรมเนียมก็ถือว่าจบ) */
    protected function reviewPayments(): Collection
    {
        return $this->entries->flatMap->payments->filter(fn (RacePayment $p) => $p->status === PaymentStatus::Succeeded
            && $p->needs_review
            && ! $p->isRefunded());
    }

    /** @return Collection<int, array{category: RaceCategory, confirmed: int, holding: int, athletes: int, revenue: float}> */
    public function categories(): Collection
    {
        return $this->categories
            ->map(function (RaceCategory $c) {
                $confirmed = $this->confirmed()->where('race_category_id', $c->id);

                return [
                    'category' => $c,
                    'confirmed' => $confirmed->count(),
                    'holding' => $this->holding()->where('race_category_id', $c->id)->count(),
                    'athletes' => $confirmed->count() * $c->team_size,
                    'revenue' => (float) $confirmed->sum(fn (RaceEntry $e) => (float) $e->amount),
                ];
            })
            ->filter(fn (array $row) => $row['category']->is_active || $row['confirmed'] + $row['holding'] > 0)
            ->values();
    }

    /**
     * ที่ของแต่ละรุ่น (ผู้ใหญ่เดี่ยว ผู้ใหญ่คู่ เด็ก) ตามจำนวนรับต่อรุ่นของงาน ทีมนับหนึ่ง
     *
     * @return list<array{key: string, label: string, capacity: ?int, confirmed: int, holding: int, unit: string}>
     */
    public function divisions(): array
    {
        $order = ['adult-1' => 0, 'adult-2' => 1, 'youth' => 9];

        return $this->categories
            ->groupBy(fn (RaceCategory $c) => $c->division())
            ->map(function (Collection $categories, string $key) {
                $ids = $categories->pluck('id');

                return [
                    'key' => $key,
                    'label' => Race::divisionLabel($key),
                    'capacity' => $this->race->divisionCapacity($key),
                    'confirmed' => $this->confirmed()->whereIn('race_category_id', $ids)->count(),
                    'holding' => $this->holding()->whereIn('race_category_id', $ids)->count(),
                    'unit' => $categories->every(fn (RaceCategory $c) => $c->isTeam()) ? 'ทีม' : 'ที่',
                ];
            })
            ->sortBy(fn (array $row) => $order[$row['key']] ?? 5)
            ->values()
            ->all();
    }

    /**
     * ผู้แข่งในใบที่ยืนยันแล้ว: เพศ กลุ่มอายุ (นับเป็นใบ ทีมนับหนึ่งตามที่ใช้จัดอันดับ) เด็ก และไซซ์เสื้อ
     *
     * @return array{people: int, male: int, female: int, age_groups: list<array{label: string, count: int}>, youth: int, shirts: ?list<array{size: string, count: int}>}
     */
    public function athletes(): array
    {
        $people = $this->confirmed()->flatMap->athletes;
        $groups = $this->confirmed()->countBy(fn (RaceEntry $e) => (string) $e->age_group);

        return [
            'people' => $people->count(),
            'male' => $people->where('gender', 'male')->count(),
            'female' => $people->where('gender', 'female')->count(),
            'age_groups' => collect($this->race->ageGroupList())
                ->map(fn (array $g) => ['label' => $g['label'], 'count' => (int) $groups->get($g['label'], 0)])
                ->all(),
            'youth' => $this->confirmed()->filter(fn (RaceEntry $e) => $e->category?->requiresGuardian())->count(),
            'shirts' => $this->race->givesShirt()
                ? collect($this->race->shirtSizeList())
                    ->map(fn (string $size) => ['size' => $size, 'count' => $people->where('shirt_size', $size)->count()])
                    ->all()
                : null,
        ];
    }

    /** @return array{confirmed: int, checked_in: int, bibs: int} */
    public function checkIn(): array
    {
        return [
            'confirmed' => $this->confirmed()->count(),
            'checked_in' => $this->confirmed()->whereNotNull('checked_in_at')->count(),
            'bibs' => $this->confirmed()->filter(fn (RaceEntry $e) => filled($e->bib))->count(),
        ];
    }

    /**
     * งานที่ทีมงานต้องทำตอนนี้ เรียงจากเร่งที่สุด
     *
     * @return list<array{tone: string, icon: string, count: int, title: string, detail: string}>
     */
    public function actions(): array
    {
        $actions = [];
        $review = $this->reviewPayments();

        if ($review->isNotEmpty()) {
            $actions[] = [
                'tone' => 'critical', 'icon' => 'lucide-circle-alert', 'count' => $review->count(),
                'title' => 'เงินเข้าแต่ยืนยันใบสมัครไม่ได้',
                'detail' => 'รวม ฿'.number_format($this->money()['review']).' เปิดใบสมัครเพื่อยืนยันเองหรือคืนเงิน',
            ];
        }

        $waiting = $this->confirmed()->filter(fn (RaceEntry $e) => $e->unconfirmedAthletes()->isNotEmpty());

        if ($waiting->isNotEmpty()) {
            $people = $waiting->sum(fn (RaceEntry $e) => $e->unconfirmedAthletes()->count());
            $actions[] = [
                'tone' => 'warning', 'icon' => 'lucide-user-round-x', 'count' => $people,
                'title' => 'ผู้แข่งยังไม่ยืนยันข้อมูลของตัวเอง',
                'detail' => 'อยู่ใน '.$waiting->count().' ใบที่ชำระแล้ว ส่งลิงก์ยืนยันซ้ำได้จากหน้าใบสมัคร',
            ];
        }

        $daysToRace = $this->daysUntil($this->race->event_starts_at);
        $noBib = $this->confirmed()->filter(fn (RaceEntry $e) => blank($e->bib))->count();

        if ($noBib > 0 && $daysToRace !== null && $daysToRace >= 0 && $daysToRace <= self::BIB_WARNING_DAYS) {
            $actions[] = [
                'tone' => 'warning', 'icon' => 'lucide-ticket', 'count' => $noBib,
                'title' => 'ใบสมัครที่ยังไม่มี BIB',
                'detail' => $daysToRace === 0 ? 'วันแข่งวันนี้ ออก BIB ก่อนเช็กอิน' : 'อีก '.$daysToRace.' วันถึงวันแข่ง',
            ];
        }

        if ($this->phase() === self::PHASE_RACE_DAY) {
            $left = $this->checkIn()['confirmed'] - $this->checkIn()['checked_in'];

            if ($left > 0) {
                $actions[] = [
                    'tone' => 'info', 'icon' => 'lucide-scan-line', 'count' => $left,
                    'title' => 'ยังไม่เช็กอิน', 'detail' => 'ใบที่ชำระแล้วแต่ยังไม่มารายงานตัว',
                ];
            }
        }

        $expiring = $this->holding()->filter(fn (RaceEntry $e) => $e->hold_expires_at->lte($this->now->addMinutes(self::EXPIRING_MINUTES)))->count();

        if ($expiring > 0) {
            $actions[] = [
                'tone' => 'info', 'icon' => 'lucide-hourglass', 'count' => $expiring,
                'title' => 'รอชำระใกล้หมดเวลา',
                'detail' => 'หมดเวลาภายใน '.self::EXPIRING_MINUTES.' นาที ถ้าไม่ชำระ ที่จะกลับมาว่างเอง',
            ];
        }

        return $actions;
    }

    /**
     * ความเคลื่อนไหวล่าสุดของใบสมัคร
     *
     * @return Collection<int, array{entry: RaceEntry, at: ?CarbonInterface, what: string, tone: string}>
     */
    public function recent(int $limit = 8): Collection
    {
        return $this->entries
            ->map(function (RaceEntry $e) {
                [$at, $what, $tone] = match (true) {
                    $e->checked_in_at !== null => [$e->checked_in_at, 'เช็กอินแล้ว', 'confirmed'],
                    $e->status === RaceEntryStatus::Confirmed => [$e->confirmed_at ?? $e->updated_at, 'ชำระแล้ว', 'confirmed'],
                    $e->status === RaceEntryStatus::PendingPayment && $e->hold_expires_at?->gt($this->now) => [$e->created_at, 'รอชำระ', 'holding'],
                    $e->status === RaceEntryStatus::Cancelled => [$e->cancelled_at ?? $e->updated_at, 'ยกเลิก', 'muted'],
                    default => [$e->hold_expires_at ?? $e->updated_at, 'หมดเวลาชำระ', 'muted'],
                };

                return ['entry' => $e, 'at' => $at, 'what' => $what, 'tone' => $tone];
            })
            ->sortByDesc(fn (array $r) => [$r['at']?->getTimestamp() ?? 0, $r['entry']->id])
            ->take($limit)
            ->values();
    }

    /** เวลาแบบสั้นในรายการ: วันนี้แสดงเวลา วันอื่นแสดงวันที่ */
    public function when(?CarbonInterface $at): string
    {
        if (! $at) {
            return '';
        }

        return $at->toDateString() === $this->now->toDateString()
            ? $at->format('H:i')
            : $at->day.' '.ThaiDate::SHORT[$at->month - 1].' '.$at->format('H:i');
    }
}
