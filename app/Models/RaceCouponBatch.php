<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ชุดโค้ดสำหรับแจก: สร้างทีละหลายโค้ด แต่ละโค้ดใช้ได้ใบสมัครเดียว
 *
 * ทุกโค้ดในชุดเป็นแถวของ RaceCoupon ที่คัดลอกส่วนลด งาน ประเภท และช่วงเวลาจากชุด
 * หน้าสมัครจึงตรวจและใช้โค้ดจากชุดด้วยกติกาเดียวกับโค้ดที่สร้างเดี่ยว
 */
class RaceCouponBatch extends Model
{
    /** ตัวอักษรที่อ่านแล้วไม่สับสนเมื่อพิมพ์บนบัตร (ไม่มี 0 O 1 I L) */
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const MAX_CODES = 1000;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'max_discount' => 'decimal:2',
            'category_ids' => 'array',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(fn (RaceCouponBatch $b) => $b->prefix = self::normalizePrefix($b->prefix));

        // แก้ชื่อหรือช่วงเวลาของชุด: โค้ดทุกตัวในชุดเปลี่ยนตาม
        static::updated(function (RaceCouponBatch $b) {
            if ($b->wasChanged(['name', 'starts_at', 'expires_at'])) {
                $b->codes()->update($b->only(['name', 'starts_at', 'expires_at']) + ['updated_at' => now()]);
            }
        });
    }

    public static function normalizePrefix(?string $prefix): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $prefix)) ?: 'HR';
    }

    /** เช่น HR1-7KQ4-M9XP แปดตัวสุ่มจาก 31 ตัวอักษร เดาไม่ได้ในทางปฏิบัติ */
    public static function newCode(string $prefix): string
    {
        $part = fn () => implode('', array_map(fn () => self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)], range(1, 4)));

        return self::normalizePrefix($prefix).'-'.$part().'-'.$part();
    }

    public function race(): BelongsTo
    {
        return $this->belongsTo(Race::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function codes(): HasMany
    {
        return $this->hasMany(RaceCoupon::class)->orderBy('serial');
    }

    /** ออกโค้ดเพิ่ม เลขลำดับต่อจากของเดิม @return Collection<int, RaceCoupon> */
    public function issue(int $count): Collection
    {
        $existing = $this->codes()->count();

        if ($count < 1 || $existing + $count > self::MAX_CODES) {
            throw new \InvalidArgumentException('หนึ่งชุดมีได้ 1–'.self::MAX_CODES.' โค้ด');
        }

        return DB::transaction(function () use ($count) {
            $serial = (int) $this->codes()->max('serial');
            $taken = [];
            $codes = collect();

            for ($i = 1; $i <= $count; $i++) {
                do {
                    $code = self::newCode($this->prefix);
                } while (isset($taken[$code]) || RaceCoupon::where('code', $code)->exists());

                $taken[$code] = true;

                $codes->push(RaceCoupon::create([
                    'race_id' => $this->race_id,
                    'race_coupon_batch_id' => $this->id,
                    'serial' => $serial + $i,
                    'code' => $code,
                    'name' => $this->name,
                    'type' => $this->type,
                    'value' => $this->value,
                    'max_discount' => $this->max_discount,
                    'category_ids' => $this->category_ids,
                    'max_uses' => 1,
                    'starts_at' => $this->starts_at,
                    'expires_at' => $this->expires_at,
                    'is_active' => true,
                ]));
            }

            return $codes;
        });
    }

    public function codeCount(): int
    {
        return $this->codes_count ?? $this->codes()->count();
    }

    /** จำนวนโค้ดที่มีใบสมัครถือที่อยู่ (ยืนยันแล้ว หรือรอชำระ/รอเซ็นที่ยังไม่หมดเวลา) */
    public function usedCount(): int
    {
        return RaceEntry::query()->holdingPlace()
            ->whereIn('race_coupon_id', RaceCoupon::where('race_coupon_batch_id', $this->id)->select('id'))
            ->distinct()
            ->count('race_coupon_id');
    }

    public function discountLabel(): string
    {
        return (new RaceCoupon($this->only(['type', 'value', 'max_discount'])))->discountLabel();
    }

    /** ประเภทที่ใช้ได้ เป็นข้อความสั้นสำหรับบัตรและไฟล์ */
    public function categoryLabel(): string
    {
        if (blank($this->category_ids)) {
            return 'ทุกประเภทที่มีค่าสมัคร';
        }

        return RaceCategory::whereIn('id', $this->category_ids)->orderBy('sort_order')->pluck('name')->implode(', ');
    }
}
