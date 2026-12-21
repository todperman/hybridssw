<?php

namespace App\Models;

use App\Exceptions\RaceException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * โค้ดส่วนลดค่าสมัครแข่ง แยกจากคูปองจองยิม
 * จำนวนครั้งที่ใช้นับจากใบสมัครที่ยังถือที่อยู่ ใบที่หมดเวลาหรือยกเลิกคืนสิทธิ์เอง
 */
class RaceCoupon extends Model
{
    public const TYPE_PERCENT = 'percent';

    public const TYPE_FIXED = 'fixed';

    /** ยอดที่เหลือต้องเป็น 0 หรือไม่ต่ำกว่าขั้นต่ำของ Omise */
    public const MIN_PAYABLE = 20;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'max_discount' => 'decimal:2',
            'category_ids' => 'array',
            'max_uses' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(fn (RaceCoupon $c) => $c->code = self::normalize($c->code));
    }

    public static function normalize(?string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $code));
    }

    public static function findByCode(?string $code): ?self
    {
        $code = self::normalize($code);

        if ($code === '') {
            return null;
        }

        // โค้ดจากชุดพิมพ์มีขีด (HR1-7KQ4-M9XP) คนมักพิมพ์ไม่ใส่ขีด หรือใส่ขีดกับโค้ดที่ไม่มี
        return static::where('code', $code)->first()
            ?? static::whereRaw("REPLACE(code, '-', '') = ?", [str_replace('-', '', $code)])->first();
    }

    public function race(): BelongsTo
    {
        return $this->belongsTo(Race::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(RaceCouponBatch::class, 'race_coupon_batch_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(RaceEntry::class);
    }

    /** ใบสมัครที่ใช้โค้ดนี้และยังถือที่อยู่ ใบที่หมดเวลาหรือยกเลิกไม่นับ */
    public function holdingEntries(): HasMany
    {
        return $this->hasMany(RaceEntry::class)->holdingPlace()->latest('id');
    }

    public function usedCount(): int
    {
        return $this->relationLoaded('holdingEntries') ? $this->holdingEntries->count() : $this->holdingEntries()->count();
    }

    /**
     * สถานะของโค้ดใช้ครั้งเดียว สำหรับรายการในหลังบ้านและไฟล์ที่ดาวน์โหลด
     *
     * @return array{label: string, color: string, entry: ?RaceEntry}
     */
    public function useState(): array
    {
        $entry = $this->relationLoaded('holdingEntries') ? $this->holdingEntries->first() : $this->holdingEntries()->first();

        return match (true) {
            $entry?->isConfirmed() => ['label' => 'ใช้แล้ว', 'color' => 'success', 'entry' => $entry],
            $entry !== null => ['label' => 'กันที่ไว้ รอชำระหรือรอเซ็น', 'color' => 'warning', 'entry' => $entry],
            ! $this->is_active => ['label' => 'ปิดใช้', 'color' => 'danger', 'entry' => null],
            $this->expires_at?->isPast() => ['label' => 'หมดอายุ', 'color' => 'danger', 'entry' => null],
            default => ['label' => 'ยังไม่ใช้', 'color' => 'gray', 'entry' => null],
        };
    }

    /** ลิงก์สมัครที่ใส่โค้ดให้แล้ว (QR บนบัตร) */
    public function signupUrl(): ?string
    {
        $race = $this->race;

        return $race ? route('race.register', ['slug' => $race->slug, 'code' => $this->code]) : null;
    }

    public function isLive(): bool
    {
        return $this->is_active
            && ($this->starts_at === null || $this->starts_at->isPast())
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function discountLabel(): string
    {
        return $this->type === self::TYPE_FIXED
            ? 'ลด ฿'.number_format((float) $this->value)
            : 'ลด '.rtrim(rtrim(number_format((float) $this->value, 2), '0'), '.').'%'.($this->max_discount ? ' (สูงสุด ฿'.number_format((float) $this->max_discount).')' : '');
    }

    public function discountFor(float $amount): float
    {
        $discount = $this->type === self::TYPE_FIXED
            ? (float) $this->value
            : round($amount * (float) $this->value / 100, 2);

        if ($this->type === self::TYPE_PERCENT && $this->max_discount !== null) {
            $discount = min($discount, (float) $this->max_discount);
        }

        return round(min($amount, max(0, $discount)), 2);
    }

    /** ส่วนลดของใบสมัครประเภทนี้ในราคานี้ ใช้ไม่ได้ก็โยน RaceException พร้อมเหตุผล */
    public function discountForEntry(RaceCategory $category, float $price): float
    {
        if (! $this->isLive()) {
            throw new RaceException('โค้ดนี้หมดอายุหรือยังไม่เปิดใช้');
        }

        if ($this->race_id !== null && $this->race_id !== $category->race_id) {
            throw new RaceException('โค้ดนี้ใช้กับงานแข่งครั้งนี้ไม่ได้');
        }

        if (filled($this->category_ids) && ! in_array($category->id, array_map('intval', $this->category_ids), true)) {
            throw new RaceException('โค้ดนี้ใช้กับประเภท '.$category->name.' ไม่ได้');
        }

        if ($price <= 0) {
            throw new RaceException('ประเภทนี้ไม่มีค่าสมัครให้ลดแล้ว');
        }

        if ($this->max_uses !== null && $this->usedCount() >= $this->max_uses) {
            throw new RaceException('โค้ดนี้ถูกใช้ครบจำนวนแล้ว');
        }

        $discount = $this->discountFor($price);
        $remaining = round($price - $discount, 2);

        if ($remaining > 0 && $remaining < self::MIN_PAYABLE) {
            throw new RaceException('ใช้โค้ดนี้แล้วยอดจะเหลือต่ำกว่า ฿'.self::MIN_PAYABLE.' ซึ่งช่องทางชำระรับไม่ได้');
        }

        return $discount;
    }
}
