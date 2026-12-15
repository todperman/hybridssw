<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * อีเมลงานแข่งทุกขั้นตอน: สร้างบัญชี ส่งใบสมัคร ชำระเงิน ชวนผู้แข่ง ผู้แข่งยืนยัน เปลี่ยนชื่อ หมดเวลา ยกเลิก คืนเงิน
 *
 * ใช้ธีมเมลเดียวกับยิม เพิ่มแถบขั้นตอนการสมัคร ตารางสรุปใบสมัคร ปุ่มที่บอกว่าต้องทำอะไรต่อ และรายการ "ขั้นตอนถัดไป"
 * สำเนาผู้ดูแลชี้ไปหน้าใบสมัครในหลังบ้านแทนลิงก์ของผู้รับ เพราะลิงก์ยืนยันผู้แข่งใช้ผูกบัญชีได้ ไม่ควรวนอยู่ในกล่องอื่น
 * (บันทึกลงกระดิ่งในเว็บยังใช้ title/body/url ของ GymNotice เหมือนเดิม)
 */
class RaceNotice extends GymNotice
{
    public ?string $kicker = null;

    /** ชื่อที่ใช้ทักเมื่อผู้รับไม่มีบัญชี (เช่น ผู้แข่งที่ถูกสมัครให้) */
    public ?string $greetName = null;

    public string $actionLabel = 'ดูรายละเอียด';

    /** ลิงก์สำหรับสำเนาผู้ดูแล (หน้าใบสมัครในหลังบ้าน) */
    public ?string $adminUrl = null;

    /** @var array<int, array{label: string, state: string}> state: done | now | todo */
    public array $progress = [];

    /** @var array<string, string|array<int, string>> หัวข้อ => ค่า (อาร์เรย์ = หลายบรรทัด) */
    public array $details = [];

    /** @var array<int, string> */
    public array $next = [];

    public function kicker(?string $kicker): static
    {
        $this->kicker = $kicker;

        return $this;
    }

    public function greet(?string $name): static
    {
        $this->greetName = $name;

        return $this;
    }

    public function action(string $label): static
    {
        $this->actionLabel = $label;

        return $this;
    }

    public function adminUrl(?string $url): static
    {
        $this->adminUrl = $url;

        return $this;
    }

    /** @param  array<int, array{label: string, state: string}>  $steps */
    public function progress(array $steps): static
    {
        $this->progress = $steps;

        return $this;
    }

    /** @param  array<string, string|array<int, string>|null>  $details */
    public function details(array $details): static
    {
        $this->details = array_filter($details, fn ($v) => filled($v));

        return $this;
    }

    /** @param  array<int, string|null>  $lines */
    public function next(array $lines): static
    {
        $this->next = array_values(array_filter($lines, fn ($v) => filled($v)));

        return $this;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $admin = $this->adminCopy && $this->adminUrl !== null;

        return (new MailMessage)
            ->subject(($this->adminCopy ? '[สำเนาผู้ดูแล] ' : '').$this->title.($this->reference ? ' · '.$this->reference : ''))
            ->markdown('mail.race-notice', [
                'notice' => $this,
                'greeting' => match (true) {
                    $this->adminCopy => null,
                    $notifiable instanceof User => 'สวัสดีคุณ'.$notifiable->displayName(),
                    filled($this->greetName) => 'สวัสดีคุณ'.$this->greetName,
                    default => 'สวัสดีครับ',
                },
                'url' => $admin ? $this->adminUrl : $this->url,
                'actionLabel' => $admin ? 'เปิดใบสมัครในหลังบ้าน' : $this->actionLabel,
            ]);
    }
}
