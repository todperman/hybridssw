<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Srisawan Hybrid Race ครั้งที่ 1 ปรับตามเจ้าของงาน (15 ธ.ค. 2569 รอบบ่าย)
 *
 * - ราคา: เดี่ยว 490 ต่อคน คู่คนละ 390 (ทีมชำระ 780) เด็กยังฟรี ราคาเต็มที่แสดงขีดฆ่าตามราคาผู้ใหญ่ใหม่
 * - อายุ: เด็ก 8–14 ปี (ลงเดี่ยวหรือคู่ก็ได้) ผู้ใหญ่ 15 ปีขึ้นไป
 * - ไม่แยกกลุ่มอายุแล้ว รางวัลตามรุ่นเท่านั้น: อันดับ 1–3 ฿800 ฿500 ฿300 ทุกประเภท รวมเด็ก
 * - จำนวนรับต่อรุ่น (คอลัมน์ใหม่ races.division_capacities): ผู้ใหญ่เดี่ยว 130 ผู้ใหญ่คู่ 130 ทีม เด็ก 20
 *   ยอดรับรวมของงานจาก 300 เป็น 280 ให้เท่ากับผลรวมของรุ่น
 * - กติกาไม่ประกาศเรื่องประเภทเด็ก
 *
 * งานครั้งที่ 1 ถูกสร้างบนเซิร์ฟเวอร์จริงแล้ว การ deploy จึงต้องเปลี่ยนให้เอง
 * เปลี่ยนเฉพาะช่องที่ยังเป็นค่าเดิม ถ้าแอดมินแก้ในหลังบ้านไปแล้วจะไม่ทับ
 * ใบสมัครที่ส่งไปแล้วเก็บยอดของตัวเองไว้ ไม่เปลี่ยนตาม
 */
