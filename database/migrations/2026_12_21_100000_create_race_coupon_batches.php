<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ชุดโค้ดสำหรับแจก (เจ้าของงานขอ 21 ธ.ค. 2569: โค้ดฟรี 100% 141 โค้ด "แบบมือโปร")
 *
 * หนึ่งชุดมีหลายโค้ด แต่ละโค้ดใช้ได้ครั้งเดียว มีเลขลำดับไว้จดว่าแจกใบไหนให้ใคร
 * โค้ดแต่ละตัวยังเป็นแถวใน race_coupons ตามเดิม ตรวจและใช้ในหน้าสมัครด้วยกติกาเดียวกับโค้ดเดี่ยว
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('race_coupon_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('prefix', 10);
            $table->string('type', 10)->default('percent');
            $table->decimal('value', 10, 2);
            $table->decimal('max_discount', 10, 2)->nullable();
            $table->json('category_ids')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('race_coupons', function (Blueprint $table) {
            $table->foreignId('race_coupon_batch_id')->nullable()->after('race_id')->constrained()->nullOnDelete();
            $table->unsignedInteger('serial')->nullable()->after('race_coupon_batch_id');
            $table->string('recipient', 120)->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('race_coupons', function (Blueprint $table) {
            $table->dropConstrainedForeignId('race_coupon_batch_id');
            $table->dropColumn(['serial', 'recipient']);
        });

        Schema::dropIfExists('race_coupon_batches');
    }
};
