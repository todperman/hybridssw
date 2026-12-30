<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * สวิตช์รายสาขา: เปิดให้สมาชิกทุกคนจองแบบไม่มี Trainer ได้ (ปิด = ต้องมีสิทธิ์เข้าใช้เองรายคนตามเดิม)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('allow_no_trainer')->default(false)->after('max_booking_hours');
        });
    }

    public function down(): void
    {
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn('allow_no_trainer'));
    }
};
