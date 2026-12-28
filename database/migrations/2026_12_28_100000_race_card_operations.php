<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * รายการลงทะเบียน/รับคืนการ์ดที่ทำบนเครื่องในสนาม (tools/race-bridge) แล้วส่งขึ้นเว็บทีหลังหรือทันที
 * operation_id กันรายการเดิมทำซ้ำเมื่อเน็ตหลุดหลังเว็บบันทึกแล้วแต่ก่อนสนามได้คำตอบ
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('race_card_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_id')->constrained()->cascadeOnDelete();
            $table->foreignId('race_timing_token_id')->nullable()->constrained()->nullOnDelete();
            $table->string('operation_id', 64);
            $table->string('action', 10);
            $table->unsignedSmallInteger('minor');
            $table->foreignId('race_athlete_id')->nullable()->constrained()->nullOnDelete();
            // ชื่อเจ้าหน้าที่ที่พิมพ์ตอนเข้าหน้าลงทะเบียนในสนาม
            $table->string('operator', 60);
            $table->dateTime('done_at');
            $table->string('status', 10);
            $table->string('message')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['race_id', 'operation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('race_card_operations');
    }
};
