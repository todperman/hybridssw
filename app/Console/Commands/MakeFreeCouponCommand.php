<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\Coupon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * สร้างโค้ดจองยิมฟรี 100% (ยอดเป็น 0 ระบบยืนยันการจองทันที ไม่ผ่าน Omise)
 * โค้ดสุ่มท้ายให้เดาไม่ได้ เพราะ repo เป็นสาธารณะ ห้ามฝังโค้ดจริงในซอร์ส
 * แก้หรือปิดภายหลังได้ที่หลังบ้าน → การจอง → คูปองส่วนลด
 */
class MakeFreeCouponCommand extends Command
{
    protected $signature = 'coupons:free
        {--code= : กำหนดโค้ดเอง (A–Z 0–9 - _) เว้นไว้ = HSFREE-สุ่ม 6 ตัว}
        {--name=จองยิมฟรี 100% : ชื่อแคมเปญที่เห็นในหลังบ้าน}
        {--uses=20 : ใช้ได้รวมกี่ครั้ง (0 = ไม่จำกัด)}
        {--per-member=1 : ใช้ได้กี่ครั้งต่อสมาชิก (0 = ไม่จำกัด)}
        {--days=90 : ใช้ได้กี่วันนับจากวันนี้ (0 = ไม่หมดอายุ)}
        {--mode=both : both | with_trainer | without_trainer}
        {--branch= : รหัสสาขา (เว้นไว้ = ทุกสาขา)}';

    protected $description = 'สร้างโค้ดจองยิมฟรี 100% แล้วแสดงโค้ดให้นำไปแจก';

    public function handle(): int
    {
        $modes = [Coupon::APPLIES_BOTH, Coupon::APPLIES_WITH_TRAINER, Coupon::APPLIES_WITHOUT_TRAINER];
        $mode = (string) $this->option('mode');

        if (! in_array($mode, $modes, true)) {
            $this->error('--mode ต้องเป็น '.implode(' / ', $modes));

            return self::FAILURE;
        }

        $branch = null;

        if ($this->option('branch')) {
            $branch = Branch::where('code', $this->option('branch'))->first();

            if (! $branch) {
                $this->error('ไม่พบสาขารหัส '.$this->option('branch'));

                return self::FAILURE;
            }
        }

        $code = $this->option('code') ? Coupon::normalize($this->option('code')) : $this->randomCode();

        if (! preg_match('/^[A-Z0-9_-]{4,40}$/', $code)) {
            $this->error('โค้ดต้องเป็น A–Z 0–9 - _ ยาว 4–40 ตัว');

            return self::FAILURE;
        }

        if (Coupon::where('code', $code)->exists()) {
            $this->error('มีโค้ด '.$code.' อยู่แล้ว');

            return self::FAILURE;
        }

        $uses = (int) $this->option('uses');
        $perMember = (int) $this->option('per-member');
        $days = (int) $this->option('days');

        $coupon = Coupon::create([
            'code' => $code,
            'name' => (string) $this->option('name'),
            'description' => 'สร้างด้วยคำสั่ง coupons:free · ส่วนลด 100% ยอดเป็น 0 ยืนยันการจองทันที',
            'type' => Coupon::TYPE_PERCENT,
            'value' => 100,
            'max_discount' => null,
            'min_amount' => 0,
            'applies_to' => $mode,
            'branch_id' => $branch?->id,
            'starts_at' => null,
            'expires_at' => $days > 0 ? CarbonImmutable::today()->addDays($days)->endOfDay() : null,
            'max_uses' => $uses > 0 ? $uses : null,
            'max_uses_per_member' => $perMember > 0 ? $perMember : null,
            'is_active' => true,
        ]);

        $this->newLine();
        $this->line('  โค้ด: <fg=green;options=bold>'.$coupon->code.'</>');
        $this->table(['รายการ', 'ค่า'], [
            ['ส่วนลด', '100% (ไม่ต้องชำระ ไม่ผ่าน Omise)'],
            ['ใช้กับ', $coupon->appliesToLabel()],
            ['สาขา', $branch?->name ?? 'ทุกสาขา'],
            ['ใช้ได้รวม', $coupon->max_uses ? $coupon->max_uses.' ครั้ง' : 'ไม่จำกัด'],
            ['ต่อสมาชิก', $coupon->max_uses_per_member ? $coupon->max_uses_per_member.' ครั้ง' : 'ไม่จำกัด'],
            ['หมดอายุ', $coupon->expires_at?->locale('th')->isoFormat('D MMMM YYYY') ?? 'ไม่หมดอายุ'],
        ]);

        if ($mode !== Coupon::APPLIES_WITHOUT_TRAINER) {
            $this->warn('  การจองฟรีแบบมีเทรนเนอร์ภายนอก ยิมยังต้องจ่ายส่วนแบ่ง Trainer ตามตาราง ถ้าไม่ต้องการให้ใช้ --mode=without_trainer');
        }

        return self::SUCCESS;
    }

    /** HSFREE-XXXXXX ตัดตัวที่สับสนกันง่าย (0 O 1 I L) ออก */
    protected function randomCode(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

        do {
            $suffix = '';

            for ($i = 0; $i < 6; $i++) {
                $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }

            $code = 'HSFREE-'.$suffix;
        } while (Coupon::where('code', $code)->exists());

        return $code;
    }
}
