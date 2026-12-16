<?php

use App\Support\RaceDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * รับสมัครช่างภาพและร้านค้าในงาน (เจ้าของงานขอ 16 ธ.ค. 2569)
 *
 * ตั้งค่าแยกต่อประเภทใน races.photographer_settings / races.vendor_settings (เปิดรับ ปิดรับ ค่าธรรมเนียม แพ็กเกจบูธ ข้อตกลง)
 * งานที่มีอยู่แล้วได้ค่าตั้งต้นแบบ "ยังไม่เปิดรับ" ราคาบูธเป็นค่าตัวอย่าง เจ้าของงานต้องตรวจก่อนเปิด
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('races', function (Blueprint $table) {
            $table->json('photographer_settings')->nullable()->after('stations');
            $table->json('vendor_settings')->nullable()->after('photographer_settings');
        });

        DB::table('races')->update([
            'photographer_settings' => json_encode(RaceDefaults::photographerSettings(), JSON_UNESCAPED_UNICODE),
            'vendor_settings' => json_encode(RaceDefaults::vendorSettings(), JSON_UNESCAPED_UNICODE),
        ]);

        Schema::create('race_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20);
            $table->string('reference', 20)->unique();
            $table->string('status', 20)->index();
            // ผู้ติดต่อ (เติมจากบัญชี แก้ได้)
            $table->string('first_name', 120);
            $table->string('last_name', 120);
            $table->string('nickname', 60)->nullable();
            $table->string('phone', 30);
            $table->string('email', 255);
            $table->string('line_id', 60)->nullable();
            // ชื่อร้าน หรือเพจ/สังกัดของช่างภาพ
            $table->string('business_name', 160)->nullable();
            // แพ็กเกจบูธที่เลือก (ช่างภาพไม่มี) ชื่อและราคาเก็บไว้ ณ วันสมัคร
            $table->string('package_key', 40)->nullable();
            $table->string('package_name', 160)->nullable();
            $table->unsignedSmallInteger('units')->default(1);
            $table->decimal('unit_price', 10, 2)->default(0);
            $table->decimal('amount', 10, 2)->default(0);
            // ข้อมูลตามประเภท: สินค้า ไฟฟ้า การประกอบอาหาร / ภาพนิ่ง วิดีโอ โดรน ผลงาน การขายภาพ
            $table->json('details')->nullable();
            $table->string('photo', 255)->nullable();
            $table->json('gallery')->nullable();
            $table->unsignedSmallInteger('terms_version')->default(1);
            $table->dateTime('accepted_terms_at')->nullable();
            // ทีมงาน
            $table->string('slot_label', 30)->nullable();
            $table->text('message')->nullable();
            $table->text('admin_note')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->dateTime('pay_by')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('checked_in_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->string('close_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['race_id', 'kind', 'status']);
        });

        Schema::create('race_application_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider', 20);
            $table->string('method', 40)->nullable();
            $table->string('provider_charge_id', 80)->nullable();
            $table->decimal('amount', 10, 2);
            $table->char('currency', 3)->default('THB');
            $table->string('status', 20)->index();
            $table->string('failure_message', 255)->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->json('payload')->nullable();
            $table->boolean('needs_review')->default(false);
            $table->decimal('refunded_amount', 10, 2)->default(0);
            $table->dateTime('refunded_at')->nullable();
            $table->string('provider_refund_id', 80)->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_charge_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('race_application_payments');
        Schema::dropIfExists('race_applications');

        Schema::table('races', function (Blueprint $table) {
            $table->dropColumn(['photographer_settings', 'vendor_settings']);
        });
    }
};
