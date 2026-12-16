<?php

namespace App\Services\Races;

use App\Enums\RaceApplicationKind;
use App\Filament\Resources\RaceApplications\RaceApplicationResource;
use App\Models\RaceApplication;
use App\Notifications\RaceNotice;
use App\Services\Notify\Notifier;
use App\Support\ThaiDate;

/**
 * อีเมลใบสมัครช่างภาพและร้านค้าทุกขั้น พร้อมสำเนาผู้ดูแล (เหมือนผู้แข่ง)
 *
 *   ส่งใบสมัคร → ผลพิจารณา (อนุมัติ/สำรอง/ไม่ผ่าน) → ชำระแล้ว (บัตร) · และ ถอน หมดกำหนด ยกเลิก เงินต้องตรวจ
 */
class RaceApplicationNotifier
{
    public function __construct(protected Notifier $notifier) {}

    public function submitted(RaceApplication $a): void
    {
        $a = $this->load($a);
        $payDays = (int) $a->race->applicationSetting($a->kind, 'pay_days', 3);

        $notice = $this->base($a, 'ได้รับใบสมัคร'.$a->kind->label().'แล้ว รอทีมงานพิจารณา',
            'เราได้รับใบสมัคร'.$a->kind->label().'ของ '.$a->displayName().' แล้ว ทีมงานจะพิจารณาและแจ้งผลทางอีเมลนี้')
            ->action('ดูสถานะใบสมัคร')
            ->details($this->summary($a))
            ->next([
                'ทีมงานพิจารณาจาก'.($a->kind === RaceApplicationKind::Vendor ? 'สินค้าและความหลากหลายของร้านในงาน' : 'ผลงานที่แนบมา').' ผลจะส่งมาที่อีเมลนี้',
                $a->isFree() ? null : 'ผ่านการพิจารณาแล้ว ชำระ'.$a->kind->feeName().'ออนไลน์ภายใน '.$payDays.' วันเพื่อยืนยันที่',
                'ยืนยันแล้วจะได้'.$a->kind->passName().'พร้อม QR สำหรับลงทะเบียนวันงาน',
                'ถอนใบสมัครได้เองจากหน้าใบสมัครจนกว่าจะชำระเงิน',
            ]);

        $this->deliver($a, $notice);
    }

    public function approved(RaceApplication $a): void
    {
        $a = $this->load($a);

        $notice = $this->base($a, 'ผ่านการพิจารณา ชำระ'.$a->kind->feeName().'เพื่อยืนยัน',
            'ใบสมัคร'.$a->kind->label().'ของ '.$a->displayName().' ผ่านการพิจารณาแล้ว ชำระ'.$a->kind->feeName().'ภายใน '.ThaiDate::shortTime($a->pay_by).' เพื่อยืนยันที่ของคุณ')
            ->action('ชำระ ฿'.number_format((float) $a->amount, 2))
            ->details($this->summary($a) + ['ชำระภายใน' => ThaiDate::shortTime($a->pay_by), 'ข้อความจากทีมงาน' => $a->message])
            ->next([
                'ชำระด้วยพร้อมเพย์หรือบัตรได้ที่หน้าใบสมัคร',
                'เลยกำหนดแล้วที่จะถูกปล่อยให้'.($a->kind === RaceApplicationKind::Vendor ? 'ร้าน' : 'ช่างภาพ').'ในรายชื่อสำรอง',
                'ชำระสำเร็จแล้วจะได้'.$a->kind->passName().'ทันที',
            ]);

        $this->deliver($a, $notice);
    }

