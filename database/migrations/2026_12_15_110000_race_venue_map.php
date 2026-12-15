<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * แผนที่สถานที่จัดงานบนหน้าโปรโมต (เจ้าของงาน 15 ธ.ค. 2569: สนามกีฬากลางจังหวัดนครสวรรค์)
 * map_query = คำค้นหรือพิกัดที่ใช้ปักหมุด เว้นว่าง = ใช้ชื่อสถานที่
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('races', function (Blueprint $table) {
            $table->string('map_query', 200)->nullable()->after('map_url');
            $table->boolean('show_map')->default(true)->after('map_query');
        });
    }

    public function down(): void
    {
        Schema::table('races', fn (Blueprint $table) => $table->dropColumn(['map_query', 'show_map']));
    }
};
