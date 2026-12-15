<?php

namespace App\Listeners;

use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\AbstractMultipartPart;
use Symfony\Component\Mime\Part\AbstractPart;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\AlternativePart;
use Symfony\Component\Mime\Part\Multipart\MixedPart;
use Symfony\Component\Mime\Part\Multipart\RelatedPart;
use Symfony\Component\Mime\Part\TextPart;

/**
 * ส่งเนื้ออีเมล (ข้อความธรรมดาและ HTML) แบบ base64 แทน quoted-printable
 *
 * quoted-printable ตัดบรรทัดทุก 76 ตัวอักษร และตัดกลางตัวอักษรไทยได้ (ไทยหนึ่งตัว = 3 ไบต์)
 * ถูกตามมาตรฐาน แต่โปรแกรมอ่านเมลหรือเซิร์ฟเวอร์เมลบางตัวถอดทีละบรรทัด ตัวที่ถูกตัดจึงกลายเป็น "��"
 * (เจ้าของงานเจอในหัวข้อ "ใบสมัครหมดเวลาชำระ" 15 ธ.ค. 2569) base64 ถอดทั้งก้อน ไม่มีปัญหานี้
 * และเป็นแบบเดียวกับที่ Gmail ส่งอีเมลภาษาไทย ไฟล์แนบ (DataPart) ไม่แตะ
 */
class EncodeMailBodiesAsBase64
{
    public function handle(MessageSending $event): void
    {
        $email = $event->message;

        if (! $email instanceof Email || ($email->getHtmlBody() === null && $email->getTextBody() === null)) {
            return;
        }

        $email->setBody(self::convert($email->getBody()));
    }

    public static function convert(AbstractPart $part): AbstractPart
    {
        if ($part instanceof TextPart && ! $part instanceof DataPart) {
            $charset = $part->getPreparedHeaders()->getHeaderParameter('Content-Type', 'charset') ?: 'utf-8';

            return new TextPart($part->getBody(), $charset, $part->getMediaSubtype(), 'base64');
        }

        if ($part instanceof AbstractMultipartPart) {
            $parts = array_map(self::convert(...), $part->getParts());

            return match (true) {
                $part instanceof AlternativePart => new AlternativePart(...$parts),
                $part instanceof RelatedPart => new RelatedPart(...$parts),
                $part instanceof MixedPart => new MixedPart(...$parts),
                default => $part,
            };
        }

        return $part;
    }
}
