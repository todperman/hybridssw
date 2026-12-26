<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** การ์ดที่เครื่องอ่านโต๊ะลงทะเบียนเห็นล่าสุด หนึ่งแถวต่อเครื่องต่อการ์ด เขียนทับไปเรื่อย ๆ */
class RaceCardSighting extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'minor' => 'integer',
            'rssi' => 'integer',
            'seen_at' => 'datetime',
        ];
    }
}
