<?php

namespace App\Models;

use App\Enums\RaceApplicationKind;
use App\Enums\RaceApplicationStatus;
use App\Enums\RaceEntryStatus;
use App\Enums\RaceStatus;
use App\Support\PublicMedia;
use App\Support\RaceDefaults;
use App\Support\ThaiDate;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * งานแข่งหนึ่งครั้ง เช่น Srisawan Hybrid Race ครั้งที่ 1
 *
 * งานครั้งถัดไปสร้างจากครั้งก่อนด้วย RaceEditions::next() ซึ่งคัดลอกประเภท ราคา กติกา และหน้าโปรโมตมาให้
 * เปิดรับสมัครได้เมื่อประกาศแล้วและอยู่ในช่วงวันรับสมัคร (ดู registrationState())
 */
class Race extends Model
{
    use SoftDeletes;

    public const STATE_DRAFT = 'draft';

    public const STATE_SOON = 'soon';

    public const STATE_OPEN = 'open';

    public const STATE_CLOSED = 'closed';

    public const STATE_FINISHED = 'finished';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => RaceStatus::class,
            'edition' => 'integer',
            'event_starts_at' => 'datetime',
            'event_ends_at' => 'datetime',
            'registration_opens_at' => 'datetime',
            'registration_closes_at' => 'datetime',
            'edit_deadline_at' => 'datetime',
            'hold_minutes' => 'integer',
            'consent_hold_hours' => 'integer',
            'consent_version' => 'integer',
            'capacity' => 'integer',
            'division_capacities' => 'array',
            'min_age' => 'integer',
            'age_groups' => 'array',
            'overall_prizes' => 'array',
            'name_change_limit' => 'integer',
            'show_faqs' => 'boolean',
            'show_map' => 'boolean',
            'registration_paused' => 'boolean',
            'results_final_at' => 'datetime',
            'timing_from_at' => 'datetime',
            'run_distance_m' => 'integer',
            'gives_shirt' => 'boolean',
            'rules_version' => 'integer',
            'shirt_sizes' => 'array',
            'gallery' => 'array',
            'highlights' => 'array',
            'schedule' => 'array',
            'sponsors' => 'array',
            'faqs' => 'array',
            'stations' => 'array',
            'photographer_settings' => 'array',
            'vendor_settings' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // แก้เนื้อหากติกาแล้วนับเป็นฉบับใหม่ ผู้สมัครเดิมยังถูกบันทึกว่ายอมรับฉบับก่อน
        static::updating(function (Race $race) {
            // แก้ข้อตกลงช่างภาพ/ร้านค้าแล้วนับเป็นฉบับใหม่ (ใบเดิมยังบันทึกว่ายอมรับฉบับก่อน)
            foreach (['photographer_settings', 'vendor_settings'] as $column) {
                if (! $race->isDirty($column)) {
                    continue;
                }

                $old = json_decode((string) $race->getRawOriginal($column), true) ?: [];
                $new = $race->{$column} ?? [];

                if (($old['terms'] ?? null) !== null && trim((string) ($old['terms'] ?? '')) !== trim((string) ($new['terms'] ?? ''))) {
                    $new['terms_version'] = (int) ($old['terms_version'] ?? 1) + 1;
                    $race->{$column} = $new;
                }
            }

            if ($race->isDirty('rules') && ! $race->isDirty('rules_version')) {
                $race->rules_version = (int) $race->getOriginal('rules_version') + 1;
            }

            // แก้ข้อความแบบยินยอม = ฉบับใหม่ แบบที่เซ็นไปแล้วเก็บข้อความฉบับเดิมไว้ทั้งฉบับ
            if ($race->isDirty(['consent_body', 'consent_statement', 'consent_guardian_body', 'consent_guardian_statement']) && ! $race->isDirty('consent_version')) {
                $race->consent_version = (int) $race->getOriginal('consent_version') + 1;
            }
        });

