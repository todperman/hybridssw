<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * เวลาวิ่ง 5 กม. ปกติของผู้แข่ง (race pace) เป็นนาที กรอกตอนสมัคร (เจ้าของงาน 15 ธ.ค. 2569)
 * ผู้ใหญ่ต้องกรอก เด็กไม่บังคับ ใบที่สมัครก่อนหน้านี้ยังว่าง ผู้แข่งเติมเองได้ในหน้าใบสมัคร
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('race_athletes', function (Blueprint $table) {
            $table->unsignedSmallInteger('run_5k_minutes')->nullable()->after('shirt_size');
        });
    }

    public function down(): void
    {
        Schema::table('race_athletes', fn (Blueprint $table) => $table->dropColumn('run_5k_minutes'));
    }
};
