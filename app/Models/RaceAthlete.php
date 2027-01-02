<?php

namespace App\Models;

use App\Enums\Gender;
use App\Rules\ThaiPhone;
use App\Support\RaceAthletePhoto;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * ผู้แข่งหนึ่งคนในใบสมัคร (position 1, 2 ตามลำดับที่กรอก)
 * user_id ว่าง = ยังไม่ผูกบัญชี ผู้แข่งคนนั้นยืนยันเองผ่านลิงก์ claim_token
 * ประเภทเด็ก: ผู้ปกครอง (ผู้สมัคร) ยอมรับกติกาแทน accepted_by_user_id คือผู้ปกครอง ไม่มีลิงก์ยืนยัน
 * ถอนตัวตอนเปลี่ยนประเภท (คู่ → เดี่ยว) = soft delete: ออกจากใบและทุกรายชื่อ แต่แบบยินยอมที่เซ็นไว้ยังเปิดดูได้
 */
class RaceAthlete extends Model
{
    use SoftDeletes;

    /** ลำดับของคนที่ถอนตัวเริ่มที่เลขนี้ ไม่ชนลำดับ 1, 2 ของคนที่ยังแข่ง */
    public const WITHDRAWN_POSITION = 101;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'name_changes' => 'integer',
            'position' => 'integer',
            'birth_date' => 'date',
            'run_5k_minutes' => 'integer',
            'accepted_at' => 'datetime',
            'rules_version' => 'integer',
        ];
    }

    protected function phone(): Attribute
    {
        return Attribute::set(fn ($v) => blank($v) ? $v : ThaiPhone::digits($v));
    }

    protected function emergencyPhone(): Attribute
    {
        return Attribute::set(fn ($v) => blank($v) ? $v : ThaiPhone::digits($v));
    }

    public function cards(): HasMany
    {
        return $this->hasMany(RaceCard::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(RaceEntry::class, 'race_entry_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    /** รูปโปรไฟล์ที่ใช้แสดงบนจอในสนามวันแข่ง */
    public function photoUrl(): ?string
    {
        return RaceAthletePhoto::url($this->photo);
    }

    /** เปลี่ยนชื่อได้อีกกี่ครั้ง (จำนวนครั้งตั้งต่องาน) */
    public function nameChangesLeft(?Race $race = null): int
    {
        $race ??= $this->entry->race;

        return max(0, (int) $race->name_change_limit - (int) $this->name_changes);
    }

    public function genderLabel(): string
    {
        return Gender::labelFor($this->gender) ?? '-';
    }

    public function ageOn(?CarbonInterface $date): ?int
    {
        return $this->birth_date && $date ? (int) floor($this->birth_date->diffInYears($date->copy()->startOfDay(), false)) : null;
    }

    /** ยืนยันข้อมูลและยอมรับกติกาแล้ว ด้วยบัญชีของตัวเอง หรือผู้ปกครองยอมรับแทน (ประเภทเด็ก) */
    public function hasConfirmed(): bool
    {
        return $this->accepted_at !== null && ($this->user_id !== null || $this->accepted_by_user_id !== null);
    }

    /** ผู้ปกครองยอมรับแทนเด็ก (ประเภทเด็ก) ไม่นับผู้แข่งผู้ใหญ่ที่เซ็นเองบนเครื่องของผู้สมัคร */
    public function acceptedByGuardian(): bool
    {
        return $this->user_id === null && $this->accepted_by_user_id !== null && $this->accepted_at !== null
            && (bool) $this->entry?->category?->requiresGuardian();
    }

    /** เซ็นและยอมรับกติกาแล้วบนเครื่องของผู้สมัคร ยังไม่ได้ผูกบัญชีของตัวเอง */
    public function signedInPerson(): bool
    {
        return $this->user_id === null && $this->accepted_at !== null && ! $this->acceptedByGuardian();
    }

    /** แบบยินยอมทุกใบของผู้แข่งคนนี้ ใหม่สุดก่อน */
    public function consents(): HasMany
    {
        return $this->hasMany(RaceConsent::class)->latest('id');
    }

    /** แบบยินยอมใบที่ใช้อยู่ (ใบล่าสุดที่ยังไม่ถูกยกเลิก) */
    public function currentConsent(): ?RaceConsent
    {
        return $this->consents->first(fn (RaceConsent $c) => $c->isActive());
    }

    /**
     * ใครต้องเซ็นแบบของผู้แข่งคนนี้: ประเภทเด็ก ผู้ปกครองเซ็นแทน
     * ประเภทผู้ใหญ่ที่อายุยังไม่ถึง 20 ปี ณ วันที่เซ็น ผู้แข่งและผู้ปกครองเซ็นร่วมกัน นอกนั้นผู้แข่งเซ็นเอง
     */
    public function consentRequirement(?RaceEntry $entry = null): string
    {
        $entry ??= $this->entry;

        return self::requirementFor((bool) $entry->category?->requiresGuardian(), $this->birth_date?->toDateString());
    }

    public static function requirementFor(bool $kidsCategory, ?string $birthDate): string
    {
        if ($kidsCategory) {
            return RaceConsent::GUARDIAN;
        }

        try {
            $age = $birthDate ? (int) floor(Carbon::parse($birthDate)->startOfDay()->diffInYears(now()->startOfDay(), false)) : null;
        } catch (\Throwable) {
            $age = null;
        }

        return $age !== null && $age < RaceConsent::ADULT_AGE ? RaceConsent::SELF_GUARDIAN : RaceConsent::SELF;
    }

    /**
     * เซ็นแบบยินยอมแล้วและยังใช้ได้: ผู้ลงนามครบตามที่ต้องการตอนนี้ และชื่อในแบบตรงกับชื่อผู้แข่งปัจจุบัน
     * (เปลี่ยนชื่อหรือให้คนอื่นแข่งแทน แบบเดิมใช้ไม่ได้ ต้องเซ็นใหม่)
     */
    public function hasValidConsent(?RaceEntry $entry = null): bool
    {
        $consent = $this->currentConsent();

        return $consent !== null
            && $consent->covers($this->consentRequirement($entry))
            && self::nameKey($consent->athlete_name) === self::nameKey($this->fullName());
    }

    /** ชื่อ-นามสกุลแบบเทียบได้ ไม่สนช่องว่างเกินและตัวพิมพ์ */
    public static function nameKey(?string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $name)));
    }

    public static function newClaimToken(): string
    {
        return Str::random(40);
    }

    /** ลิงก์ให้ผู้แข่งคนนี้ยืนยันข้อมูลและยอมรับกติกาเอง */
    public function claimUrl(): ?string
    {
        return $this->claim_token && ! $this->hasConfirmed() ? route('race.athlete', $this->claim_token) : null;
    }

    /** ลิงก์ผูกที่นั่งกับบัญชีของผู้แข่งเอง หลังเซ็นบนเครื่องของผู้สมัครแล้ว (ไม่บังคับ) */
    public function linkUrl(): ?string
    {
        return $this->claim_token && $this->user_id === null ? route('race.athlete', $this->claim_token) : null;
    }
}