    public function confirmed(RaceApplication $a): void
    {
        $a = $this->load($a);
        $paid = $a->paidPayment();

        $notice = $this->base($a, $paid ? 'ชำระเงินสำเร็จ ยืนยันแล้ว' : 'ผ่านการพิจารณา ยืนยันแล้ว',
            'ใบสมัคร'.$a->kind->label().'ของ '.$a->displayName().' ได้รับการยืนยันแล้ว '.$a->kind->passName().'พร้อม QR อยู่ในหน้าใบสมัคร')
            ->action('ดู'.$a->kind->passName())
            ->details($this->summary($a) + array_filter([
                'ชำระแล้ว' => $paid ? '฿'.number_format((float) $paid->amount, 2).' · '.$paid->methodLabel().($paid->paid_at ? ' · '.ThaiDate::shortTime($paid->paid_at) : '') : null,
                'ข้อความจากทีมงาน' => $a->message,
            ]))
            ->next([
                'วันงานแสดง QR ใน'.$a->kind->passName().'ที่จุดลงทะเบียน',
                $a->slot_label ? null : 'ทีมงานจะแจ้ง'.$a->kind->slotName().'ก่อนวันงาน',
                'อ่านข้อตกลงอีกครั้งได้ในหน้าใบสมัคร',
            ]);

        $this->deliver($a, $notice);
    }

    public function waitlisted(RaceApplication $a): void
    {
        $a = $this->load($a);

        $notice = $this->base($a, 'อยู่ในรายชื่อสำรอง',
            'ตอนนี้'.($a->kind === RaceApplicationKind::Vendor ? 'บูธ' : 'ที่สำหรับช่างภาพ').'เต็มแล้ว ใบสมัครของ '.$a->displayName().' อยู่ในรายชื่อสำรอง ถ้ามีที่ว่าง ทีมงานจะอนุมัติและแจ้งทางอีเมลทันที')
            ->action('ดูสถานะใบสมัคร')
            ->details($this->summary($a) + ['ข้อความจากทีมงาน' => $a->message])
            ->next(['ไม่ต้องสมัครใหม่ ใบนี้ยังอยู่ในคิว', 'ไม่ต้องการรอแล้ว ถอนใบสมัครได้จากหน้าใบสมัคร']);

        $this->deliver($a, $notice);
    }

    public function rejected(RaceApplication $a): void
    {
        $a = $this->load($a);

        $notice = $this->base($a, 'ผลการพิจารณาใบสมัคร'.$a->kind->label(),
            'ขอบคุณที่สนใจร่วมงาน '.$a->race->title().' ครั้งนี้ใบสมัครของ '.$a->displayName().' ยังไม่ผ่านการพิจารณา')
            ->action('ดูใบสมัคร')
            ->details($this->summary($a, money: false) + ['ข้อความจากทีมงาน' => $a->message])
            ->next(['ยังไม่มีการเก็บเงินใด ๆ', 'หวังว่าจะได้ร่วมงานกันในครั้งถัดไป']);

        $this->deliver($a, $notice);
    }

    public function withdrawn(RaceApplication $a): void
    {
        $a = $this->load($a);

        $notice = $this->base($a, 'ยกเลิกใบสมัคร'.$a->kind->label().'แล้ว',
            'ใบสมัคร '.$a->reference.' ของ '.$a->displayName().' ถูกยกเลิกตามที่คุณขอ')
            ->action('ดูใบสมัคร')
            ->details($this->summary($a, money: false))
            ->next(['ยังไม่มีการเก็บเงินใด ๆ', $a->race->acceptsApplications($a->kind) ? 'เปลี่ยนใจ สมัครใหม่ได้จากหน้างานแข่ง' : null]);

        $this->deliver($a, $notice);
    }

    public function expired(RaceApplication $a): void
    {
        $a = $this->load($a);

        $notice = $this->base($a, 'เลยกำหนดชำระ'.$a->kind->feeName(),
            'ใบสมัคร '.$a->reference.' เลยกำหนดชำระแล้ว ที่ถูกปล่อยให้รายชื่อสำรอง ถ้ายังต้องการร่วมงาน ติดต่อทีมงานได้')
            ->action('ดูใบสมัคร')
            ->details($this->summary($a))
            ->next(['ถ้าชำระไปแล้วแต่ได้อีเมลนี้ ไม่ต้องกังวล ทีมงานจะตรวจสอบและติดต่อกลับ']);

        $this->deliver($a, $notice);
    }

