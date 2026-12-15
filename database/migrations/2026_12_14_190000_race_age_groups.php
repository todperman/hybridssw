<?php

use App\Support\RaceDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * กลุ่มอายุสำหรับจัดอันดับภายในประเภท (เจ้าของงานเลือก 14 ธ.ค. 2569)
 * ผู้แข่งเลือกแค่เพศและเดี่ยว/คู่ ระบบจัดกลุ่มอายุให้จากวันเกิด ณ วันแข่ง ตั้งช่วงอายุได้ต่องาน
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('races', function (Blueprint $table) {
            $table->json('age_groups')->nullable()->after('min_age');
            // ทีมคู่ใช้อายุของใครจัดกลุ่ม: youngest = คนที่อายุน้อยที่สุด, oldest = คนที่อายุมากที่สุด
            $table->string('team_age_rule', 10)->default('youngest')->after('age_groups');
        });

        Schema::table('race_categories', function (Blueprint $table) {
            $table->boolean('age_grouped')->default(true)->after('max_age');
        });

        Schema::table('race_entries', function (Blueprint $table) {
            $table->string('age_group', 20)->nullable()->after('team_name');
            $table->index(['race_id', 'age_group']);
        });

        // งานที่มีอยู่แล้ว: ใช้ช่วงอายุตั้งต้น ประเภทเด็ก (อายุสูงสุดต่ำกว่า 18) ไม่แยกกลุ่ม
        DB::table('races')->whereNull('age_groups')->update(['age_groups' => json_encode(RaceDefaults::ageGroups())]);
        DB::table('race_categories')->whereNotNull('max_age')->where('max_age', '<', 18)->update(['age_grouped' => false]);
    }

    public function down(): void
    {
        Schema::table('race_entries', function (Blueprint $table) {
            $table->dropIndex(['race_id', 'age_group']);
            $table->dropColumn('age_group');
        });
        Schema::table('race_categories', fn (Blueprint $table) => $table->dropColumn('age_grouped'));
        Schema::table('races', fn (Blueprint $table) => $table->dropColumn(['age_groups', 'team_age_rule']));
    }
};
