<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * เชื่อมระบบจับเวลาวันแข่ง (เจ้าของงาน 15 ธ.ค. 2569)
 *
 * การ์ด BLE ของผู้แข่งตั้ง Minor = BIB ทีมคู่ใช้ BIB เดียวกัน เครื่องอ่านส่งเข้า Race server ในวงแลนของสนาม
 * Race server มีเน็ตสำรองของตัวเอง ดึงรายชื่อจากเว็บ แล้วส่งเวลาผ่านประตู (ผลสด) และผลทางการตอนจบเข้ามา
 *
 * - race_timing_tokens: โทเคนของ Race server แยกต่องาน เก็บแค่ hash สถานะล่าสุดที่ส่งมา (heartbeat) อยู่ที่นี่
 * - race_passings: เวลาผ่านประตู หนึ่งแถวต่อการผ่านหนึ่งครั้ง อ้างด้วย BIB (ผูกใบสมัครตอนอ่าน เผื่อออก BIB ทีหลัง)
 *   event_id จาก Race server กันส่งซ้ำ ส่งรายการเดิมกี่ครั้งก็เก็บครั้งเดียว
 * - race_results: ผลทางการที่ Race server คำนวณแล้ว ทับผลสดของใบนั้น
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('race_timing_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->char('token_hash', 64)->unique();
            $table->string('token_hint', 8);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('last_used_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->json('last_status')->nullable();
            $table->dateTime('last_status_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('race_passings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_id')->constrained()->cascadeOnDelete();
            $table->string('event_id', 64);
            $table->string('bib', 20);
            $table->string('checkpoint', 32);
            $table->dateTime('passed_at', 3);
            $table->string('reader', 40)->nullable();
            $table->string('card', 40)->nullable();
            $table->smallInteger('rssi')->nullable();
            $table->dateTime('created_at', 3)->nullable();

            $table->unique(['race_id', 'event_id']);
            $table->index(['race_id', 'bib', 'passed_at']);
            $table->index(['race_id', 'passed_at']);
        });

        Schema::create('race_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_id')->constrained()->cascadeOnDelete();
            $table->foreignId('race_entry_id')->constrained()->cascadeOnDelete();
            $table->string('status', 12);
            $table->unsignedInteger('total_ms')->nullable();
            $table->unsignedInteger('penalty_ms')->default(0);
            $table->json('splits')->nullable();
            $table->unsignedSmallInteger('rank_category')->nullable();
            $table->unsignedSmallInteger('rank_age_group')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->unique(['race_id', 'race_entry_id']);
        });

        Schema::table('races', function (Blueprint $table) {
            // Race server ส่งผลชุดสุดท้าย (final) แล้ว หน้าผลสดเปลี่ยนเป็น "ผลทางการ"
            $table->dateTime('results_final_at')->nullable()->after('registration_paused');
        });
    }

    public function down(): void
    {
        Schema::table('races', fn (Blueprint $table) => $table->dropColumn('results_final_at'));
        Schema::dropIfExists('race_results');
        Schema::dropIfExists('race_passings');
        Schema::dropIfExists('race_timing_tokens');
    }
};
