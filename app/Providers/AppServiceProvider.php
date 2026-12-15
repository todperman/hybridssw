<?php

namespace App\Providers;

use App\Support\MailSettings;
use App\Support\PaymentSettings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // ค่าที่ตั้งในหลังบ้าน (ช่องทางชำระ คีย์ Omise) ทับค่าใน .env
        // ตอนยังไม่ได้ migrate (ติดตั้งครั้งแรก) ตารางยังไม่มี ข้ามไปใช้ .env
        try {
            PaymentSettings::apply();
            MailSettings::apply();
        } catch (\Throwable) {
            // ใช้ค่าจาก .env ตามเดิม
        }

        // Race server ส่งเป็นชุดทุก 1–2 วินาที นาทีละ 600 ครั้งเผื่อส่งย้อนคิวหลังเน็ตกลับมา
        RateLimiter::for('race-timing', fn (Request $request) => Limit::perMinute(600)
            ->by('race-timing:'.sha1((string) ($request->bearerToken() ?: $request->ip()))));
    }
}
