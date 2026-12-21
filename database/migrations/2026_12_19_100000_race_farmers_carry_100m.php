<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Farmers Carry ครึ่งระยะคือ 100 ม. ไม่ใช่ 500 ม. (ภาพสถานีที่เจ้าของงานส่งมา 19 ธ.ค. 2569)
 *
 * งานที่สร้างแล้วเก็บรายการสถานีและกติกาไว้ในแถวของงานเอง แก้ค่าตั้งต้นอย่างเดียวหน้าเว็บไม่เปลี่ยน
 * เปลี่ยนเฉพาะค่าที่ยังเป็นค่าเดิมทุกตัวอักษร ถ้าทีมงานแก้เองในหลังบ้านแล้วไม่แตะ
 * กติกาเปลี่ยนแล้วขึ้นฉบับใหม่เหมือนแก้ในหลังบ้าน
 */
return new class extends Migration
{
    protected const OLD_SPEC = '500 ม.';

    protected const NEW_SPEC = '100 ม.';

    protected const OLD_RULE = 'Farmers Carry 500 ม.';

    protected const NEW_RULE = 'Farmers Carry 100 ม.';

    public function up(): void
    {
        foreach (DB::table('races')->get(['id', 'stations', 'rules', 'rules_version']) as $race) {
            $changes = [];

            $stations = json_decode((string) $race->stations, true);

            if (is_array($stations)) {
                $fixed = array_map(fn ($s) => is_array($s) && ($s['key'] ?? null) === 'farmers' && ($s['spec'] ?? null) === self::OLD_SPEC
                    ? array_merge($s, ['spec' => self::NEW_SPEC])
                    : $s, $stations);

                if ($fixed !== $stations) {
                    $changes['stations'] = json_encode($fixed, JSON_UNESCAPED_UNICODE);
                }
            }

            $rules = (string) $race->rules;

            if (str_contains($rules, self::OLD_RULE)) {
                $changes['rules'] = str_replace(self::OLD_RULE, self::NEW_RULE, $rules);
                $changes['rules_version'] = (int) $race->rules_version + 1;
            }

            if ($changes) {
                DB::table('races')->where('id', $race->id)->update($changes + ['updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // แก้ระยะที่พิมพ์ผิด ไม่ย้อน
    }
};
