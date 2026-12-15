<?php

namespace App\Models;

use App\Enums\RaceEntryStatus;
use App\Enums\RaceGenderRule;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * ประเภทการแข่ง เช่น เดี่ยว ชาย / คู่ ผสม
 *
 * ราคาเป็นราคาต่อใบสมัคร คือต่อทีม (ประเภทเดี่ยว = ต่อคน) มีช่วงราคาพิเศษก่อนราคาปกติได้ เช่น Early Bird
 * min_age/max_age ว่าง = ใช้อายุขั้นต่ำของงาน ประเภทที่อายุสูงสุดต่ำกว่า 18 เป็นประเภทเด็ก ผู้ปกครองสมัครและยอมรับกติกาแทน
 * ช่วงราคาหมดเมื่อเลยวันที่กำหนด หรือมีผู้สมัครในราคานั้นครบจำนวนแล้ว แล้วแต่อะไรถึงก่อน
 */
class RaceCategory extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'team_size' => 'integer',
            'min_age' => 'integer',
            'max_age' => 'integer',
            'age_grouped' => 'boolean',
            'gender_rule' => RaceGenderRule::class,
            'capacity' => 'integer',
            'price' => 'decimal:2',
            'list_price' => 'decimal:2',
            'awards_prizes' => 'boolean',
            'price_tiers' => 'array',
            'weights' => 'array',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // เปิด/ปิดการแยกกลุ่มอายุของประเภท: จัดกลุ่มของใบสมัครในประเภทนี้ใหม่
        static::updated(function (RaceCategory $category) {
            if ($category->wasChanged('age_grouped')) {
                $category->entries()->with('race', 'athletes')->each(function (RaceEntry $entry) use ($category) {
                    $entry->setRelation('category', $category);
                    $entry->refreshAgeGroup();
                });
            }
        });
    }

    public function race(): BelongsTo
    {
        return $this->belongsTo(Race::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(RaceEntry::class);
    }

    public function isTeam(): bool
    {
        return $this->team_size > 1;
    }

    public function formatLabel(): string
    {
        return match ($this->team_size) {
            1 => 'เดี่ยว',
            2 => 'คู่',
            default => 'ทีม '.$this->team_size.' คน',
        };
    }

    public function unitLabel(): string
    {
        return $this->isTeam() ? 'ต่อทีม' : 'ต่อคน';
    }

    /** ราคาต่อคนสำหรับแสดง: ราคาเก็บเป็นยอดต่อใบสมัคร ประเภทคู่หารด้วยจำนวนคน (เจ้าของงาน: "คนละ 390 คู่ต้องเงินคูณ 2") */
    public function perPerson(float|string|null $entryPrice): float
    {
        return round((float) $entryPrice / max(1, $this->team_size), 2);
    }

    public function minAge(): int
    {
        return $this->min_age ?? (int) ($this->race?->min_age ?? 0);
    }

    public function maxAge(): ?int
    {
        return $this->max_age;
    }

    /** ประเภทเด็ก: ผู้แข่งยังไม่บรรลุนิติภาวะ ผู้ปกครองต้องสมัครและยอมรับกติกาแทน */
    public function requiresGuardian(): bool
    {
        return $this->max_age !== null && $this->max_age < 18;
    }

    /** เช่น "อายุ 8–14 ปี" หรือ "อายุ 15 ปีขึ้นไป" (ณ วันแข่ง) */
    public function ageLabel(): string
    {
        return $this->max_age !== null
            ? 'อายุ '.$this->minAge().'–'.$this->max_age.' ปี'
            : 'อายุ '.$this->minAge().' ปีขึ้นไป';
    }

    public function holdingQuery()
    {
        return $this->entries()->where(function ($q) {
            $q->where('status', RaceEntryStatus::Confirmed->value)
                ->orWhere(fn ($q) => $q->where('status', RaceEntryStatus::PendingPayment->value)->where('hold_expires_at', '>', now()));
        });
    }

    public function takenCount(): int
    {
        return $this->holdingQuery()->count();
    }

    /** ที่ว่างของประเภทนี้เอง null = ไม่จำกัดแยก (ใช้ยอดรวมของงาน) */
    public function remaining(): ?int
    {
        return $this->capacity === null ? null : max(0, $this->capacity - $this->takenCount());
    }

    /**
     * รุ่นที่ใช้จำนวนรับร่วมกัน ตรงกับบัตรผ่านบนหน้างาน: เด็ก (ทุกประเภทเด็ก ลงเดี่ยวหรือคู่) ผู้ใหญ่เดี่ยว ผู้ใหญ่คู่
     * จำนวนรับของแต่ละรุ่นตั้งที่งาน (races.division_capacities)
     */
    public function division(): string
    {
        return $this->requiresGuardian() ? 'youth' : 'adult-'.$this->team_size;
    }

    /** ที่ว่างที่สมัครได้จริง: น้อยที่สุดระหว่างที่ว่างของประเภท ของรุ่น และที่ว่างรวมของงาน null = ไม่จำกัด */
    public function spotsLeft(): ?int
    {
        $limits = array_filter([$this->remaining(), $this->race->divisionRemaining($this->division()), $this->race->remaining()], fn ($v) => $v !== null);

        return $limits ? min($limits) : null;
    }

    public function isFull(): bool
    {
        $left = $this->spotsLeft();

        return $left !== null && $left <= 0;
    }

    /**
     * ราคาที่ใช้ตอนนี้
     *
     * @return array{label: ?string, price: float, until: ?CarbonInterface, regular: float, left: ?int}
     */
    public function currentPrice(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $regular = (float) $this->price;

        foreach ($this->tiers() as $tier) {
            $until = filled($tier['until'] ?? null) ? Carbon::parse($tier['until']) : null;

            if ($until && $until->lte($now)) {
                continue;
            }

            $left = null;

            if (filled($tier['quota'] ?? null)) {
                $left = (int) $tier['quota'] - $this->holdingQuery()->where('price_tier', $tier['label'])->count();

                if ($left <= 0) {
                    continue;
                }
            }

            $tierPrice = (float) $tier['price'];

            return ['label' => $tier['label'], 'price' => $tierPrice, 'until' => $until, 'regular' => $regular, 'left' => $left, 'was' => $this->strikePrice($tierPrice, $regular)];
        }

        return ['label' => null, 'price' => $regular, 'until' => null, 'regular' => $regular, 'left' => null, 'was' => $this->strikePrice($regular)];
    }

    /** ราคาที่แสดงขีดฆ่าข้างราคาจริง: ราคาเต็มที่ตั้งไว้ หรือราคาปกติตอนอยู่ในช่วงราคาพิเศษ */
    protected function strikePrice(float $price, ?float $regular = null): ?float
    {
        $was = max((float) $this->list_price, (float) $regular);

        return $was > $price ? $was : null;
    }

    /** @return array<int, array{label: string, price: float|string, until: ?string, quota: ?int}> */
    public function tiers(): array
    {
        return collect($this->price_tiers ?? [])
            ->filter(fn ($t) => filled($t['label'] ?? null) && isset($t['price']) && $t['price'] !== '')
            ->values()
            ->all();
    }

    public function weightFor(string $stationKey): ?string
    {
        $value = $this->weights[$stationKey] ?? null;

        return filled($value) ? (string) $value : null;
    }
}
