<?php

namespace App\Models;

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
        ];
    }

    protected static function booted(): void
    {
        // แก้เนื้อหากติกาแล้วนับเป็นฉบับใหม่ ผู้สมัครเดิมยังถูกบันทึกว่ายอมรับฉบับก่อน
        static::updating(function (Race $race) {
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
            self::STATE_FINISHED => 'จบงานแล้ว',
        };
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
