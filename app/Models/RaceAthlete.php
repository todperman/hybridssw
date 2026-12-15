<?php

namespace App\Models;

use App\Enums\Gender;
use App\Rules\ThaiPhone;
use App\Support\RaceAthletePhoto;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * ผู้แข่งหนึ่งคนในใบสมัคร (position 1, 2 ตามลำดับที่กรอก)
 * user_id ว่าง = ยังไม่ผูกบัญชี ผู้แข่งคนนั้นยืนยันเองผ่านลิงก์ claim_token
 * ประเภทเด็ก: ผู้ปกครอง (ผู้สมัคร) ยอมรับกติกาแทน accepted_by_user_id คือผู้ปกครอง ไม่มีลิงก์ยืนยัน
 */
class RaceAthlete extends Model
{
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

    public function acceptedByGuardian(): bool
    {
        return $this->user_id === null && $this->accepted_by_user_id !== null && $this->accepted_at !== null;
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
}
