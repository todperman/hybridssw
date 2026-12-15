<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ระยะวิ่งก่อนแต่ละสถานี (รูปแบบเต็ม 1,000 ม. · แบบครึ่ง 500 ม.) และงานนี้แจกเสื้อหรือไม่
 * ไม่แจกเสื้อ = ไม่ถามไซซ์ตอนสมัคร และซ่อนเรื่องเสื้อในหน้างาน
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('races', function (Blueprint $table) {
            $table->unsignedSmallInteger('run_distance_m')->default(1000)->after('min_age');
            $table->boolean('gives_shirt')->default(true)->after('run_distance_m');
        });
    }

    public function down(): void
    {
        Schema::table('races', function (Blueprint $table) {
            $table->dropColumn(['run_distance_m', 'gives_shirt']);
        });
    }
};
