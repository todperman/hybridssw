<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ใช้การ์ดวน: คนที่เข้าเส้นชัยแล้วส่งการ์ดต่อให้คนรอบถัดไปในวันเดียวกัน
 *
 * - race_cards.counts_from_at: นับเวลาให้คนนี้ตั้งแต่เมื่อไร เมื่อลงทะเบียนช้ากว่าตอนออกตัวจริง
 *   (ว่าง = ตั้งแต่ลงทะเบียน) เจ้าหน้าที่เลือกจากเวลาที่เครื่องอ่านเห็นการ์ดที่จุดออกตัว ระบบไม่เดาเอง
 * - races.card_numbers: เลขการ์ดที่มีทั้งหมด เช่น "1-60, 101-120" ใช้บอกว่าเหลือพร้อมแจกกี่ใบและจับเลขที่พิมพ์ผิด
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('race_cards', function (Blueprint $table) {
            $table->dateTime('counts_from_at')->nullable()->after('registered_at');
        });

        Schema::table('races', function (Blueprint $table) {
            $table->string('card_numbers', 200)->nullable()->after('timing_from_at');
        });
    }

    public function down(): void
    {
        Schema::table('races', fn (Blueprint $table) => $table->dropColumn('card_numbers'));
        Schema::table('race_cards', fn (Blueprint $table) => $table->dropColumn('counts_from_at'));
    }
};
