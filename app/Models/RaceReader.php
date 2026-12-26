<?php

namespace App\Models;

use App\Support\RaceCourse;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * เครื่องอ่าน ESP32 หนึ่งตัวของงาน (Reader ID เช่น A1, B1, A2, B2) และจุดในสนามที่ตั้งอยู่
 * เครื่องที่ยังไม่รู้จักถูกเพิ่มให้เองเมื่อส่งข้อมูลเข้ามาครั้งแรก ทีมงานแค่เลือกว่าอยู่จุดไหน
 */
class RaceReader extends Model
{
    public const STALE_SECONDS = 90;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'online' => 'boolean',
            'last_seen_at' => 'datetime',
            'last_hit_at' => 'datetime',
        ];
    }

    public function race(): BelongsTo
    {
        return $this->belongsTo(Race::class);
    }

    public function isOnline(?CarbonInterface $now = null): bool
    {
        return $this->online !== false
            && $this->last_seen_at !== null
            && $this->last_seen_at->gt(($now ?? now())->copy()->subSeconds(self::STALE_SECONDS));
    }

    /**
     * บันทึกว่าเห็นเครื่องอ่านเมื่อไร เพิ่มเครื่องที่ยังไม่รู้จักให้ด้วย
     *
     * @param  array<string, array{seen: ?CarbonInterface, hit?: ?CarbonInterface, online?: ?bool}>  $seen  คีย์คือ Reader ID
     */
    public static function markSeen(Race $race, array $seen): void
    {
        if ($seen === []) {
            return;
        }

        $readers = $race->readers()->whereIn('code', array_map('strval', array_keys($seen)))->get()->keyBy('code');

        foreach ($seen as $code => $s) {
            $reader = $readers->get($code) ?? static::firstOrNew(
                ['race_id' => $race->id, 'code' => (string) $code],
                ['checkpoint' => RaceCourse::guessPoint($race, (string) $code)],
            );

            // ข้อมูลที่ค้างคิวมาถึงทีหลังได้ ไม่ถอยเวลาล่าสุดกลับ
            foreach (['last_seen_at' => $s['seen'] ?? null, 'last_hit_at' => $s['hit'] ?? null] as $column => $at) {
                if ($at && (! $reader->{$column} || $reader->{$column}->lt($at->copy()->startOfSecond()))) {
                    $reader->{$column} = $at;
                }
            }

            if (array_key_exists('online', $s)) {
                $reader->online = $s['online'];
            }

            if ($reader->isDirty() || ! $reader->exists) {
                $reader->save();
            }
        }
    }
}
