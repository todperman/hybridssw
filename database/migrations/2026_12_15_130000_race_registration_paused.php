<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** สวิตช์ปิดรับสมัครทันทีในหลังบ้าน นอกเหนือจากวันปิดรับสมัคร (เจ้าของงาน 15 ธ.ค. 2569: "ปิดรับสมัครทำเป็น config") */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('races', function (Blueprint $table) {
            $table->boolean('registration_paused')->default(false)->after('registration_closes_at');
        });
    }

    public function down(): void
    {
        Schema::table('races', fn (Blueprint $table) => $table->dropColumn('registration_paused'));
    }
};
