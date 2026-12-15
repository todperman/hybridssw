<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ลิงก์ยืนยันย้ายจากใบสมัคร (คู่คนเดียว) ไปอยู่ที่ผู้แข่งแต่ละคน
 * เพราะสมัครให้คนอื่นได้แล้ว ผู้แข่งทุกคนที่ยังไม่ผูกบัญชีต้องได้ลิงก์ของตัวเองไปยืนยันข้อมูลและยอมรับกติกา
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('race_athletes', function (Blueprint $table) {
            $table->string('claim_token', 64)->nullable()->unique()->after('user_id');
        });

        // ลิงก์คู่ที่ส่งออกไปแล้วยังใช้ได้เหมือนเดิม
        foreach (DB::table('race_entries')->whereNotNull('partner_token')->get(['id', 'partner_token']) as $entry) {
            DB::table('race_athletes')
                ->where('race_entry_id', $entry->id)
                ->where('position', 2)
                ->whereNull('user_id')
                ->update(['claim_token' => $entry->partner_token]);
        }

        Schema::table('race_entries', function (Blueprint $table) {
            $table->dropUnique(['partner_token']);
            $table->dropColumn('partner_token');
        });
    }

    public function down(): void
    {
        Schema::table('race_entries', function (Blueprint $table) {
            $table->string('partner_token', 64)->nullable()->unique()->after('cancel_reason');
        });

        Schema::table('race_athletes', function (Blueprint $table) {
            $table->dropUnique(['claim_token']);
            $table->dropColumn('claim_token');
        });
    }
};
