<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * หนึ่งคนลงแข่งได้อย่างละหนึ่งใบ: เดี่ยวหนึ่งใบ คู่หนึ่งใบ (เจ้าของงาน 15 ธ.ค. 2569 ค่ำ)
 *
 * เดิมหนึ่งคนลงได้ใบเดียวต่องาน คนที่ลงเดี่ยวไว้แล้วสมัครคู่ไม่ได้ (เจอ error ตอนกดส่งในขั้นเซ็น)
 * มีคนสร้างบัญชีที่สองเพื่อลงทั้งสองแบบ ระบบเปลี่ยนแล้ว กติกาของงานครั้งที่ 1 บนเซิร์ฟเวอร์จริงต้องเปลี่ยนตาม
 * เปลี่ยนเฉพาะงานที่ยังมีบรรทัดเดิม ขึ้นฉบับกติกาใหม่เหมือนแก้ในหลังบ้าน
 */
return new class extends Migration
{
    protected const OLD = '- หนึ่งคนลงแข่งได้หนึ่งใบสมัครต่องาน';

    protected const NEW = '- หนึ่งคนลงแข่งได้ประเภทเดี่ยวหนึ่งใบและประเภทคู่หนึ่งใบต่องาน';

    public function up(): void
    {
        foreach (DB::table('races')->where('edition', 1)->get(['id', 'rules', 'rules_version']) as $race) {
            $rules = (string) $race->rules;

            if (! str_contains($rules, self::OLD)) {
                continue;
            }

            DB::table('races')->where('id', $race->id)->update([
                'rules' => str_replace(self::OLD, self::NEW, $rules),
                'rules_version' => (int) $race->rules_version + 1,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // ข้อความอย่างเดียว ไม่ย้อน
    }
};
