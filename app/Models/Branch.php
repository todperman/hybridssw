<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Branch extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'code',
        'name',
        'phone',
        'address',
        'timezone',
        'max_group_size',
        'pricing',
        'payout',
        'max_trainees',
        'booking_window_days',
        'max_booking_hours',
        'allow_no_trainer',
        'payment_instructions',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'max_group_size' => 'integer',
            'pricing' => 'array',
            'payout' => 'array',
            'max_trainees' => 'integer',
            'booking_window_days' => 'integer',
            'max_booking_hours' => 'integer',
            'allow_no_trainer' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** ตารางราคาของสาขา ไม่ตั้งเองใช้ค่าตั้งต้นจาก config */
    public function priceTable(): \App\Support\PriceTable
    {
        return \App\Support\PriceTable::for($this);
    }

    /** คำอธิบายสั้นว่าใครจองแบบไม่มี Trainer ได้ ใช้ในกล่องราคา หน้าบริการ และคู่มือ */
    public function noTrainerHint(): string
    {
        return $this->allow_no_trainer ? 'เข้าใช้ยิมเอง สมาชิกทุกคนเลือกได้' : 'เฉพาะสมาชิกที่ได้รับสิทธิ์เข้าใช้เอง';
    }

    /** ตารางส่วนแบ่ง Trainer/Facility ของสาขานี้ (ไม่ตั้งใช้ค่าตั้งต้นจาก config) */
    public function payoutTable(): \App\Support\PayoutTable
    {
        return \App\Support\PayoutTable::for($this);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function trainers(): HasMany
    {
        return $this->hasMany(Trainer::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(Member::class);
    }

    public function scheduleTemplates(): HasMany
    {
        return $this->hasMany(ScheduleTemplate::class);
    }

    public function scheduleExceptions(): HasMany
    {
        return $this->hasMany(ScheduleException::class);
    }

    public function memberGroups(): HasMany
    {
        return $this->hasMany(MemberGroup::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
