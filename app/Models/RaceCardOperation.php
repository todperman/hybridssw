<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** รายการการ์ดจากเครื่องในสนามที่เว็บตัดสินแล้ว หนึ่งแถวต่อหนึ่งรายการ ส่งซ้ำได้คำตอบเดิม */
class RaceCardOperation extends Model
{
    public const UPDATED_AT = null;

    public const APPLIED = 'applied';

    public const REFUSED = 'refused';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['minor' => 'integer', 'done_at' => 'datetime'];
    }

    public function race(): BelongsTo
    {
        return $this->belongsTo(Race::class);
    }

    public function athlete(): BelongsTo
    {
        return $this->belongsTo(RaceAthlete::class, 'race_athlete_id')->withTrashed();
    }
}
