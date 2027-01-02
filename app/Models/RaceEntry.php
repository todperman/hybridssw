<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Enums\RaceEntryStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * ใบสมัครหนึ่งใบ = หนึ่งทีม (ประเภทเดี่ยวคือทีมหนึ่งคน)
 *
 * user_id คือบัญชีที่สมัครและชำระเงิน (ผู้สมัคร) ซึ่งอาจลงแข่งเองหรือสมัครให้คนอื่นก็ได้
 * ผู้แข่งแต่ละคนอยู่ใน race_athletes คนที่ยังไม่ผูกบัญชีได้ลิงก์ claim_token ของตัวเอง
 * ไปยืนยันข้อมูลและยอมรับกติกาด้วยตนเอง
 */
class RaceEntry extends Model
{
    public const SOURCE_ONLINE = 'online';

    public const SOURCE_ADMIN = 'admin';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => RaceEntryStatus::class,
            'base_price' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'amount' => 'decimal:2',
            'hold_expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'checked_in_at' => 'datetime',
        ];
    }

    public function race(): BelongsTo
    {
        return $this->belongsTo(Race::class)->withTrashed();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(RaceCategory::class, 'race_category_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(RaceCoupon::class, 'race_coupon_id');
    }

    /** กลุ่มอายุของใบนี้จากวันเกิดของผู้แข่ง ณ วันแข่ง ตามช่วงอายุและกติกาอายุทีมของงาน (ประเภทที่ไม่แยกกลุ่ม = null) */
    public function computeAgeGroup(): ?string
    {
        if (! $this->category?->age_grouped) {
            return null;
        }

        $day = $this->race->event_starts_at ?? now();

        return $this->race->ageGroupFor($this->race->teamAgeFor($this->athletes->map(fn (RaceAthlete $a) => $a->ageOn($day))->all()));
    }

    public function refreshAgeGroup(): void
    {
        $group = $this->computeAgeGroup();

        if ($group !== $this->age_group) {
            $this->forceFill(['age_group' => $group])->saveQuietly();
        }
    }

    /** เช่น "30–39 ปี" */
    public function ageGroupText(): ?string
    {
        return Race::ageGroupText($this->age_group);
    }

    public function athletes(): HasMany
    {
        return $this->hasMany(RaceAthlete::class)->orderBy('position');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(RacePayment::class);
    }

    public function cards(): HasMany
    {
        return $this->hasMany(RaceCard::class);
    }

    /** การ์ดที่ผู้แข่งในใบนี้ถืออยู่ */
    public function heldCards(): HasMany
    {
        return $this->cards()->whereNull('released_at');
    }

    /** BIB ที่แสดงและพิมพ์: เลข 3 หลัก เช่น 001 (BIB ที่ไม่ใช่ตัวเลขล้วนแสดงตามเดิม) */
    public function bibLabel(): ?string
    {
        return self::formatBib($this->bib);
    }

    public static function formatBib(?string $bib): ?string
    {
        if (blank($bib)) {
            return null;
        }

        return ctype_digit($bib) ? str_pad((string) (int) $bib, 3, '0', STR_PAD_LEFT) : $bib;
    }

    /** ค่าที่ใช้เทียบและเก็บ: "007" กับ "7" คือ BIB เดียวกัน */
    public static function bibKey(?string $bib): string
    {
        $bib = trim((string) $bib);

        return ctype_digit($bib) ? (string) (int) $bib : $bib;
    }

    public function auditLogs(): MorphMany
    {
        return $this->morphMany(AuditLog::class, 'subject')->latest('id');
    }

    public static function newReference(Race $race): string
    {
        // ไม่ใช้ตัวที่อ่านสับสนกันง่าย (0/O, 1/I/L) เพราะผู้สมัครต้องอ่านเลขให้ทีมงานฟัง
        do {
            $code = 'HR'.$race->edition.'-'.collect(range(1, 5))->map(fn () => '23456789ABCDEFGHJKMNPQRSTUVWXYZ'[random_int(0, 30)])->implode('');
        } while (static::where('reference', $code)->exists());

        return $code;
    }

    public function captain(): ?RaceAthlete
    {
        return $this->athletes->firstWhere('position', 1);
    }

    public function partner(): ?RaceAthlete
    {
        return $this->athletes->firstWhere('position', 2);
    }

    /** ชื่อผู้แข่งทุกคนในใบ เช่น "สมชาย ใจดี & สมหญิง รักดี" (ไม่ใช้ชื่อทีมแทนชื่อคน) */
    public function athleteNames(string $glue = ' & '): string
    {
        return $this->athletes->sortBy('position')->map(fn (RaceAthlete $a) => $a->fullName())->filter()->implode($glue) ?: $this->reference;
    }

    /** ชื่อต้นของทุกคน เช่น "สมชาย & สมหญิง" ใช้ที่ที่ชื่อเต็มยาวเกิน */
    public function firstNames(string $glue = ' & '): string
    {
        return $this->athletes->sortBy('position')->map(fn (RaceAthlete $a) => trim((string) $a->first_name))->filter()->implode($glue) ?: $this->reference;
    }

    /** ชื่อตัวใหญ่บนจอในสนาม: ชื่อทีม ถ้าไม่ได้ตั้งไว้ คู่ใช้ชื่อต้นสองคน เดี่ยวใช้ชื่อเต็ม */
    public function screenName(): string
    {
        return $this->team_name ?: ($this->athletes->count() > 1 ? $this->firstNames() : $this->athleteNames());
    }

    /** บรรทัดรองใต้ชื่อบนจอ: มีชื่อทีมแล้วบอกว่าใครอยู่ในทีม คู่ที่ไม่มีชื่อทีมบอกชื่อเต็ม เดี่ยวไม่ต้องซ้ำ */
    public function screenPeople(bool $full = false): ?string
    {
        return match (true) {
            filled($this->team_name) => $full ? $this->athleteNames() : $this->firstNames(),
            $this->athletes->count() > 1 => $this->athleteNames(),
            default => null,
        };
    }

    /** ชื่อที่ใช้เรียกใบสมัคร: ชื่อทีม (ถ้ามี) ตามด้วยชื่อผู้แข่งทุกคน */
    public function displayName(): string
    {
        return $this->team_name ? $this->team_name.' ('.$this->athleteNames().')' : $this->athleteNames();
    }

    /** ผู้สมัครลงแข่งเองในใบนี้หรือไม่ (ไม่ใช่สมัครให้คนอื่นอย่างเดียว) */
    public function registrantRaces(): bool
    {
        return $this->athletes->contains(fn (RaceAthlete $a) => $a->user_id !== null && $a->user_id === $this->user_id);
    }

    /** ผู้แข่งที่ยังไม่ได้ยืนยันข้อมูลและยอมรับกติกาด้วยตนเอง */
    public function unconfirmedAthletes()
    {
        return $this->athletes->sortBy('position')->reject(fn (RaceAthlete $a) => $a->hasConfirmed())->values();
    }

    public function isPending(): bool
    {
        return $this->status === RaceEntryStatus::PendingPayment;
    }

    public function isConfirmed(): bool
    {
        return $this->status === RaceEntryStatus::Confirmed;
    }

    /** ยังถือที่อยู่หรือไม่ (ยืนยันแล้ว หรือรอชำระที่ยังไม่หมดเวลา) */
    public function holdsPlace(): bool
    {
        return $this->isConfirmed() || ($this->isPending() && $this->hold_expires_at?->isFuture());
    }

    /** ใบที่ยังถือที่อยู่ (เงื่อนไขเดียวกับ holdsPlace ในรูปคำค้น) ใช้นับโค้ดส่วนลดที่ถูกใช้ */
    public function scopeHoldingPlace(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('status', RaceEntryStatus::Confirmed->value)
            ->orWhere(fn (Builder $q) => $q->where('status', RaceEntryStatus::PendingPayment->value)->where('hold_expires_at', '>', now())));
    }

    /** ชำระได้เมื่อยังกันที่อยู่ และผู้แข่งทุกคนเซ็นแบบรับทราบความเสี่ยงครบแล้ว */
    public function canPayNow(): bool
    {
        return $this->isPending() && $this->hold_expires_at?->isFuture() && (float) $this->amount > 0 && $this->consentsComplete();
    }

    /** ผู้แข่งทุกคนในใบเซ็นแบบยินยอมครบ (งานที่ไม่ได้ตั้งแบบยินยอมถือว่าครบ) */
    public function consentsComplete(): bool
    {
        return ! $this->race->consentEnabled() || $this->unsignedAthletes()->isEmpty();
    }

    /** ผู้แข่งที่ยังไม่ได้เซ็นแบบยินยอม หรือแบบที่เซ็นใช้ไม่ได้แล้ว */
    public function unsignedAthletes()
    {
        if (! $this->race->consentEnabled()) {
            return collect();
        }

        return $this->athletes->sortBy('position')->reject(fn (RaceAthlete $a) => $a->hasValidConsent($this))->values();
    }

    /** ยังรอชำระ แต่ต้องรอผู้แข่งเซ็นแบบให้ครบก่อน */
    public function awaitingConsent(): bool
    {
        return $this->isPending() && ! $this->consentsComplete();
    }

    public function paidPayment(): ?RacePayment
    {
        return $this->payments->first(fn (RacePayment $p) => $p->status === PaymentStatus::Succeeded && ! $p->needs_review);
    }

    /** ส่วนต่างที่ยังไม่ได้คืน: เปลี่ยนเป็นประเภทที่ถูกกว่าแล้ว ยอดของใบจึงต่ำกว่าที่ชำระมา */
    public function refundDue(): float
    {
        $paid = $this->isConfirmed() ? $this->paidPayment() : null;

        return $paid && ! $paid->isRefunded() ? max(0, round((float) $paid->amount - (float) $this->amount, 2)) : 0.0;
    }

    /** เงื่อนไขเดียวกับ refundDue() > 0 ในรูปคำค้น */
    public function scopeOwedRefund(Builder $query): Builder
    {
        return $query->where('status', RaceEntryStatus::Confirmed->value)
            ->whereHas('payments', fn (Builder $p) => $p->where('status', PaymentStatus::Succeeded->value)
                ->where('needs_review', false)
                ->whereNull('refunded_at')
                ->whereColumn('race_payments.amount', '>', 'race_entries.amount'));
    }

    public function isOwnedBy(?User $user): bool
    {
        return $user !== null && $this->user_id === $user->id;
    }

    /** ผู้สมัคร ผู้แข่งที่ผูกบัญชีแล้ว และทีมงานหลังบ้าน เปิดหน้าใบสมัครได้ */
    public function isVisibleTo(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $this->isOwnedBy($user)
            || $this->athletes->contains(fn (RaceAthlete $a) => $a->user_id === $user->id)
            || ($user->is_active && $user->role?->canAccessAdminPanel());
    }

    public function canEditDetails(): bool
    {
        return in_array($this->status, [RaceEntryStatus::PendingPayment, RaceEntryStatus::Confirmed], true)
            && $this->race->canEditDetails();
    }

    public function url(): string
    {
        return route('race.entry', $this->reference);
    }

    public function priceLabel(): string
    {
        return $this->category->name.($this->price_tier ? ' · '.$this->price_tier : '');
    }
}
