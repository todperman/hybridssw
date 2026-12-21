<?php

namespace App\Support;

use App\Models\RaceCoupon;
use App\Models\RaceCouponBatch;
use App\Rules\ThaiPhone;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * รายการโค้ดของชุดเป็นไฟล์ CSV ที่เปิดใน Excel ภาษาไทยได้ (UTF-8 BOM)
 * ใช้จดว่าแจกโค้ดไหนให้ใคร และดูว่าใช้ไปแล้วกับใบสมัครไหน
 */
class RaceCouponBatchExport
{
    public static function download(RaceCouponBatch $batch): StreamedResponse
    {
        $batch->loadMissing('race');
        $codes = $batch->codes()->with(['race', 'holdingEntries.user', 'holdingEntries.category'])->get();
        $until = self::validUntil($batch);
        $categories = $batch->categoryLabel();
        $filename = 'race-codes-'.$batch->prefix.'-'.$batch->id.'-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($batch, $codes, $until, $categories) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['ลำดับ', 'โค้ด', 'ลิงก์สมัครพร้อมโค้ด', 'ส่วนลด', 'ใช้ได้กับ', 'ใช้ได้ถึง', 'ผู้รับ', 'สถานะ',
                'เลขใบสมัคร', 'ประเภทที่สมัคร', 'ผู้สมัคร', 'เบอร์ผู้สมัคร', 'สมัครเมื่อ', 'ชุด']);

            foreach ($codes as $code) {
                /** @var RaceCoupon $code */
                $state = $code->useState();
                $entry = $state['entry'];

                fputcsv($out, [
                    $code->serial, $code->code, $code->signupUrl(), $code->discountLabel(), $categories, $until,
                    $code->recipient, $state['label'],
                    $entry?->reference, $entry?->category?->name, $entry?->user?->displayName(),
                    ThaiPhone::format($entry?->user?->phone), $entry?->created_at?->format('Y-m-d H:i'), $batch->name,
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** วันหมดอายุของชุด ถ้าไม่ตั้งไว้ใช้ได้ถึงวันปิดรับสมัคร */
    public static function validUntil(RaceCouponBatch $batch): string
    {
        if ($batch->expires_at) {
            return ThaiDate::shortTime($batch->expires_at);
        }

        $closes = $batch->race?->registration_closes_at;

        return $closes ? 'ปิดรับสมัคร '.ThaiDate::shortTime($closes) : 'ปิดรับสมัคร';
    }
}
