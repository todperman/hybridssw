<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Srisawan Hybrid Race ครั้งที่ 1: ราคาเต็มที่แสดงขีดฆ่าข้างราคาจริง (เจ้าของงาน 15 ธ.ค. 2569 ค่ำ)
 *
 * - เดี่ยว ราคาเต็ม 800 เหลือ 490 · คู่ ราคาเต็มคนละ 600 เหลือคนละ 390 (ทีม 1,200 เหลือ 780)
 * - เด็กยังฟรี ราคาเต็มเดี่ยว 500 คู่คนละ 400 (ทีม 800) แทนราคาผู้ใหญ่เดิม (490 และ 780)
 *
 * ราคาที่ชำระจริงไม่เปลี่ยน เปลี่ยนเฉพาะช่องที่ยังเป็นค่าเดิม ถ้าแอดมินแก้ในหลังบ้านไปแล้วจะไม่ทับ
 * ยอดต่อใบสมัคร ประเภทคู่จึงเป็นยอดทั้งทีม
 */
return new class extends Migration
{
    /** [เด็ก, คนต่อทีม, ราคาเต็มเดิม, ราคาเต็มใหม่] */
    protected const LIST_PRICES = [
        [false, 1, null, 800],
        [false, 2, null, 1200],
        [true, 1, 490, 500],
        [true, 2, 780, 800],
    ];

    public function up(): void
    {
        $ids = DB::table('races')->where('edition', 1)->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        foreach (self::LIST_PRICES as [$youth, $size, $old, $new]) {
            DB::table('race_categories')
                ->whereIn('race_id', $ids)
                ->where('team_size', $size)
                // ประเภทเด็ก = เพดานอายุต่ำกว่า 18 (แบบเดียวกับ migration ราคาก่อนหน้า)
                ->when($youth,
                    fn ($q) => $q->whereNotNull('max_age')->where('max_age', '<', 18),
                    fn ($q) => $q->where(fn ($q) => $q->whereNull('max_age')->orWhere('max_age', '>=', 18)))
                ->when($old === null, fn ($q) => $q->whereNull('list_price'), fn ($q) => $q->where('list_price', $old))
                ->update(['list_price' => $new, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // ข้อมูลอย่างเดียว ไม่ย้อน
    }
};