return new class extends Migration
{
    /** [คนต่อทีม, ช่อง, ค่าเดิม, ค่าใหม่] ยอดต่อใบสมัคร */
    protected const PRICES = [
        [1, 'price', 590, 490],
        [2, 'price', 980, 780],
        [1, 'list_price', 590, 490],
        [2, 'list_price', 980, 780],
    ];

    protected const OLD_PRIZES = [2000, 1500, 1000];

    protected const NEW_PRIZES = [800, 500, 300];

    protected const DIVISIONS = ['adult-1' => 130, 'adult-2' => 130, 'youth' => 20];

    /** ข้อความที่เปลี่ยนตาม [เดิม, ใหม่] */
    protected const TEXTS = [
        ['อายุ 10–15 ปี', 'อายุ 8–14 ปี'],
        ['อายุ 8–15 ปี', 'อายุ 8–14 ปี'],
        ['คนละ 490 บาท', 'คนละ 390 บาท'],
        ['อันดับ 1–3 ของแต่ละประเภทผู้ใหญ่ ฿2,000 · ฿1,500 · ฿1,000 และจัดอันดับแยกตามกลุ่มอายุ', 'อันดับ 1–3 ของทุกรุ่น รวมรุ่นเด็ก ฿800 · ฿500 · ฿300'],
    ];

    protected const KIDS_RULE = '- **เด็ก** เดี่ยวและคู่ ไม่จำกัดเพศ อายุตามที่ระบุในประเภท ใช้น้ำหนักเบาตามตาราง บิดา มารดา หรือผู้ปกครองตามกฎหมายเป็นผู้สมัคร ยอมรับกติกาและรับรองสุขภาพแทน และต้องอยู่ในงานตลอดการแข่ง';

    protected const AGE_GROUP_FAQ = 'แบ่งกลุ่มอายุอย่างไร';

    public function up(): void
    {
        Schema::table('races', function (Blueprint $table) {
            $table->json('division_capacities')->nullable()->after('capacity');
        });

        $this->updateRaceOne();
    }

    /** เปลี่ยนข้อมูลงานครั้งที่ 1 (แยกจาก up() ให้เทสต์เรียกได้โดยไม่แตะโครงสร้างตาราง) */
    public function updateRaceOne(): void
    {
        $races = DB::table('races')->where('edition', 1)->get();
        $ids = $races->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        foreach (self::PRICES as [$size, $column, $old, $new]) {
            DB::table('race_categories')->whereIn('race_id', $ids)->where('team_size', $size)->where($column, $old)
                ->update([$column => $new, 'updated_at' => now()]);
        }

        DB::table('race_categories')->whereIn('race_id', $ids)->update(['age_grouped' => false, 'updated_at' => now()]);

        // ประเภทเด็ก (เพดานอายุต่ำกว่า 18)
        $youth = DB::table('race_categories')->whereIn('race_id', $ids)->whereNotNull('max_age')->where('max_age', '<', 18);
        (clone $youth)->where('min_age', 10)->update(['min_age' => 8]);
        (clone $youth)->where('max_age', 15)->update(['max_age' => 14]);
        (clone $youth)->update(['awards_prizes' => true]);

        foreach ((clone $youth)->get(['id', 'description']) as $category) {
            $text = $this->replaceTexts((string) $category->description);

            if ($text !== (string) $category->description) {
                DB::table('race_categories')->where('id', $category->id)->update(['description' => $text]);
            }
        }

        // ไม่มีกลุ่มอายุแล้ว ล้างกลุ่มที่จัดไว้ในใบสมัคร (คำนวณใหม่ได้จากวันเกิดถ้าเปิดกลุ่มอายุกลับ)
        DB::table('race_entries')->whereIn('race_id', $ids)->update(['age_group' => null]);

        foreach ($races as $race) {
            $changes = ['age_groups' => json_encode([])];

            if ($race->division_capacities === null) {
                $changes['division_capacities'] = json_encode(self::DIVISIONS);
            }

            if ((int) $race->capacity === 300) {
                $changes['capacity'] = array_sum(self::DIVISIONS);
            }

            if ((int) $race->min_age === 16) {
                $changes['min_age'] = 15;
            }

            $prizes = array_map(fn ($row) => (int) (is_array($row) ? ($row['amount'] ?? 0) : $row), json_decode((string) $race->overall_prizes, true) ?: []);

            if ($prizes === self::OLD_PRIZES) {
                $changes['overall_prizes'] = json_encode(array_map(fn ($a) => ['amount' => $a], self::NEW_PRIZES));
            }

            foreach (['highlights', 'faqs'] as $column) {
                $items = json_decode((string) $race->{$column}, true);

                if (! is_array($items)) {
                    continue;
                }

                $updated = collect($items)
                    ->reject(fn ($item) => $column === 'faqs' && is_array($item) && ($item['q'] ?? null) === self::AGE_GROUP_FAQ)
                    ->map(fn ($item) => is_array($item) ? array_map(fn ($v) => is_string($v) ? $this->replaceTexts($v) : $v, $item) : $item)
                    ->values()
                    ->all();

                if ($updated !== $items) {
                    $changes[$column] = json_encode($updated, JSON_UNESCAPED_UNICODE);
                }
            }

            // กติกาไม่ประกาศเรื่องประเภทเด็ก ขึ้นฉบับใหม่เหมือนแก้ในหลังบ้าน
            $rules = (string) $race->rules;
            $withoutKids = str_replace(self::KIDS_RULE."\n", '', $rules);

            if ($withoutKids !== $rules) {
                $changes['rules'] = $withoutKids;
                $changes['rules_version'] = (int) $race->rules_version + 1;
            }

            DB::table('races')->where('id', $race->id)->update($changes + ['updated_at' => now()]);
        }
    }

    /** ย้อนแค่โครงสร้างกับราคา ข้อความและกลุ่มอายุแก้กลับในหลังบ้าน */
    public function down(): void
    {
        $ids = DB::table('races')->where('edition', 1)->pluck('id');

        foreach (self::PRICES as [$size, $column, $old, $new]) {
            DB::table('race_categories')->whereIn('race_id', $ids)->where('team_size', $size)->where($column, $new)
                ->update([$column => $old, 'updated_at' => now()]);
        }

        Schema::table('races', fn (Blueprint $table) => $table->dropColumn('division_capacities'));
    }

    protected function replaceTexts(string $text): string
    {
        foreach (self::TEXTS as [$old, $new]) {
            $text = str_replace($old, $new, $text);
        }

        return $text;
    }
};
