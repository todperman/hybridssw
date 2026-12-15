<?php

use App\Support\RaceDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * แบบรับทราบความเสี่ยงและยืนยันเข้าร่วมการแข่งขัน (เจ้าของงาน 15 ธ.ค. 2569)
 *
 * - ผู้แข่งทุกคนอ่านและเซ็นแบบของตัวเอง ประเภทคู่จึงได้แบบที่เซ็นแล้ว 2 ใบ ต้องเซ็นครบก่อนชำระเงินครั้งเดียว
 * - เด็ก 8–14 ปี ผู้ปกครองเซ็นแทนก่อนกดยืนยันสิทธิ์เข้าร่วมฟรี
 * - ประเภทผู้ใหญ่ที่อายุยังไม่ถึง 20 ปี (ยังไม่บรรลุนิติภาวะ) ผู้แข่งและผู้ปกครองเซ็นร่วมกัน
 *
 * race_consents เก็บข้อความที่ผู้ลงนามเห็นตอนเซ็นไว้ทั้งฉบับ พร้อมลายเซ็น เวลา IP และค่าแฮชของเอกสาร
 * แก้ข้อความในหลังบ้านทีหลังไม่กระทบแบบที่เซ็นไปแล้ว
 */
return new class extends Migration
{
    /**
     * รันซ้ำได้: deploy ครั้งแรกบนเซิร์ฟเวอร์จริงล้มกลางทาง (15 ธ.ค. 2569) หลังเพิ่มคอลัมน์ใน races ไปแล้ว
     * MySQL เปลี่ยนโครงสร้างตารางแล้วย้อนไม่ได้ จึงเพิ่มเฉพาะคอลัมน์ที่ยังไม่มี และสร้างตารางใหม่ถ้าค้างไว้ไม่ครบ
     */
    public function up(): void
    {
        $columns = [
            'consent_body' => fn (Blueprint $t) => $t->text('consent_body')->nullable()->after('waiver'),
            'consent_statement' => fn (Blueprint $t) => $t->text('consent_statement')->nullable()->after('consent_body'),
            'consent_guardian_body' => fn (Blueprint $t) => $t->text('consent_guardian_body')->nullable()->after('consent_statement'),
            'consent_guardian_statement' => fn (Blueprint $t) => $t->text('consent_guardian_statement')->nullable()->after('consent_guardian_body'),
            'consent_version' => fn (Blueprint $t) => $t->unsignedSmallInteger('consent_version')->default(1)->after('consent_guardian_statement'),
            // ใบที่ยังรอคนอื่นเซ็น (คู่ หรือสมัครให้คนอื่น) กันที่ไว้นานกว่าเวลาชำระปกติ
            'consent_hold_hours' => fn (Blueprint $t) => $t->unsignedSmallInteger('consent_hold_hours')->default(24)->after('hold_minutes'),
        ];

        foreach ($columns as $name => $add) {
            if (! Schema::hasColumn('races', $name)) {
                Schema::table('races', fn (Blueprint $table) => $add($table));
            }
        }

        // ตารางที่ค้างจากรอบที่ล้ม (สร้างแล้วแต่ดัชนีหรือคีย์ไม่ครบ) ถ้ายังว่างสร้างใหม่ให้ครบ ถ้ามีข้อมูลแล้วเก็บไว้
        if (Schema::hasTable('race_consents') && DB::table('race_consents')->doesntExist()) {
            Schema::drop('race_consents');
        }

        if (! Schema::hasTable('race_consents')) {
            Schema::create('race_consents', function (Blueprint $table) {
                $table->id();
                $table->foreignId('race_id')->constrained()->cascadeOnDelete();
                $table->foreignId('race_entry_id')->constrained()->cascadeOnDelete();
                $table->foreignId('race_athlete_id')->constrained()->cascadeOnDelete();
                $table->string('reference', 16)->unique();
                $table->unsignedSmallInteger('version');
                // online = เซ็นบนเว็บ · paper = ทีมงานรับแบบกระดาษ
                $table->string('method', 12)->default('online');
                $table->boolean('athlete_signs')->default(true);
                $table->boolean('guardian_required')->default(false);
                $table->string('athlete_name', 250);
                $table->date('athlete_birth_date')->nullable();
                $table->string('category_name', 120);
                $table->longText('document');
                $table->char('document_hash', 64);
                $table->string('signer_name', 250)->nullable();
                $table->mediumText('signature')->nullable();
                $table->foreignId('signed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('guardian_name', 250)->nullable();
                $table->string('guardian_relationship', 20)->nullable();
                $table->string('guardian_phone', 20)->nullable();
                $table->mediumText('guardian_signature')->nullable();
                $table->timestamp('read_at')->nullable();
                // ต้องมีค่าเริ่มต้นชัด ๆ: MariaDB ก่อน 10.10 และ MySQL ที่ปิด explicit_defaults_for_timestamp
                // ให้ timestamp ที่ห้ามว่างเป็น 0000-00-00 ซึ่งโหมด strict ไม่ยอม (สาเหตุที่ deploy ครั้งแรกล้ม)
                $table->timestamp('signed_at')->useCurrent();
                $table->string('ip', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->string('note', 255)->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('revoke_reason', 255)->nullable();
                $table->timestamps();

                $table->index(['race_athlete_id', 'revoked_at']);
            });
        }

        DB::table('races')->whereNull('consent_body')->update([
            'consent_body' => RaceDefaults::consentBody(),
            'consent_statement' => RaceDefaults::consentStatement(),
            'consent_guardian_body' => RaceDefaults::consentGuardianBody(),
            'consent_guardian_statement' => RaceDefaults::consentGuardianStatement(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('race_consents');

        Schema::table('races', function (Blueprint $table) {
            $table->dropColumn(['consent_body', 'consent_statement', 'consent_guardian_body', 'consent_guardian_statement', 'consent_version', 'consent_hold_hours']);
        });
    }
};
