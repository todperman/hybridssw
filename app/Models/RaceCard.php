<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * การ์ด BLE ที่ลงทะเบียนให้ผู้แข่งหนึ่งคน Minor คือคีย์เดียวที่ผูกสัญญาณกับชื่อและ BIB
 * แถวที่ released_at ว่างคือการ์ดที่ถืออยู่ แถวอื่นเก็บเป็นประวัติ
 */
class RaceCard extends Model
{
    /** Minor ของ iBeacon เป็นเลข 16 บิต */
    public const MINOR_MAX = 65535;

    public const RETURNED = 'returned';

    public const REPLACED = 'replaced';

    /** ลงผิดคน: เวลาที่การ์ดใบนี้อ่านไว้ไม่เคยเป็นของคนนี้ */
    public const MISTAKE = 'mistake';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'minor' => 'integer',
            'major' => 'integer',
            'registered_at' => 'datetime',
            'verified_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function race(): BelongsTo
    {
        return $this->belongsTo(Race::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(RaceEntry::class, 'race_entry_id');
    }

    public function athlete(): BelongsTo
    {
        return $this->belongsTo(RaceAthlete::class, 'race_athlete_id');
    }

    public function scopeHeld(Builder $query): Builder
    {
        return $query->whereNull('released_at');
    }
}
