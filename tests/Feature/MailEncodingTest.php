<?php

namespace Tests\Feature;

use App\Notifications\RaceNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * เนื้ออีเมลต้องส่งแบบ base64: quoted-printable ตัดตัวอักษรไทยกลางตัวที่ท้ายบรรทัด
 * แล้วโปรแกรมอ่านเมลบางตัวแสดงเป็น "��" (เจ้าของงานเจอในอีเมล "ใบสมัครหมดเวลาชำระ")
 */
class MailEncodingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function thai_email_bodies_are_sent_as_base64_and_decode_whole(): void
    {
        config(['mail.default' => 'array']);
        $title = 'ใบสมัครหมดเวลาชำระ';
        $notice = (new RaceNotice($title, str_repeat('ใบสมัครหมดเวลาชำระเงินแล้ว ที่ถูกปล่อยให้คนอื่น ', 12), 'https://example.test/race', 'HR1-TEST1'))
            ->details(['หมดเวลาเมื่อ' => '15 ธ.ค. 69 · 16:12 น.'])
            ->next(['ถ้าชำระไปแล้วแต่ได้อีเมลนี้ ไม่ต้องกังวล ทีมงานจะตรวจสอบและติดต่อกลับ']);

        Notification::route('mail', 'racer@example.test')->notify($notice);

        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $raw = $messages[0]->toString();

        $this->assertStringNotContainsString('quoted-printable', $raw);
        preg_match_all('/Content-Type: text\/(plain|html); charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n(.*?)\r\n--/s', $raw, $parts, PREG_SET_ORDER);
        $this->assertSame(['plain', 'html'], array_column($parts, 1));

        foreach ($parts as [, $type, $encoded]) {
            $decoded = base64_decode(str_replace("\r\n", '', $encoded), true);
            $this->assertTrue(mb_check_encoding($decoded, 'UTF-8'), $type);
            $this->assertStringContainsString($title, $decoded, $type);
        }

        // หัวเรื่องแบ่งเป็นหลายท่อน ทุกท่อนต้องมีตัวอักษรครบตัว
        preg_match('/^Subject: (.*?)\r\n(?=\S)/ms', $raw, $subject);
        preg_match_all('/=\?utf-8\?Q\?(.*?)\?=/i', $subject[1], $words);
        foreach ($words[1] as $word) {
            $this->assertTrue(mb_check_encoding(quoted_printable_decode(str_replace('_', ' ', $word)), 'UTF-8'), $word);
        }
        $this->assertStringContainsString($title, iconv_mime_decode('Subject: '.$subject[1], 0, 'UTF-8'));
    }
}
