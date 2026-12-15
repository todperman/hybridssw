<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * คำสั่งเจ้าของงาน 15 ธ.ค. 2569
 * - ผู้แข่งใส่รูปโปรไฟล์ได้ ใช้แสดงบนจอในสนามวันแข่ง (race_athletes.photo)
 * - รับสมัครรวมทั้งงาน 300 ที่ หนึ่งใบสมัครนับเป็นหนึ่งที่ ทีมคู่ก็นับหนึ่ง (races.capacity)
 *   จำนวนรับต่อประเภทเว้นว่างได้ = ไม่จำกัดแยก ใช้ยอดรวมของงาน
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('race_athletes', function (Blueprint $table) {
            $table->string('photo')->nullable()->after('nickname');
        });

        Schema::table('races', function (Blueprint $table) {
            $table->unsignedInteger('capacity')->nullable()->after('hold_minutes');
        });

        Schema::table('race_categories', function (Blueprint $table) {
            $table->unsignedInteger('capacity')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('race_athletes', fn (Blueprint $table) => $table->dropColumn('photo'));
        Schema::table('races', fn (Blueprint $table) => $table->dropColumn('capacity'));
    }
};
