<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ราคาใหม่ของ Srisawan Hybrid Race ครั้งที่ 1 (เจ้าของงาน 15 ธ.ค. 2569): เดี่ยว 590 ต่อคน คู่คนละ 490 (ทีมชำระ 980)
 * เด็กยังฟรี ราคาเต็มที่แสดงขีดฆ่าตามราคาผู้ใหญ่ใหม่ (เดี่ยว 590 คู่ 980)
 *
 * งานครั้งที่ 1 ถูกสร้างบนเซิร์ฟเวอร์จริงด้วยราคาเดิมแล้ว การ deploy จึงต้องเปลี่ยนให้เอง
 * เปลี่ยนเฉพาะช่องที่ยังเป็นราคาเดิม (490 / 780 / 390) ถ้าแอดมินแก้ราคาในหลังบ้านไปแล้วจะไม่ทับ
 * ใบสมัครที่ส่งไปแล้วเก็บยอดของตัวเองไว้ ไม่เปลี่ยนตาม
 */
return new class extends Migration
{
    /** [คนต่อทีม, ช่อง, ราคาเดิม, ราคาใหม่] ยอดต่อใบสมัคร */
    protected const CHANGES = [
        [1, 'price', 490, 590],
        [2, 'price', 780, 980],
        [1, 'list_price', 390, 590],
        [2, 'list_price', 780, 980],
    ];

    public function up(): void
    {
        $this->apply(fn (array $c) => [$c[2], $c[3]], 'คนละ 390 บาท', 'คนละ 490 บาท');
    }

    public function down(): void
    {
        $this->apply(fn (array $c) => [$c[3], $c[2]], 'คนละ 490 บาท', 'คนละ 390 บาท');
    }

    protected function apply(callable $direction, string $faqFrom, string $faqTo): void
    {
        $races = DB::table('races')->where('edition', 1)->get(['id', 'faqs']);

        foreach (self::CHANGES as $change) {
            [$from, $to] = $direction($change);

            DB::table('race_categories')
                ->whereIn('race_id', $races->pluck('id'))
                ->where('team_size', $change[0])
                ->where($change[1], $from)
                ->update([$change[1] => $to, 'updated_at' => now()]);
        }

        // คำตอบในคำถามที่พบบ่อย (ซ่อนอยู่ แต่เปิดได้ในหลังบ้าน) บอกราคาคู่ไว้
        foreach ($races as $race) {
            $faqs = json_decode((string) $race->faqs, true);

            if (! is_array($faqs)) {
                continue;
            }

            $updated = array_map(fn ($faq) => is_array($faq) && isset($faq['a'])
                ? array_replace($faq, ['a' => str_replace($faqFrom, $faqTo, $faq['a'])])
                : $faq, $faqs);

            if ($updated !== $faqs) {
                DB::table('races')->where('id', $race->id)->update(['faqs' => json_encode($updated, JSON_UNESCAPED_UNICODE)]);
            }
        }
    }
};
