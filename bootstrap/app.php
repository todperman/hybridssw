<?php

use App\Http\Controllers\PublicMediaController;
use App\Http\Middleware\AuthenticateRaceTiming;
use App\Http\Middleware\RequireRaceAccount;
use App\Support\PublicMedia;
use App\Support\RaceInvite;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // รูปที่อัปโหลด (/media/...) ตอนที่เซิร์ฟเวอร์ยังไม่มีลิงก์ public/media ไม่ผ่าน middleware กลุ่ม web
        // จะได้ไม่เปิดเซสชันและไม่ส่งคุกกี้กับทุกรูป ดู App\Support\PublicMedia
        then: function () {
            Route::get(PublicMedia::PREFIX.'/{path}', PublicMediaController::class)
                ->where('path', '.*')
                ->name('media');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Omise เรียก webhook จากเซิร์ฟเวอร์ของเขาเอง ไม่มี CSRF token
        // ปลอดภัยเพราะตัวรับไม่เชื่อ payload เลย ดึงผลจาก Omise ด้วย secret key มาตรวจทุกครั้ง
        $middleware->validateCsrfTokens(except: ['webhooks/omise']);

        // หน้าสมัครแข่งต้องมีบัญชี คนที่ยังไม่ล็อกอินไปหน้าสร้างบัญชีนักกีฬา (มีลิงก์ไปเข้าสู่ระบบ) แล้วกลับมาที่เดิม
        // alias() แทนที่ชุดเดิมทั้งหมด ต้องใส่ทุกตัวในครั้งเดียว
        // race.timing: Race server ของวันแข่งเรียก /api/race-timing/v1/* ด้วยโทเคนของงาน
        $middleware->alias([
            'race.account' => RequireRaceAccount::class,
            'race.timing' => AuthenticateRaceTiming::class,
        ]);

        // ลิงก์ชวนผู้แข่ง (คู่) ส่วนใหญ่ยังไม่มีบัญชี ไปหน้าสร้างบัญชีนักกีฬาแทนหน้าเข้าสู่ระบบของยิม
        $middleware->redirectGuestsTo(fn (Request $request) => RaceInvite::guestRedirect($request));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API ตอบ JSON เสมอ แม้ฝั่งเรียกลืมส่ง Accept: application/json
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        /*
         * หน้าที่เปิดค้างไว้นานจนเซสชันหมดอายุ แล้วกดส่งฟอร์ม จะเจอหน้า 419 PAGE EXPIRED เปล่าๆ
         * ซึ่งผู้ใช้ไม่รู้ว่าต้องทำอะไรต่อ โยนกลับไปหน้าเดิมพร้อมบอกให้ลองใหม่แทน
         */
        $exceptions->render(function (TokenMismatchException $e, Request $request) {
            if ($request->expectsJson()) {
                return null;
            }

            return redirect()
                ->back()
                ->withInput($request->except(['password', 'password_confirmation']))
                ->with('status', 'หน้านี้เปิดค้างไว้นานจนหมดอายุ กรุณากดส่งอีกครั้ง');
        });
    })->create();
