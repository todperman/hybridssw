<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ประเภทเด็ก: ช่วงอายุต่อประเภท (ว่าง = ใช้อายุขั้นต่ำของงาน)
 * ผู้แข่งที่เป็นเด็กให้ผู้ปกครองยอมรับกติกาแทน จึงเก็บว่าใครเป็นคนยอมรับ และไม่บังคับอีเมล/เบอร์ของเด็ก
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('race_categories', function (Blueprint $table) {
            $table->unsignedTinyInteger('min_age')->nullable()->after('gender_rule');
            $table->unsignedTinyInteger('max_age')->nullable()->after('min_age');
        });

        Schema::table('race_athletes', function (Blueprint $table) {
            $table->string('email', 255)->nullable()->change();
            $table->string('phone', 30)->nullable()->change();
            $table->foreignId('accepted_by_user_id')->nullable()->after('accepted_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('race_athletes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('accepted_by_user_id');
        });

        Schema::table('race_categories', function (Blueprint $table) {
            $table->dropColumn(['min_age', 'max_age']);
        });
    }
};
