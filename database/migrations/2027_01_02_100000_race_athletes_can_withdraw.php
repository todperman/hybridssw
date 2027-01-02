<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ผู้แข่งที่ถอนตัวตอนเปลี่ยนประเภท (คู่ → เดี่ยว) ออกจากใบ แต่ข้อมูลและแบบยินยอมที่เซ็นไว้ยังอยู่ */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('race_athletes', fn (Blueprint $table) => $table->softDeletes());
    }

    public function down(): void
    {
        Schema::table('race_athletes', fn (Blueprint $table) => $table->dropSoftDeletes());
    }
};