    public function cancelled(RaceApplication $a, string $reason, ?float $refund = null): void
    {
        $a = $this->load($a);

        $notice = $this->base($a, 'ยกเลิกใบสมัคร'.$a->kind->label(),
            'ใบสมัคร '.$a->reference.' ของ '.$a->displayName().' ถูกยกเลิกแล้ว'.($refund ? ' และคืนเงิน ฿'.number_format($refund, 2).' ตามช่องทางที่ชำระ' : ''))
            ->action('ดูใบสมัคร')
            ->details($this->summary($a) + ['เหตุผล' => $reason, 'คืนเงิน' => $refund ? '฿'.number_format($refund, 2).' ตามช่องทางที่ชำระ' : null])
            ->next([$refund ? 'เงินคืนเข้าบัญชีหรือบัตรตามรอบของธนาคาร บัตรเครดิตอาจใช้เวลาหลายวันทำการ' : null]);

        $this->deliver($a, $notice);
    }

    public function paymentNeedsReview(RaceApplication $a): void
    {
        $a = $this->load($a);

        $notice = $this->base($a, 'ได้รับเงินแล้ว รอทีมงานตรวจสอบ',
            'ใบสมัคร '.$a->reference.' ได้รับเงินหลังเลยกำหนดหรือชำระซ้ำ ระบบจึงยังยืนยันให้อัตโนมัติไม่ได้ ทีมงานจะตรวจสอบและติดต่อกลับ ถ้ายืนยันไม่ได้จะคืนเงินเต็มจำนวน')
            ->action('ดูใบสมัคร')
            ->details($this->summary($a))
            ->next(['ไม่ต้องชำระซ้ำอีก']);

        $this->deliver($a, $notice);
    }

    /* ----------------------------------------------------------------- */

    protected function load(RaceApplication $a): RaceApplication
    {
        return $a->loadMissing('race', 'user', 'payments');
    }

    protected function base(RaceApplication $a, string $title, string $body): RaceNotice
    {
        return (new RaceNotice($title, $body, $a->url(), $a->reference))
            ->kicker($a->race->title().' · '.$a->kind->label())
            ->adminUrl($this->adminUrl($a))
            ->progress($a->progress());
    }

    protected function deliver(RaceApplication $a, RaceNotice $notice): void
    {
        $this->notifier->deliver($notice, [$a->user], context: ['race_application' => $a->reference]);
    }

    protected function adminUrl(RaceApplication $a): string
    {
        try {
            return RaceApplicationResource::getUrl('view', ['record' => $a]);
        } catch (\Throwable) {
            return url('/admin/race-applications/'.$a->getKey());
        }
    }

    /** @return array<string, string|null> */
    protected function summary(RaceApplication $a, bool $money = true): array
    {
        $race = $a->race;

        return [
            'เลขที่ใบสมัคร' => $a->reference,
            'สมัครเป็น' => $a->kind->label(),
            $a->kind === RaceApplicationKind::Vendor ? 'ร้าน' : 'ช่างภาพ' => $a->kind === RaceApplicationKind::Vendor ? $a->business_name : $a->fullName().($a->business_name ? ' · '.$a->business_name : ''),
            'แบบบูธ' => $a->packageLabel(),
            $a->kind->slotName() => $a->slot_label,
            $a->kind->feeName() => $money && $a->showsAmount() ? ($a->isFree() ? 'ไม่มีค่าใช้จ่าย' : '฿'.number_format((float) $a->amount, 2)) : null,
            'วันงาน' => $race->event_starts_at ? ThaiDate::long($race->event_starts_at) : null,
            'สถานที่' => $race->venue_name,
        ];
    }
}
