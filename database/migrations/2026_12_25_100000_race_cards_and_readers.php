<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ทะเบียนการ์ดและเครื่องอ่าน (เอกสาร "การเก็บฐานข้อมูลสำหรับ ESP32 และ Beacon" 25 ธ.ค. 2569)
 *
 * เว็บนี้เป็น "ระบบต้นทาง" ของทะเบียน: Minor ของการ์ด → ผู้แข่ง → BIB  Race server ดึงไปใช้ ไม่สร้างเอง
 *
 * - race_cards: การ์ดหนึ่งใบต่อผู้แข่งหนึ่งคน เก็บประวัติไว้ทั้งหมด (คืน เปลี่ยน ลงผิด)
 *   การ์ดที่เปลี่ยนกลางทาง เวลาที่ใบเก่าอ่านไว้ก่อนเปลี่ยนยังเป็นของคนเดิม
 * - race_readers: Reader ID (A1, B1, A2, B2 …) อยู่จุดไหนของสนาม แก้ทีหลังได้ ผลคำนวณใหม่ย้อนหลังให้
 * - race_card_sightings: การ์ดที่เครื่องอ่านโต๊ะลงทะเบียนเห็นล่าสุด (ไม่ใช่เวลาแข่ง)
 * - race_passings: รับ Minor กับ Reader ID ตรง ๆ ได้ ไม่ต้องแปลงเป็น BIB กับรหัสจุดมาก่อน
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('race_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_id')->constrained()->cascadeOnDelete();
            $table->foreignId('race_entry_id')->constrained()->cascadeOnDelete();
            $table->foreignId('race_athlete_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('minor');
            $table->unsignedSmallInteger('major')->default(1);
            $table->foreignId('registered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('registered_at');
            // เครื่องอ่านเห็นการ์ดใบนี้จริงแล้ว (ว่าง = มีแค่เลขที่พิมพ์)
            $table->dateTime('verified_at')->nullable();
            $table->dateTime('released_at')->nullable();
            $table->string('release_reason', 20)->nullable();
            $table->foreignId('released_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['race_id', 'minor']);
        });

        Schema::create('race_readers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40);
            // รหัสจุดจับเวลา หรือ START-FINISH / DESK (ว่าง = ยังไม่จับคู่ เก็บเวลาไว้แต่ยังไม่นับ)
            $table->string('checkpoint', 32)->nullable();
            $table->string('note', 80)->nullable();
            $table->boolean('online')->nullable();
            $table->dateTime('last_seen_at')->nullable();
            $table->dateTime('last_hit_at')->nullable();
            $table->timestamps();

            $table->unique(['race_id', 'code']);
        });

        Schema::create('race_card_sightings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_id')->constrained()->cascadeOnDelete();
            $table->string('reader', 40);
            $table->unsignedSmallInteger('minor');
            $table->smallInteger('rssi')->nullable();
            $table->dateTime('seen_at', 3);

            $table->unique(['race_id', 'reader', 'minor']);
            $table->index(['race_id', 'seen_at']);
        });

        Schema::table('race_passings', function (Blueprint $table) {
            $table->string('bib', 20)->nullable()->change();
            $table->string('checkpoint', 32)->nullable()->change();
            $table->unsignedSmallInteger('minor')->nullable()->after('bib');
            $table->unsignedInteger('duration_ms')->nullable()->after('rssi');
        });

        Schema::table('races', function (Blueprint $table) {
            // นับเวลาตั้งแต่ (ว่าง = ตั้งแต่ต้นวันแข่ง) ใช้ตอนซ้อมก่อนวันงาน และตัดเวลาที่ทดสอบเช้าวันแข่งออก
            $table->dateTime('timing_from_at')->nullable()->after('results_final_at');
        });

        Schema::table('race_timing_tokens', function (Blueprint $table) {
            $table->dateTime('registry_pulled_at')->nullable()->after('last_status_at');
        });

        // BIB เก็บเป็นเลขไม่มีศูนย์นำหน้า ("007" กับ "7" คือ BIB เดียวกัน) แสดงเป็น 3 หลักตอนพิมพ์
        foreach (DB::table('race_entries')->whereNotNull('bib')->where('bib', 'like', '0%')->get(['id', 'bib']) as $e) {
            if (ctype_digit($e->bib)) {
                DB::table('race_entries')->where('id', $e->id)->update(['bib' => (string) (int) $e->bib]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('race_timing_tokens', fn (Blueprint $table) => $table->dropColumn('registry_pulled_at'));
        Schema::table('races', fn (Blueprint $table) => $table->dropColumn('timing_from_at'));
        Schema::table('race_passings', fn (Blueprint $table) => $table->dropColumn(['minor', 'duration_ms']));
        Schema::dropIfExists('race_card_sightings');
        Schema::dropIfExists('race_readers');
        Schema::dropIfExists('race_cards');
    }
};
