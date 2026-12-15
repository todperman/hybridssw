<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** เวลาผ่านประตูหนึ่งครั้งจาก Race server (เก็บละเอียดถึงมิลลิวินาที) */
class RacePassing extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'passed_at' => 'datetime',
            'created_at' => 'datetime',
            'rssi' => 'integer',
        ];
    }

    public function race(): BelongsTo
    {
        return $this->belongsTo(Race::class);
    }
}