        // เปลี่ยนช่วงอายุ กติกาอายุทีม หรือวันแข่ง: จัดกลุ่มอายุของใบสมัครทุกใบใหม่
        static::updated(function (Race $race) {
            if ($race->wasChanged(['age_groups', 'team_age_rule', 'event_starts_at'])) {
                $race->refreshAgeGroups();
            }
        });
    }

    /**
     * กลุ่มอายุสำหรับจัดอันดับ เรียงจากน้อยไปมาก กลุ่มที่ไม่มีเพดานเขียนเป็น "50+"
     *
     * @return array<int, array{min: int, max: ?int, label: string}>
     */
    public function ageGroupList(): array
    {
        return collect($this->age_groups ?? [])
            ->filter(fn ($g) => is_numeric($g['min'] ?? null))
            ->map(fn ($g) => ['min' => (int) $g['min'], 'max' => is_numeric($g['max'] ?? null) ? (int) $g['max'] : null])
            ->sortBy('min')
            ->values()
            ->map(fn ($g) => $g + ['label' => $g['max'] === null ? $g['min'].'+' : $g['min'].'–'.$g['max']])
            ->all();
    }

    /** ตรวจช่วงอายุที่กรอกในหลังบ้าน: "ถึง" ต้องไม่น้อยกว่า "ตั้งแต่" ห้ามทับกัน และช่วงที่ไม่มีเพดานต้องเป็นช่วงสุดท้าย */
    public static function ageGroupProblem(array $groups): ?string
    {
        $rows = collect($groups)
            ->filter(fn ($g) => is_numeric($g['min'] ?? null))
            ->map(fn ($g) => ['min' => (int) $g['min'], 'max' => is_numeric($g['max'] ?? null) ? (int) $g['max'] : null])
            ->sortBy('min')
            ->values();

        foreach ($rows as $i => $g) {
            if ($g['max'] !== null && $g['max'] < $g['min']) {
                return 'ช่วงอายุ '.$g['min'].'–'.$g['max'].': "ถึง" ต้องไม่น้อยกว่า "ตั้งแต่"';
            }

            $next = $rows[$i + 1] ?? null;

            if ($next && ($g['max'] === null || $g['max'] >= $next['min'])) {
                return 'ช่วงอายุทับกัน: '.$g['min'].($g['max'] === null ? '+' : '–'.$g['max']).' กับ '.$next['min'].($next['max'] === null ? '+' : '–'.$next['max']);
            }
        }

        return null;
    }

    /** ป้ายกลุ่มอายุของคนอายุ $age ปี เช่น "30–39" หรือ "50+" (ไม่เข้ากลุ่มไหน = null) */
    public function ageGroupFor(?int $age): ?string
    {
        if ($age === null) {
            return null;
        }

        foreach ($this->ageGroupList() as $g) {
            if ($age >= $g['min'] && ($g['max'] === null || $age <= $g['max'])) {
                return $g['label'];
            }
        }

        return null;
    }

    /** อายุที่ใช้จัดกลุ่มของทั้งทีม ตามกติกาของงาน (ประเภทเดี่ยวคืออายุของคนนั้นเอง) */
    public function teamAgeFor(array $ages): ?int
    {
        $ages = array_values(array_filter($ages, fn ($a) => $a !== null));

        if ($ages === []) {
            return null;
        }

        return $this->team_age_rule === 'oldest' ? max($ages) : min($ages);
    }

    public function teamAgeRuleLabel(): string
    {
        return $this->team_age_rule === 'oldest' ? 'ประเภทคู่ใช้อายุของคนที่อายุมากกว่า' : 'ประเภทคู่ใช้อายุของคนที่อายุน้อยกว่า';
    }

    /** "30–39" → "30–39 ปี", "50+" → "50 ปีขึ้นไป" */
    public static function ageGroupText(?string $label): ?string
    {
        if (blank($label)) {
            return null;
        }

        return str_ends_with($label, '+') ? rtrim($label, '+').' ปีขึ้นไป' : $label.' ปี';
    }

    /** จัดกลุ่มอายุของใบสมัครทุกใบในงานนี้ใหม่ (หลังแก้ช่วงอายุหรือวันแข่ง) */
    public function refreshAgeGroups(): void
    {
        $this->entries()->with('category', 'athletes')->each(function (RaceEntry $entry) {
            $entry->setRelation('race', $this);
            $entry->refreshAgeGroup();
        });
    }

    public function categories(): HasMany
    {
        return $this->hasMany(RaceCategory::class)->orderBy('sort_order')->orderBy('id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(RaceEntry::class);
    }

    public function timingTokens(): HasMany
    {
        return $this->hasMany(RaceTimingToken::class);
    }

    public function passings(): HasMany
    {
        return $this->hasMany(RacePassing::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(RaceResult::class);
    }

    public function cards(): HasMany
    {
        return $this->hasMany(RaceCard::class);
    }

    /** รายการการ์ดที่ส่งมาจากเครื่องในสนาม */
    public function cardOperations(): HasMany
    {
        return $this->hasMany(RaceCardOperation::class);
    }

    public function cardSightings(): HasMany
    {
        return $this->hasMany(RaceCardSighting::class);
    }

    public function readers(): HasMany
    {
        return $this->hasMany(RaceReader::class);
    }

    /**
     * นับเวลาผ่านประตูตั้งแต่เมื่อไร ปกติคือต้นวันแข่ง เวลาที่ซ้อมหรือทดสอบก่อนหน้าไม่ปนกับผลจริง
     * $rehearsal: ก่อนวันแข่ง ทีมงานเห็นผลซ้อมตั้งแต่ timing_from_at ได้ (หน้าสาธารณะไม่เห็น)
     */
    public function timingFrom(bool $rehearsal = false): ?CarbonInterface
    {
        $raceDay = $this->event_starts_at?->copy()->startOfDay();

        if (! $raceDay) {
            return $this->timing_from_at;
        }

        if ($raceDay->isFuture()) {
            return $rehearsal && $this->timing_from_at ? $this->timing_from_at : $raceDay;
        }

        return $this->timing_from_at?->gt($raceDay) ? $this->timing_from_at : $raceDay;
    }

    /** ทีมคู่ผ่านจุดพร้อมกันเมื่อเห็นการ์ดสองใบห่างกันไม่เกินเท่านี้ (มิลลิวินาที) */
    /** วิ่งกี่รอบก่อนเข้าแต่ละสถานี ใช้เมื่อมีจุดนับรอบวิ่ง */
    public function runLaps(): int
    {
        return max(1, (int) ($this->run_laps ?? 5));
    }

    /** วิ่งกี่รอบหลังสถานีสุดท้ายจึงจบ 0 = จบเมื่อออกจากสถานีสุดท้าย */
    public function finishLaps(): int
    {
        return (int) ($this->finish_laps ?? 5);
    }

    public function pairGapMs(): int
    {
        return 1000 * (int) ($this->pair_gap_seconds ?? 60);
    }

    /** ก่อนวันแข่งและทีมงานเปิดซ้อมไว้ */
    public function isRehearsing(): bool
    {
        return $this->timing_from_at !== null && (bool) $this->event_starts_at?->copy()->startOfDay()->isFuture();
    }

    public function applications(): HasMany
    {
        return $this->hasMany(RaceApplication::class);
    }

    public function coupons(): HasMany
    {
        return $this->hasMany(RaceCoupon::class);
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->whereIn('status', [RaceStatus::Published->value, RaceStatus::Finished->value]);
    }

    /** งานที่ /race พาไป: งานที่ประกาศแล้วและยังไม่จบที่ใกล้ที่สุด ไม่มีก็งานล่าสุดที่จบไปแล้ว */
    public static function current(): ?self
    {
        return static::query()->where('status', RaceStatus::Published->value)
            ->orderByRaw('event_starts_at is null')->orderBy('event_starts_at')->first()
            ?? static::query()->visible()->latest('event_starts_at')->first();
    }

    public function title(): string
    {
        return $this->name.' ครั้งที่ '.$this->edition;
    }

    public function registrationState(?CarbonInterface $now = null): string
    {
        $now ??= now();

        return match (true) {
            $this->status === RaceStatus::Draft => self::STATE_DRAFT,
            $this->status === RaceStatus::Finished, $this->event_starts_at?->lte($now) => self::STATE_FINISHED,
            $this->registration_opens_at?->gt($now) => self::STATE_SOON,
            // สวิตช์ปิดรับสมัครทันทีในหลังบ้าน ไม่ต้องรอถึงวันปิด
            $this->registration_paused => self::STATE_CLOSED,
            $this->registration_closes_at?->lte($now) => self::STATE_CLOSED,
            default => self::STATE_OPEN,
        };
    }

    public function isOpen(): bool
    {
        return $this->registrationState() === self::STATE_OPEN;
    }

    public function stateLabel(): string
    {
        return match ($this->registrationState()) {
            self::STATE_DRAFT => 'ร่าง',
            self::STATE_SOON => 'เร็ว ๆ นี้',
            self::STATE_OPEN => 'เปิดรับสมัคร',
            self::STATE_CLOSED => 'ปิดรับสมัคร',
            self::STATE_FINISHED => $this->isUnderway() ? 'กำลังแข่ง' : 'จบงานแล้ว',
        };
    }

    /** ปล่อยตัวแล้ว ยังไม่พ้นวันแข่ง และยังไม่ประกาศผลอย่างเป็นทางการ */
    public function isUnderway(): bool
    {
        if ($this->status !== RaceStatus::Published || ! $this->event_starts_at || $this->results_final_at) {
            return false;
        }

        $end = $this->event_starts_at->copy()->endOfDay();

        return now()->between($this->event_starts_at, $this->event_ends_at?->gt($end) ? $this->event_ends_at : $end);
    }

    /** หน้าผลสดมีอะไรให้ดูหรือยัง: เริ่มแข่งแล้วและมีเวลาหรือผลเข้ามาแล้ว */
    public function hasLiveResults(): bool
    {
        return $this->event_starts_at?->isPast()
            && ($this->results_final_at !== null || $this->passings()->exists());
    }

    /**
     * เงินรางวัลตามอันดับ overall ของแต่ละประเภทที่ชิงรางวัล เช่น [1 => 2000, 2 => 1500, 3 => 1000]
     *
     * @return array<int, float>
     */
    public function prizeList(): array
    {
        $prizes = [];

        foreach (array_values($this->overall_prizes ?? []) as $i => $row) {
            $amount = (float) (is_array($row) ? ($row['amount'] ?? 0) : $row);

            if ($amount > 0) {
                $prizes[$i + 1] = $amount;
            }
        }

        return $prizes;
    }

    /* ---------------- ช่างภาพและร้านค้า (RaceApplication) ---------------- */

    /** @return array<string, mixed> */
    public function applicationSettings(RaceApplicationKind $kind): array
    {
        $defaults = $kind === RaceApplicationKind::Photographer ? RaceDefaults::photographerSettings() : RaceDefaults::vendorSettings();
        $stored = $kind === RaceApplicationKind::Photographer ? $this->photographer_settings : $this->vendor_settings;

        return array_merge($defaults, ['open' => false], $stored ?? []);
    }

    public function applicationSetting(RaceApplicationKind $kind, string $key, mixed $default = null): mixed
    {
        return $this->applicationSettings($kind)[$key] ?? $default;
    }

    /** ปิดรับเมื่อ: ตั้งไว้ในหลังบ้าน ไม่งั้นวันก่อนวันงาน */
    public function applicationsCloseAt(RaceApplicationKind $kind): ?CarbonInterface
    {
        $closes = $this->applicationSetting($kind, 'closes_at');

        return filled($closes) ? Carbon::parse($closes) : $this->event_starts_at?->copy()->subDay()->endOfDay();
    }

    /**
     * draft (ยังไม่ประกาศ) · closed (ไม่ได้เปิด/เลยวันปิด/จบงาน) · full (ช่างภาพครบ หรือบูธทุกแบบเต็ม) · open
     */
    public function applicationState(RaceApplicationKind $kind): string
    {
        $closes = $this->applicationsCloseAt($kind);
        $vendor = $kind === RaceApplicationKind::Vendor;

        if ($this->status === RaceStatus::Draft) {
            return self::STATE_DRAFT;
        }

        if (! $this->applicationSetting($kind, 'open')
            || ($closes && now()->gt($closes))
            || ($this->event_starts_at && now()->gt($this->event_starts_at))
            || ($vendor && $this->vendorPackages() === [])) {
            return self::STATE_CLOSED;
        }

        $full = $vendor
            ? collect($this->vendorPackages())->every(fn ($p) => $this->packageRemaining($p['key']) === 0)
            : $this->photographerRemaining() === 0;

        return $full ? 'full' : self::STATE_OPEN;
    }

    public function acceptsApplications(RaceApplicationKind $kind): bool
    {
        return $this->applicationState($kind) === self::STATE_OPEN;
    }

    /** ประเภทที่เปิดรับอยู่ตอนนี้ สำหรับลิงก์บนหน้างาน */
    public function openApplicationKinds(): array
    {
        return array_values(array_filter(RaceApplicationKind::cases(), fn (RaceApplicationKind $k) => $this->acceptsApplications($k)));
    }

    public function applicationUrl(RaceApplicationKind $kind): string
    {
        return route('race.apply', [$this->slug, $kind->slug()]);
    }

    /** ใบที่ได้ที่แล้ว (อนุมัติรอชำระที่ยังไม่เลยกำหนด และยืนยันแล้ว) */
    public function holdingApplications(RaceApplicationKind $kind): HasMany
    {
        return $this->applications()->where('kind', $kind->value)->where(fn ($q) => $q
            ->where('status', RaceApplicationStatus::Confirmed->value)
            ->orWhere(fn ($a) => $a->where('status', RaceApplicationStatus::Approved->value)->where('pay_by', '>', now())));
    }

    public function photographerRemaining(): ?int
    {
        $capacity = $this->applicationSetting(RaceApplicationKind::Photographer, 'capacity');

        return filled($capacity) ? max(0, (int) $capacity - $this->holdingApplications(RaceApplicationKind::Photographer)->count()) : null;
    }

    /** @return array<int, array{key: string, name: string, size: ?string, includes: ?string, price: float, capacity: ?int, max_units: int}> */
    public function vendorPackages(): array
    {
        return collect($this->applicationSetting(RaceApplicationKind::Vendor, 'packages', []))
            ->filter(fn ($p) => filled($p['key'] ?? null) && filled($p['name'] ?? null))
            ->map(fn ($p) => [
                'key' => (string) $p['key'],
                'name' => (string) $p['name'],
                'size' => $p['size'] ?? null,
                'includes' => $p['includes'] ?? null,
                'price' => (float) ($p['price'] ?? 0),
                'capacity' => filled($p['capacity'] ?? null) ? (int) $p['capacity'] : null,
                'max_units' => max(1, (int) ($p['max_units'] ?? 1)),
            ])
            ->values()->all();
    }

    public function vendorPackage(?string $key): ?array
    {
        return collect($this->vendorPackages())->firstWhere('key', $key);
    }

    /** บูธที่เหลือของแพ็กเกจนี้ นับเป็นจำนวนบูธ (ร้านหนึ่งขอได้หลายบูธ) null = ไม่จำกัด */
    public function packageRemaining(string $key, ?int $exceptId = null): ?int
    {
        $package = $this->vendorPackage($key);

        if (! $package || $package['capacity'] === null) {
            return $package ? null : 0;
        }

        $taken = (int) $this->holdingApplications(RaceApplicationKind::Vendor)
            ->where('package_key', $key)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->sum('units');

        return max(0, $package['capacity'] - $taken);
    }

    /** @return array<int, string> */
    public function vendorCategories(): array
    {
        return collect($this->applicationSetting(RaceApplicationKind::Vendor, 'categories', []))->filter()->map(fn ($c) => (string) $c)->values()->all();
    }

    public function applicationTermsHtml(RaceApplicationKind $kind): string
    {
        return self::markdown($this->applicationSetting($kind, 'terms'));
    }

    /** ราคาบูธแสดงบนเว็บไหม (ปิดไว้: ผู้สมัครเห็นยอดเมื่อทีมงานอนุมัติแล้วเท่านั้น) */
    public function showsBoothPrices(): bool
    {
        return (bool) $this->applicationSetting(RaceApplicationKind::Vendor, 'show_prices', false);
    }

    /**
     * กำหนดการวันงานที่จัดรูปแล้ว เรียงตามที่ตั้งไว้ในหลังบ้าน
     * แถวที่มีเวลาจบเป็นช่วงปล่อยตัวของประเภทที่ผูกไว้ ผู้แข่งประเภทนั้นเห็นช่วงนี้ในใบสมัคร E-ticket และอีเมล
     *
     * @return array<int, array{start: string, end: ?string, range: string, title: string, category_ids: array<int, int>}>
     */
    public function scheduleRows(): array
    {
        return collect($this->schedule ?? [])
            ->filter(fn ($row) => is_array($row) && (filled($row['time'] ?? null) || filled($row['title'] ?? null)))
            ->map(function (array $row) {
                $start = self::clockTime($row['time'] ?? null) ?? trim((string) ($row['time'] ?? ''));
                $end = self::clockTime($row['end'] ?? null);

                return [
                    'start' => $start,
                    'end' => $end,
                    'range' => $end ? $start.'–'.$end : $start,
                    'title' => trim((string) ($row['title'] ?? '')),
                    'category_ids' => collect($row['category_ids'] ?? [])->map(fn ($id) => (int) $id)->filter()->values()->all(),
                ];
            })->values()->all();
    }

    /** ช่วงเวลาทั้งงานจากกำหนดการ เช่น 09:00–19:00 */
    public function scheduleSpan(): ?string
    {
        $rows = collect($this->scheduleRows());
        $first = $rows->first(fn ($r) => self::clockTime($r['start']) !== null);
        $last = $rows->reverse()->first(fn ($r) => $r['end'] !== null || self::clockTime($r['start']) !== null);

        if (! $first || ! $last) {
            return null;
        }

        $end = $last['end'] ?? $last['start'];

        return $end !== $first['start'] ? $first['start'].'–'.$end : $first['start'];
    }

    /** หมายเหตุใต้กำหนดการ เช่น เวลาเป็นเวลาประมาณการ */
    public function scheduleNote(): ?string
    {
        $note = trim((string) $this->schedule_note);

        return $note !== '' ? $note : null;
    }

    /**
     * ช่วงปล่อยตัวของประเภท (แถวกำหนดการที่ผูกกับประเภทนี้)
     *
     * @return array{start: string, end: ?string, range: string, title: string, category_ids: array<int, int>}|null
     */
    public function startWindow(RaceCategory|int|null $category): ?array
    {
        $id = $category instanceof RaceCategory ? $category->id : $category;

        if (! $id) {
            return null;
        }

        return collect($this->scheduleRows())->first(fn ($row) => in_array((int) $id, $row['category_ids'], true));
    }

    /** ช่วงปล่อยตัวแบบอ่าน เช่น 14:30–16:45 น. */
    public function startWindowLabel(RaceCategory|int|null $category): ?string
    {
        $window = $this->startWindow($category);

        return $window ? $window['range'].' น.' : null;
    }

    /**
     * เวลาเริ่ม-จบของช่วงปล่อยตัวในวันงาน (ใช้กับปฏิทิน)
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    public function startWindowTimes(RaceCategory|int|null $category): ?array
    {
        $window = $this->startWindow($category);

        if (! $window || ! $window['end'] || ! $this->event_starts_at || self::clockTime($window['start']) === null) {
            return null;
        }

        $day = Carbon::instance($this->event_starts_at)->startOfDay();

        return [$day->copy()->setTimeFromTimeString($window['start']), $day->copy()->setTimeFromTimeString($window['end'])];
    }

    /** จำนวนเลขการ์ดสูงสุดต่องาน กันพิมพ์ช่วงกว้างผิด เช่น 1-60000 */
    public const CARD_NUMBERS_MAX = 2000;

    /**
     * เลขการ์ดที่มีของงานนี้จาก "1-60, 101-120" (ว่าง = ยังไม่ตั้ง)
     *
     * @return list<int>
     */
    public function cardNumberList(): array
    {
        return self::parseCardNumbers($this->card_numbers) ?? [];
    }

    /** @return list<int>|null null = รูปแบบผิด นอกช่วง หรือมากเกินไป */
    public static function parseCardNumbers(?string $text): ?array
    {
        $numbers = [];

        foreach (preg_split('/[\s,]+/', trim((string) preg_replace('/\s*[-–]\s*/u', '-', (string) $text)), -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (! preg_match('/^(\d{1,5})(?:-(\d{1,5}))?$/', $part, $m)) {
                return null;
            }

            [$from, $to] = [(int) $m[1], (int) ($m[2] ?? $m[1])];

            if ($from < 1 || $to < $from || $to > RaceCard::MINOR_MAX || count($numbers) + $to - $from >= self::CARD_NUMBERS_MAX) {
                return null;
            }

            $numbers += array_fill_keys(range($from, $to), true);
        }

        ksort($numbers);

        return array_keys($numbers);
    }

    /** "9.00" "09:00" "9:00" → "09:00" อย่างอื่นคืน null */
    public static function clockTime(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\s*([01]?\d|2[0-3])[:.]([0-5]\d)\s*(น\.?)?\s*$/u', $value, $m)) {
            return null;
        }

        return str_pad($m[1], 2, '0', STR_PAD_LEFT).':'.$m[2];
    }

    /**
     * เมนูลัดบนหน้างาน แสดงเฉพาะส่วนที่มีบนหน้า
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function navLinks(): array
    {
        return array_values(array_filter([
            ['#categories', 'ประเภทและราคา'],
            ['#format', 'รูปแบบการแข่ง'],
            filled($this->schedule) || $this->event_starts_at ? ['#schedule', 'กำหนดการ'] : null,
            filled($this->venue_name) ? ['#venue', 'สถานที่'] : null,
            $this->openApplicationKinds() ? ['#join', 'ช่างภาพและร้านค้า'] : null,
            $this->showsFaqs() ? ['#faq', 'คำถามที่พบบ่อย'] : null,
        ]));
    }

    /** คำค้นที่ใช้ปักหมุดแผนที่: ตั้งเองในหลังบ้าน หรือชื่อสถานที่ */
    public function mapQuery(): ?string
    {
        $query = trim((string) ($this->map_query ?: $this->venue_name));

        return $query !== '' ? $query : null;
    }

    public function showsMap(): bool
    {
        return $this->show_map && $this->mapQuery() !== null;
    }

    /** แผนที่ฝังบนหน้างาน (Google Maps แบบไม่ต้องใช้คีย์) */
    public function mapEmbedUrl(): ?string
    {
        return $this->mapQuery() ? 'https://maps.google.com/maps?'.http_build_query(['q' => $this->mapQuery(), 'hl' => 'th', 'z' => 15, 'output' => 'embed']) : null;
    }

    public function mapDirectionsUrl(): ?string
    {
        return $this->mapQuery() ? 'https://www.google.com/maps/dir/?'.http_build_query(['api' => 1, 'destination' => $this->mapQuery()]) : null;
    }

    /** ปุ่ม "เปิดใน Google Maps": ลิงก์ที่ทีมงานใส่เอง หรือค้นจากคำค้น */
    public function mapOpenUrl(): ?string
    {
        return $this->map_url ?: ($this->mapQuery() ? 'https://www.google.com/maps/search/?'.http_build_query(['api' => 1, 'query' => $this->mapQuery()]) : null);
    }

    /** แสดงคำถามที่พบบ่อยบนหน้างานไหม (ปิดไว้ได้โดยไม่ต้องลบเนื้อหา) */
    public function showsFaqs(): bool
    {
        return $this->show_faqs && filled($this->faqs);
    }

    /** ผู้สมัครแก้ข้อมูลตัวเองได้ถึงเมื่อไร ไม่ได้ตั้งก็ได้ถึงสิ้นวันก่อนวันงาน */
    public function editDeadline(): ?CarbonInterface
    {
        return $this->edit_deadline_at ?? $this->event_starts_at?->copy()->subDay()->setTime(23, 59);
    }

    public function canEditDetails(): bool
    {
        $deadline = $this->editDeadline();

        return $deadline === null || $deadline->isFuture();
    }

    public function url(): string
    {
        return route('race.show', $this->slug);
    }

    public static function imageUrl(?string $path): ?string
    {
        return PublicMedia::url($path);
    }

    /** @return array<int, array{key: string, name: string, thai: string, spec: string, icon: string}> */
    public function stationList(): array
    {
        return collect($this->stations ?: RaceDefaults::stations())
            ->filter(fn ($s) => filled($s['key'] ?? null) && filled($s['name'] ?? null))
            ->values()
            ->all();
    }

    /** @return array<int, string> */
    public function shirtSizeList(): array
    {
        return array_values(array_filter($this->shirt_sizes ?? [])) ?: RaceDefaults::SHIRT_SIZES;
    }

    /** ไซซ์ให้เลือกตอนสมัคร งานที่ไม่แจกเสื้อคืนค่าว่าง (ฟอร์มไม่ถามไซซ์) */
    public function shirtOptions(): array
    {
        return $this->givesShirt() ? $this->shirtSizeList() : [];
    }

    public function givesShirt(): bool
    {
        return (bool) ($this->gives_shirt ?? true);
    }

    /** ระยะวิ่งก่อนแต่ละสถานี เช่น "500 ม." หรือ "1 กม." */
    public function runLabel(): string
    {
        $m = max(1, (int) ($this->run_distance_m ?: 1000));

        return $m % 1000 === 0 ? ($m / 1000).' กม.' : number_format($m).' ม.';
    }

    /** ระยะวิ่งรวมเป็นกิโลเมตร (ระยะต่อช่วง × จำนวนสถานี) เช่น 4 หรือ 8 */
    public function totalRunKm(): string
    {
        $km = (int) ($this->run_distance_m ?: 1000) * count($this->stationList()) / 1000;

        return rtrim(rtrim(number_format($km, 1), '0'), '.');
    }

    /**
     * ภาพประกอบที่มากับระบบหนึ่งรูป พร้อม srcset สองขนาด และชื่อสถานีตามที่ตั้งในงานนี้ (ไว้เป็นคำบรรยายภาพ)
     *
     * @return array{src: string, srcset: string, alt: string, label: ?string, number: ?int, focus: string}
     */
    public function scene(string $key): array
    {
        $meta = RaceDefaults::SCENES[$key];
        $index = collect($this->stationList())->search(fn ($s) => $s['key'] === $key);

        return [
            'src' => asset("images/race/scenes/{$key}-1448.webp"),
            'srcset' => asset("images/race/scenes/{$key}-820.webp").' 820w, '.asset("images/race/scenes/{$key}-1448.webp").' 1448w',
            'alt' => $meta['alt'],
            'label' => $index === false ? null : $this->stationList()[$index]['name'],
            'number' => $index === false ? null : $index + 1,
            'focus' => $meta['focus'],
        ];
    }

    /**
     * รูปส่วนหัวของหน้าโปรโมต: รูปที่ทีมงานอัปโหลดเอง (รูปเดียว) หรือภาพประกอบหลายรูปสลับกัน
     *
     * @return array<int, array{src: string, srcset: ?string, alt: string, label: ?string, number: ?int, focus: string}>
     */
    public function heroSlides(): array
    {
        if ($url = self::imageUrl($this->hero_image)) {
            return [['src' => $url, 'srcset' => null, 'alt' => '', 'label' => null, 'number' => null, 'focus' => '50% 50%']];
        }

        return array_map(fn (string $key) => $this->scene($key), RaceDefaults::HERO_SCENES);
    }

    /**
     * รูปประกอบเนื้อหาหน้าโปรโมต ช่องที่ $slot: ใช้รูปแกลเลอรีที่อัปโหลดถ้ามี ไม่งั้นใช้ภาพประกอบ $fallback
     *
     * @return array{src: string, srcset: ?string, alt: string, label: ?string, number: ?int, focus: string}
     */
    public function featurePhoto(int $slot, string $fallback): array
    {
        $uploaded = array_values(array_filter($this->gallery ?? []));

        if (isset($uploaded[$slot])) {
            return ['src' => self::imageUrl($uploaded[$slot]), 'srcset' => null, 'alt' => '', 'label' => null, 'number' => null, 'focus' => '50% 50%'];
        }

        return $this->scene($fallback);
    }

    /** หน้าโปรโมตยังใช้ภาพประกอบอยู่หรือไม่ (ยังไม่ได้อัปโหลดแกลเลอรี) ใช้บอกผู้ชมว่าเป็นภาพประกอบ */
    public function usesIllustrations(): bool
    {
        return array_filter($this->gallery ?? []) === [];
    }

    /** รูปของสถานี: รูปที่อัปโหลดในหลังบ้าน หรือรูปตั้งต้นตามชนิดสถานี (ไม่มีทั้งคู่ = แสดงไอคอน) */
    public function stationImageUrl(array $station): ?string
    {
        if (filled($station['image'] ?? null)) {
            return PublicMedia::url($station['image']);
        }

        $bundled = 'images/race/stations/'.($station['key'] ?? '').'.jpg';

        return filled($station['key'] ?? null) && is_file(public_path($bundled)) ? asset($bundled) : null;
    }

    public function rulesHtml(): string
    {
        return self::markdown(strtr((string) $this->rules, [
            '{min_age}' => (string) $this->min_age,
            '{race}' => $this->title(),
        ]));
    }

    /** งานนี้ให้ผู้แข่งเซ็นแบบรับทราบความเสี่ยงก่อนชำระ (มีข้อความแบบในหลังบ้าน) */
    public function consentEnabled(): bool
    {
        return filled($this->consent_body);
    }

    /** หัวแบบยินยอม เช่น "Srisawan Hybrid Race 1/2027 | วันที่ 9 มกราคม 2570 | สนามกีฬากลางจังหวัดนครสวรรค์" */
    public function consentHeading(): string
    {
        return collect([
            $this->name.' '.$this->edition.($this->event_starts_at ? '/'.$this->event_starts_at->year : ''),
            $this->event_starts_at ? 'วันที่ '.ThaiDate::long($this->event_starts_at, false) : null,
            $this->venue_name,
        ])->filter()->implode(' | ');
    }

    /** @return array<int, string> ย่อหน้าของแบบ คั่นด้วยบรรทัดว่างในหลังบ้าน */
    public function consentParagraphs(): array
    {
        return collect(preg_split('/\R\s*\R/u', trim((string) $this->consent_body)))
            ->map(fn ($p) => trim(preg_replace('/\s+/u', ' ', $p)))
            ->filter()
            ->values()
            ->all();
    }

    /** ย่อหน้าของผู้ปกครอง เติมชื่อผู้ปกครองและผู้แข่ง (ยังไม่กรอกเว้นเป็นเส้นให้เห็นว่าต้องกรอก) */
    public function consentGuardianText(?string $guardian, ?string $athlete): string
    {
        return strtr(trim((string) $this->consent_guardian_body), [
            '{guardian}' => filled($guardian) ? trim($guardian) : '……………………',
            '{athlete}' => filled($athlete) ? trim($athlete) : '……………………',
        ]);
    }

    /** เวลากันที่ของใบที่ยังรอคนอื่นเซ็นแบบยินยอม ไม่สั้นกว่าเวลาชำระปกติ */
    public function consentHoldMinutes(): int
    {
        return max(max(5, (int) $this->hold_minutes), (int) $this->consent_hold_hours * 60);
    }

    public function waiverHtml(): string
    {
        return self::markdown($this->waiver);
    }

    public function refundHtml(): string
    {
        return self::markdown(strtr((string) $this->refund_policy, [
            '{name_changes}' => (string) $this->name_change_limit,
        ]));
    }

    public static function markdown(?string $text): string
    {
        return Str::markdown((string) $text, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }

    /** ใบสมัครที่ยังถือที่ของงานนี้ (ยืนยันแล้ว หรือรอชำระที่ยังไม่หมดเวลา) */
    /** ใบสมัครที่กันที่อยู่ทั้งงาน หนึ่งใบนับหนึ่งที่ ทีมคู่ก็นับหนึ่ง */
    public function takenCount(): int
    {
        return $this->holdingEntries()->count();
    }

    /** ที่ว่างรวมทั้งงาน null = ไม่จำกัดรวม */
    public function remaining(): ?int
    {
        return $this->capacity === null ? null : max(0, $this->capacity - $this->takenCount());
    }

    /** ชื่อรุ่นของคีย์จาก RaceCategory::division() เช่น "ผู้ใหญ่เดี่ยว" */
    public static function divisionLabel(string $key): string
    {
        return match (true) {
            $key === 'youth' => 'เด็ก',
            $key === 'adult-1' => 'ผู้ใหญ่เดี่ยว',
            $key === 'adult-2' => 'ผู้ใหญ่คู่',
            default => 'ผู้ใหญ่ทีม '.substr($key, 6).' คน',
        };
    }

    /** จำนวนรับของรุ่น (ใบสมัคร ทีมนับหนึ่ง) null = ไม่จำกัดแยกรุ่น */
    public function divisionCapacity(string $key): ?int
    {
        $value = ($this->division_capacities ?? [])[$key] ?? null;

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** ใบที่กันที่อยู่ในรุ่นนี้ (ทุกประเภทในรุ่นรวมกัน) */
    public function divisionTaken(string $key): int
    {
        $ids = $this->categories()->get(['id', 'team_size', 'max_age'])
            ->filter(fn (RaceCategory $c) => $c->division() === $key)
            ->pluck('id');

        return $ids->isEmpty() ? 0 : $this->holdingEntries()->whereIn('race_category_id', $ids)->count();
    }

    /** ที่ว่างของรุ่น null = ไม่จำกัดแยกรุ่น */
    public function divisionRemaining(string $key): ?int
    {
        $capacity = $this->divisionCapacity($key);

        return $capacity === null ? null : max(0, $capacity - $this->divisionTaken($key));
    }

    public function holdingEntries(): HasMany
    {
        return $this->entries()->where(function ($q) {
            $q->where('status', RaceEntryStatus::Confirmed->value)
                ->orWhere(fn ($q) => $q->where('status', RaceEntryStatus::PendingPayment->value)->where('hold_expires_at', '>', now()));
        });
    }

    /** ใบสมัครที่ใช้งานอยู่ที่บัญชีนี้เกี่ยวข้อง ไม่ว่าจะเป็นผู้สมัครหรือผู้แข่ง (ใบล่าสุด) */
    public function activeEntryFor(User $user): ?RaceEntry
    {
        return $this->entries()
            ->whereIn('status', RaceEntryStatus::holding())
            ->where(fn ($q) => $q->where('user_id', $user->id)->orWhereHas('athletes', fn ($a) => $a->where('user_id', $user->id)))
            ->latest('id')
            ->get()
            ->first(fn (RaceEntry $e) => $e->holdsPlace());
    }

    /**
     * ใบที่บัญชีนี้มีชื่อเป็นผู้แข่ง
     * หนึ่งคนลงได้อย่างละหนึ่งใบต่องาน: เดี่ยวหนึ่งใบ คู่หนึ่งใบ (เจ้าของงาน 15 ธ.ค. 2569 หลังมีคนสร้างบัญชีที่สองเพื่อลงทั้งสองแบบ)
     * $team: true = เฉพาะใบประเภทคู่ false = เฉพาะใบเดี่ยว null = ใบไหนก็ได้
     */
    public function athleteEntryFor(User $user, ?int $exceptEntryId = null, ?bool $team = null): ?RaceEntry
    {
        return $this->entries()
            ->whereIn('status', RaceEntryStatus::holding())
            ->whereHas('athletes', fn ($a) => $a->where('user_id', $user->id))
            ->when($exceptEntryId, fn ($q) => $q->whereKeyNot($exceptEntryId))
            ->when($team !== null, fn ($q) => $q->whereHas('category', fn ($c) => $team ? $c->where('team_size', '>', 1) : $c->where('team_size', 1)))
            ->latest('id')
            ->get()
            ->first(fn (RaceEntry $e) => $e->holdsPlace());
    }

    /** ใบที่บัญชีนี้สมัครไว้และยังรอชำระ ต้องชำระหรือรอให้หมดเวลาก่อนสมัครใบใหม่ */
    public function unpaidEntryBy(User $user): ?RaceEntry
    {
        return $this->unpaidEntriesBy($user)->first();
    }

    /** ใบที่บัญชีนี้สมัครไว้และยังกันที่อยู่ แต่ยังไม่เสร็จ (รอเซ็นแบบยินยอมหรือรอชำระ) ใหม่สุดก่อน */
    public function unpaidEntriesBy(User $user)
    {
        return $this->entries()
            ->where('user_id', $user->id)
            ->where('status', RaceEntryStatus::PendingPayment->value)
            ->where('hold_expires_at', '>', now())
            ->with('category', 'athletes.consents')
            ->latest('id')
            ->get();
    }
}
