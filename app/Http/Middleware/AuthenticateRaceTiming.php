<?php

namespace App\Http\Middleware;

use App\Models\RaceTimingToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ตรวจโทเคนของ Race server (Authorization: Bearer hrt_...) แล้วผูกงานแข่งของโทเคนไว้กับคำขอ
 * โทเคนหนึ่งใบใช้ได้กับงานเดียว ไม่ต้องระบุงานใน URL
 */
class AuthenticateRaceTiming
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = RaceTimingToken::findActive($request->bearerToken());

        if (! $token || ! $token->race) {
            return response()->json([
                'code' => 'invalid_token',
                'message' => 'โทเคนไม่ถูกต้องหรือถูกยกเลิกแล้ว สร้างใหม่ได้ในหลังบ้าน หน้างานแข่ง → ระบบจับเวลา',
            ], 401, ['WWW-Authenticate' => 'Bearer realm="race-timing"']);
        }

        // บันทึกเวลาใช้งานล่าสุดไม่เกินนาทีละครั้ง (Race server ยิงถี่ทุกไม่กี่วินาที)
        if (! $token->last_used_at || $token->last_used_at->lt(now()->subMinute()) || $token->last_ip !== $request->ip()) {
            $token->forceFill(['last_used_at' => now(), 'last_ip' => $request->ip()])->saveQuietly();
        }

        $request->attributes->set('raceTimingToken', $token);

        return $next($request);
    }
}
