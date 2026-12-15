<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * งานแข่ง Srisawan Hybrid Race: งานแต่ละครั้ง ประเภทการแข่ง ใบสมัคร ผู้แข่ง การชำระ และโค้ดส่วนลด
 *
 * แยกจากระบบจองยิมทั้งหมด รวมถึงตารางเงิน เพื่อไม่ให้งานแข่งไปแตะเส้นทางเงินของการจองที่ใช้งานจริงอยู่
 * ใช้ร่วมกันแค่บัญชีผู้ใช้ (users) และตัวเชื่อม Omise
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('races', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->string('name', 160);
            $table->unsignedSmallInteger('edition')->default(1);
            $table->string('status', 20)->default('draft')->index();

            $table->dateTime('event_starts_at')->nullable();
            $table->dateTime('event_ends_at')->nullable();
            $table->string('venue_name', 200)->nullable();
            $table->text('venue_address')->nullable();
            $table->string('map_url', 500)->nullable();

            $table->dateTime('registration_opens_at')->nullable();
            $table->dateTime('registration_closes_at')->nullable();
            $table->dateTime('edit_deadline_at')->nullable();
            $table->unsignedSmallInteger('hold_minutes')->default(30);
            $table->unsignedTinyInteger('min_age')->default(16);
            $table->json('shirt_sizes')->nullable();

            // หน้าโปรโมต
            $table->string('tagline', 255)->nullable();
            $table->text('intro')->nullable();
            $table->string('hero_image')->nullable();
            $table->string('poster_image')->nullable();
            $table->string('share_image')->nullable();
            $table->json('gallery')->nullable();
            $table->json('highlights')->nullable();
            $table->json('schedule')->nullable();
            $table->json('sponsors')->nullable();
            $table->json('faqs')->nullable();
            $table->json('stations')->nullable();

            // เอกสาร: กติกามีเลขฉบับ ผู้สมัครยอมรับฉบับไหนถูกบันทึกไว้ที่ใบสมัคร
            $table->longText('rules')->nullable();
            $table->unsignedSmallInteger('rules_version')->default(1);
            $table->longText('waiver')->nullable();
            $table->longText('refund_policy')->nullable();
            $table->text('payment_instructions')->nullable();
            $table->string('contact_line', 120)->nullable();
            $table->string('contact_phone', 60)->nullable();

            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('race_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            $table->unsignedTinyInteger('team_size')->default(1);
            $table->string('gender_rule', 10)->default('open');
            $table->unsignedInteger('capacity')->default(50);
            $table->decimal('price', 10, 2)->default(0);
            // ราคาช่วงพิเศษก่อนราคาปกติ เช่น Early Bird: [{label, price, until, quota}]
            $table->json('price_tiers')->nullable();
            // น้ำหนักต่อสถานีของประเภทนี้ {station_key: "152 กก."}
            $table->json('weights')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('race_coupons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('type', 10)->default('percent');
            $table->decimal('value', 10, 2);
            $table->decimal('max_discount', 10, 2)->nullable();
            $table->json('category_ids')->nullable();
            $table->unsignedInteger('max_uses')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::create('race_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_id')->constrained()->cascadeOnDelete();
            $table->foreignId('race_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('reference', 20)->unique();
            $table->string('team_name', 80)->nullable();
            $table->string('status', 20)->index();
            $table->string('source', 10)->default('online');

            $table->string('price_tier', 60)->nullable();
            $table->decimal('base_price', 10, 2);
            $table->foreignId('race_coupon_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->decimal('amount', 10, 2);

            $table->dateTime('hold_expires_at')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();

            $table->string('partner_token', 64)->nullable()->unique();
            $table->string('bib', 20)->nullable();
            $table->dateTime('checked_in_at')->nullable();
            $table->text('admin_note')->nullable();
            $table->timestamps();

            $table->index(['race_category_id', 'status']);
        });

        Schema::create('race_athletes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_entry_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('first_name', 120);
            $table->string('last_name', 120);
            $table->string('nickname', 60)->nullable();
            $table->string('gender', 10);
            $table->date('birth_date');
            $table->string('email', 255);
            $table->string('phone', 30);
            $table->string('shirt_size', 10)->nullable();
            $table->string('emergency_name', 160);
            $table->string('emergency_phone', 30);
            $table->string('medical_note', 500)->nullable();
            $table->unsignedSmallInteger('rules_version')->nullable();
            $table->dateTime('accepted_at')->nullable();
            $table->timestamps();

            $table->unique(['race_entry_id', 'position']);
            $table->index('user_id');
        });

        Schema::create('race_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('race_entry_id')->constrained()->cascadeOnDelete();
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
            // ชำระสำเร็จแต่ยืนยันใบสมัครให้ไม่ได้ (เช่นหมดเวลาแล้วที่เต็ม) แอดมินต้องตรวจและคืนเงิน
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
        Schema::dropIfExists('race_payments');
        Schema::dropIfExists('race_athletes');
        Schema::dropIfExists('race_entries');
        Schema::dropIfExists('race_coupons');
        Schema::dropIfExists('race_categories');
        Schema::dropIfExists('races');
    }
};
