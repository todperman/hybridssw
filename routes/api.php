<?php

use App\Http\Controllers\Api\RaceTimingController;
use Illuminate\Support\Facades\Route;

/*
 * API ของ Race server (ระบบจับเวลาวันแข่ง) เอกสารอยู่ที่ docs/race-timing-api.md
 * ทุกเส้นใช้ Authorization: Bearer <โทเคนของงาน> และส่งกลับเป็น JSON
 * ใช้แค่ GET กับ POST เพราะ IIS ที่ติดตั้ง WebDAV มักปฏิเสธ PUT/DELETE
 */
Route::prefix('race-timing/v1')
    ->middleware(['race.timing', 'throttle:race-timing'])
    ->name('race-timing.')
    ->controller(RaceTimingController::class)
    ->group(function () {
        Route::get('race', 'race')->name('race');
        Route::get('start-list', 'startList')->name('start-list');
        Route::get('tags', 'tags')->name('tags');
        Route::get('sync', 'sync')->name('sync');
        Route::get('passings', 'recordedPassings')->name('passings.index');
        Route::post('cards', 'cards')->name('cards');
        Route::post('hits', 'hits')->name('hits');
        Route::post('passings', 'passings')->name('passings');
        Route::post('results', 'results')->name('results');
        Route::post('heartbeat', 'heartbeat')->name('heartbeat');
    });
