<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Enums\RaceApplicationKind;
use App\Enums\RaceApplicationStatus;
use App\Support\PublicMedia;
use App\Support\RaceAthletePhoto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * ใบสมัครช่างภาพหรือร้านค้าในงานแข่ง หนึ่งบัญชีมีใบที่ยังไม่จบได้หนึ่งใบต่อประเภทต่องาน
 *
 * ทีมงานพิจารณาทุกใบ อนุมัติแล้วถ้ามีค่าธรรมเนียมต้องชำระภายใน pay_by ไม่มีค่าธรรมเนียมยืนยันทันที
 * ชื่อแพ็กเกจและราคาเก็บไว้ ณ วันสมัคร แก้แพ็กเกจในหลังบ้านภายหลังไม่กระทบใบเดิม
 */
class RaceApplication extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'kind' => RaceApplicationKind::class,
            'status' => RaceApplicationStatus::class,
            'units' => 'integer',
            'unit_price' => 'decimal:2',
            'amount' => 'decimal:2',
            'details' => 'array',
            'gallery' => 'array',
            'terms_version' => 'integer',
            'accepted_terms_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'pay_by' => 'datetime',
            'confirmed_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function race(): BelongsTo
    {
        return $this->belongsTo(Race::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(RaceApplicationPayment::class);
    }

    public function auditLogs(): MorphMany
    {
        return $this->morphMany(AuditLog::class, 'subject')->latest('id');
    }

    public static function newReference(Race $race, RaceApplicationKind $kind): string
    {
        // ไม่ใช้ตัวที่อ่านสับสนกันง่าย (0/O, 1/I/L) เหมือนเลขใบสมัครผู้แข่ง
        do {
            $code = $kind->prefix().$race->edition.'-'.collect(range(1, 5))->map(fn () => '23456789ABCDEFGHJKMNPQRSTUVWXYZ'[random_int(0, 30)])->implode('');
        } while (static::where('reference', $code)->exists());

        return $code;
    }

    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    /** ชื่อร้าน (ร้านค้า) หรือชื่อช่างภาพ */
    public function displayName(): string
    {
        return $this->kind === RaceApplicationKind::Vendor && filled($this->business_name) ? $this->business_name : $this->fullName();
    }

    public function url(): string
    {
        return route('race.application', $this->reference);
    }

    public function isOwnedBy(?User $user): bool
    {
        return $user !== null && $this->user_id === $user->id;
    }

    public function isFree(): bool
    {
        return (float) $this->amount <= 0;
    }

    /**
     * ผู้สมัครเห็นยอดเงินได้ไหม: ร้านค้าในงานที่ยังไม่เปิดเผยราคาบูธ เห็นยอดเมื่อทีมงานอนุมัติแล้วเท่านั้น
     * (ยอดตอนสมัครคำนวณจากราคาตั้งต้นหลังบ้าน ทีมงานแก้ได้ตอนอนุมัติ)
     */
    public function showsAmount(): bool
    {
        return $this->kind !== RaceApplicationKind::Vendor
            || $this->race->showsBoothPrices()
            || $this->pay_by !== null
            || $this->confirmed_at !== null
            || in_array($this->status, [RaceApplicationStatus::Approved, RaceApplicationStatus::Confirmed, RaceApplicationStatus::Expired], true);
    }

    public function isConfirmed(): bool
    {
        return $this->status === RaceApplicationStatus::Confirmed;
    }

    public function isOpen(): bool
    {
        return in_array($this->status->value, RaceApplicationStatus::open(), true);
    }

    /** อนุมัติแล้ว ยังไม่เลยกำหนด และมียอดต้องชำระ */
    public function canPayNow(): bool
    {
        return $this->status === RaceApplicationStatus::Approved && ! $this->isFree() && $this->pay_by?->isFuture();
    }

    public function paidPayment(): ?RaceApplicationPayment
    {
        return $this->payments->where('status', PaymentStatus::Succeeded)->sortByDesc('id')->first();
    }

    public function detail(string $key, mixed $default = null): mixed
    {
        return data_get($this->details, $key, $default);
    }

    public function photoUrl(): ?string
    {
        return RaceAthletePhoto::url($this->photo);
    }

    /** @return array<int, string> */
    public function galleryUrls(): array
    {
        return collect($this->gallery ?? [])->map(fn ($p) => PublicMedia::url($p))->filter()->values()->all();
    }

    /** "บูธพร้อมไฟฟ้า × 2" */
    public function packageLabel(): ?string
    {
        if (blank($this->package_name)) {
            return null;
        }

        return $this->package_name.($this->units > 1 ? ' × '.$this->units : '');
    }

    /** ใบนี้ยืนยันแล้วและแสดงบัตรได้ */
    public function hasPass(): bool
    {
        return $this->isConfirmed();
    }

    /** ขั้นตอนของใบนี้ สำหรับแถบความคืบหน้าในหน้าใบสมัครและอีเมล */
    public function progress(): array
    {
        $s = $this->status;
        $reviewed = ! in_array($s, [RaceApplicationStatus::Submitted, RaceApplicationStatus::Waitlisted], true);
        $state = fn (bool $done, bool $now) => $done ? 'done' : ($now ? 'now' : 'todo');
        $confirmed = $s === RaceApplicationStatus::Confirmed;
        $fee = ! $this->isFree();

        return array_values(array_filter([
            ['label' => 'ส่งใบสมัคร', 'state' => 'done'],
            ['label' => $s === RaceApplicationStatus::Waitlisted ? 'รายชื่อสำรอง' : 'ทีมงานพิจารณา', 'state' => $state($reviewed, ! $reviewed)],
            $fee ? ['label' => 'ชำระ'.$this->kind->feeName(), 'state' => $state($confirmed, $s === RaceApplicationStatus::Approved)] : null,
            ['label' => 'รับ'.$this->kind->passName(), 'state' => $confirmed ? 'done' : 'todo'],
        ]));
    }
}
