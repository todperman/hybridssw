<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * คำสั่งเจ้าของงาน 15 ธ.ค. 2569
 * - เด็กสมัครฟรี แต่แสดงราคาเต็มขีดฆ่า (race_categories.list_price)
 * - ยกเลิกไม่ได้ เปลี่ยนชื่อผู้แข่งได้ 1 ครั้ง (races.name_change_limit, race_athletes.name_changes)
 * - เงินรางวัล overall อันดับ 1–3 (races.overall_prizes, race_categories.awards_prizes)
 * - ซ่อนคำถามที่พบบ่อยไว้ก่อน (races.show_faqs)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('races', function (Blueprint $table) {
            // เงินรางวัลตามอันดับ overall ของแต่ละประเภท: [{amount}] ตัวแรก = อันดับ 1
            $table->json('overall_prizes')->nullable()->after('team_age_rule');
            // เปลี่ยนชื่อผู้แข่งได้กี่ครั้งต่อคน 0 = เปลี่ยนไม่ได้
            $table->unsignedTinyInteger('name_change_limit')->default(1)->after('hold_minutes');
            $table->boolean('show_faqs')->default(true)->after('faqs');
        });

        Schema::table('race_categories', function (Blueprint $table) {
            // ราคาเต็มที่แสดงขีดฆ่าข้างราคาจริง เช่น เด็กฟรี (ราคา 0) ราคาเต็ม 390
            $table->decimal('list_price', 10, 2)->nullable()->after('price');
            $table->boolean('awards_prizes')->default(true)->after('age_grouped');
        });

        Schema::table('race_athletes', function (Blueprint $table) {
            $table->unsignedTinyInteger('name_changes')->default(0)->after('position');
        });

        // ประเภทเด็กที่มีอยู่แล้วไม่ชิงเงินรางวัล overall
        DB::table('race_categories')->whereNotNull('max_age')->where('max_age', '<', 18)->update(['awards_prizes' => false]);
    }

    public function down(): void
    {
        Schema::table('race_athletes', fn (Blueprint $table) => $table->dropColumn('name_changes'));
        Schema::table('race_categories', fn (Blueprint $table) => $table->dropColumn(['list_price', 'awards_prizes']));
        Schema::table('races', fn (Blueprint $table) => $table->dropColumn(['overall_prizes', 'name_change_limit', 'show_faqs']));
    }
};
