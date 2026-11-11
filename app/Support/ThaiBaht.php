<?php

namespace App\Support;

/** แปลงจำนวนเงินเป็นคำอ่านภาษาไทย เช่น 1700.50 → หนึ่งพันเจ็ดร้อยบาทห้าสิบสตางค์ (ใช้ในเอกสารบัญชี) */
class ThaiBaht
{
    private const DIGITS = ['ศูนย์', 'หนึ่ง', 'สอง', 'สาม', 'สี่', 'ห้า', 'หก', 'เจ็ด', 'แปด', 'เก้า'];

    private const UNITS = ['', 'สิบ', 'ร้อย', 'พัน', 'หมื่น', 'แสน', 'ล้าน'];

    public static function text(float $amount): string
    {
        $amount = round(abs($amount), 2);
        $baht = (int) floor($amount);
        $satang = (int) round(($amount - $baht) * 100);

        $text = ($baht === 0 ? 'ศูนย์' : self::number($baht)).'บาท';
        $text .= $satang > 0 ? self::number($satang).'สตางค์' : 'ถ้วน';

        return $text;
    }

    private static function number(int $n): string
    {
        if ($n >= 1000000) {
            return self::number(intdiv($n, 1000000)).'ล้าน'.($n % 1000000 ? self::number($n % 1000000) : '');
        }

        $digits = str_split((string) $n);
        $len = count($digits);
        $out = '';

        foreach ($digits as $i => $d) {
            $d = (int) $d;
            $pos = $len - $i - 1;

            if ($d === 0) {
                continue;
            }

            if ($pos === 0 && $d === 1 && $len > 1) {
                $out .= 'เอ็ด';
            } elseif ($pos === 1 && $d === 2) {
                $out .= 'ยี่สิบ';
            } elseif ($pos === 1 && $d === 1) {
                $out .= 'สิบ';
            } else {
                $out .= self::DIGITS[$d].self::UNITS[$pos];
            }
        }

        return $out;
    }
}
