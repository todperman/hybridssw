<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * โต๊ะลงทะเบียนการ์ดบนเครื่องในสนาม ใช้แทนบัญชีเจ้าหน้าที่ใน RaceCardService
 * ผ่านโทเคนของงานและ PIN ของเครื่องในสนามมาแล้ว จึงไม่มีบัญชีบนเว็บ มีแค่ชื่อที่เจ้าหน้าที่พิมพ์ไว้
 *
 * at = เวลาที่ทำจริงในสนาม รายการที่ค้างส่งตอนเน็ตหลุดต้องนับเวลาให้ผู้แข่งตั้งแต่ตอนนั้น ไม่ใช่ตอนที่เว็บได้รับ
 */
final class RaceFieldDesk
{
    public readonly CarbonImmutable $at;

    public function __construct(public readonly string $operator, CarbonInterface $at)
    {
        // ทะเบียนการ์ดเก็บละเอียดระดับวินาที
        $this->at = CarbonImmutable::instance($at)->setTimezone(config('app.timezone'))->startOfSecond();
    }

    public function note(): string
    {
        return 'ทำที่เครื่องในสนาม โดย '.$this->operator;
    }
}
