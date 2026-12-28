<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** กติกาจับเวลาที่ปรับได้ตอนซ้อม (หลังบ้าน แท็บเครื่องอ่านและสถานี) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('races', function (Blueprint $table) {
            // ทีมคู่ผ่านจุดเมื่อเห็นการ์ดทั้งสองใบห่างกันไม่เกินกี่วินาที
            $table->unsignedSmallInteger('pair_gap_seconds')->default(60)->after('card_numbers');
            // ใช้เมื่อมีจุดนับรอบวิ่ง: วิ่งกี่รอบก่อนเข้าสถานี และกี่รอบหลังสถานีสุดท้ายจึงจบ (0 = จบเมื่อออกจากสถานีสุดท้าย)
            $table->unsignedTinyInteger('run_laps')->default(5)->after('pair_gap_seconds');
            $table->unsignedTinyInteger('finish_laps')->default(5)->after('run_laps');
        });
    }

    public function down(): void
    {
        Schema::table('races', fn (Blueprint $table) => $table->dropColumn(['pair_gap_seconds', 'run_laps', 'finish_laps']));
    }
};
