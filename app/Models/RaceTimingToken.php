<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * โทเคนของ Race server (ระบบจับเวลา) หนึ่งงานมีได้หลายใบ เช่นเครื่องหลักและเครื่องสำรอง
 * เก็บแค่ SHA-256 ของโทเคน ตัวจริงแสดงครั้งเดียวตอนสร้างในหลังบ้าน
 */
class RaceTimingToken extends Model
{
    public const PREFIX = 'hrt_';

    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'last_status' => 'array',
            'last_status_at' => 'datetime',
            'registry_pulled_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function race(): BelongsTo
    {
        return $this->belongsTo(Race::class);
    }

    /**
     * สร้างโทเคนใหม่ คืนทั้งแถวและตัวโทเคนจริง (ตัวจริงไม่ถูกเก็บ)
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(Race $race, string $name, ?User $by = null): array
    {
        $plain = self::PREFIX.Str::random(40);

        $token = $race->timingTokens()->create([
            'name' => $name,
            'token_hash' => self::hash($plain),
            'token_hint' => substr($plain, -4),
            'created_by_user_id' => $by?->id,
        ]);

        return [$token, $plain];
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    public static function findActive(?string $plain): ?self
    {
        if (blank($plain) || ! str_starts_with($plain, self::PREFIX)) {
            return null;
        }

        return static::query()->with('race')->where('token_hash', self::hash($plain))->whereNull('revoked_at')->first();
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }
}
