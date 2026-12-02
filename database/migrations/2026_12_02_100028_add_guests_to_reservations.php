<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ชื่อเล่นและเบอร์ของผู้ติดตามแต่ละคน [{name, phone}] ผู้จองกรอกตอนจอง ไว้ติดต่อและกรณีฉุกเฉิน */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->json('guests')->nullable()->after('guest_count');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', fn (Blueprint $table) => $table->dropColumn('guests'));
    }
};
