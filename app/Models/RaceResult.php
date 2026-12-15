<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ผลทางการของใบสมัครหนึ่งใบ ที่ Race server คำนวณแล้วส่งมา */
class RaceResult extends Model
{
    public const STATUSES = ['finished', 'dnf', 'dsq', 'dns'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'splits' => 'array',
            'total_ms' => 'integer',
            'penalty_ms' => 'integer',
            'rank_category' => 'integer',
            'rank_age_group' => 'integer',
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
}
