<?php

use App\Models\Race;
use App\Models\RaceCoupon;
use App\Models\RaceCouponBatch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * โค้ดสมัครฟรี 100% 141 โค้ดของงานครั้งที่ 1 (เจ้าของงานขอ 21 ธ.ค. 2569)
 *
 * สุ่มโค้ดบนเซิร์ฟเวอร์ตอน deploy โค้ดจริงจึงไม่อยู่ใน git ทีมงานดาวน์โหลดรายการและพิมพ์บัตรจากเมนู "ชุดโค้ดแจก"
 * ใช้ได้โค้ดละหนึ่งใบสมัคร ทั้งเดี่ยวและคู่ (คู่ฟรีทั้งทีม) ไม่ตั้งวันหมดอายุ ใช้ได้จนปิดรับสมัคร
 * รันซ้ำไม่สร้างชุดที่สอง
 */
return new class extends Migration
{
    public const NAME = 'สิทธิ์สมัครฟรี';

    public const COUNT = 141;

    public function up(): void
    {
        $race = Race::where('edition', 1)->orderBy('id')->first();

        if (! $race || RaceCouponBatch::where('race_id', $race->id)->where('name', self::NAME)->exists()) {
            return;
        }

        DB::transaction(function () use ($race) {
            RaceCouponBatch::create([
                'race_id' => $race->id,
                'name' => self::NAME,
                'prefix' => 'HR'.$race->edition,
                'type' => RaceCoupon::TYPE_PERCENT,
                'value' => 100,
                'note' => 'สร้างตอน deploy ตามที่เจ้าของงานขอ 21 ธ.ค. 2569 จำนวน '.self::COUNT.' โค้ด',
            ])->issue(self::COUNT);
        });
    }

    public function down(): void
    {
        // โค้ดอาจแจกหรือถูกใช้ไปแล้ว ไม่ลบย้อนหลัง
    }
};
