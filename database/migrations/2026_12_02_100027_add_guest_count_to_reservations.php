<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ผู้ติดตามที่ไม่มีบัญชี: ผู้จองระบุว่ามากี่คน คนที่ไม่ได้เพิ่มเป็นสมาชิกนับเป็นผู้ติดตาม
 * ราคาและส่วนแบ่งคิดจากจำนวนคนทั้งหมด (สมาชิก + ผู้ติดตาม)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->unsignedTinyInteger('guest_count')->default(0)->after('hours');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', fn (Blueprint $table) => $table->dropColumn('guest_count'));
    }
};
