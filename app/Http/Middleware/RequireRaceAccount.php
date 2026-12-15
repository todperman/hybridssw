<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * หน้าสมัครแข่งต้องมีบัญชีก่อน
 * ผู้มาใหม่ส่วนใหญ่ยังไม่มีบัญชี จึงพาไปหน้าสร้างบัญชีนักกีฬา (ไม่ใช่หน้าเข้าสู่ระบบ) และจำหน้าเดิมไว้ให้กลับมา
 */
class RequireRaceAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()) {
            return redirect()->guest(route('race.signup'));
        }

        return $next($request);
    }
}
