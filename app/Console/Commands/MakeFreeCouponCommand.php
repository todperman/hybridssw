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
        {--count=1 : จำนวนโค้ดที่จะสร้าง (มากกว่า 1 = แจกรายคน แต่ละโค้ดใช้ได้ครั้งเดียว)}
        {--code= : กำหนดโค้ดเอง (A–Z 0–9 - _) เว้นไว้ = HSFREE-สุ่ม 6 ตัว ใช้กับ --count=1 เท่านั้น}
        {--name=จองยิมฟรี 100% : ชื่อแคมเปญที่เห็นในหลังบ้าน}
        {--uses= : ใช้ได้รวมกี่ครั้งต่อโค้ด (0 = ไม่จำกัด) เว้นไว้ = 20 สำหรับโค้ดเดียว, 1 สำหรับชุดหลายโค้ด}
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

        $count = (int) $this->option('count');

        if ($count < 1 || $count > 500) {
            $this->error('--count ต้องอยู่ระหว่าง 1–500');

            return self::FAILURE;
        }

        if ($count > 1 && $this->option('code')) {
            $this->error('--code ใช้ได้กับโค้ดเดียว ชุดหลายโค้ดระบบสุ่มให้');

            return self::FAILURE;
        }

        $code = $this->option('code') ? Coupon::normalize($this->option('code')) : null;

        if ($code !== null && ! preg_match('/^[A-Z0-9_-]{4,40}$/', $code)) {
            $this->error('โค้ดต้องเป็น A–Z 0–9 - _ ยาว 4–40 ตัว');

            return self::FAILURE;
        }

        if ($code !== null && Coupon::where('code', $code)->exists()) {
            $this->error('มีโค้ด '.$code.' อยู่แล้ว');

            return self::FAILURE;
        }

        // ชุดหลายโค้ด = แจกรายคน ค่าตั้งต้นแต่ละโค้ดใช้ได้ครั้งเดียว
        $uses = $this->option('uses') !== null ? (int) $this->option('uses') : ($count > 1 ? 1 : 20);
        $perMember = (int) $this->option('per-member');
        $days = (int) $this->option('days');

        $coupons = collect(range(1, $count))->map(fn () => $this->createOne($code ?? $this->randomCode(), $mode, $branch, $uses, $perMember, $days));
        $first = $coupons->first();

        $this->newLine();

        if ($count === 1) {
            $this->line('  โค้ด: <fg=green;options=bold>'.$first->code.'</>');
        } else {
            $this->line('  สร้าง '.$count.' โค้ด (แจกคนละโค้ด):');
            $coupons->each(fn (Coupon $c, $i) => $this->line('  '.str_pad((string) ($i + 1), 3, ' ', STR_PAD_LEFT).'. <fg=green;options=bold>'.$c->code.'</>'));
        }

        $this->table(['รายการ', 'ค่า'], [
            ['ส่วนลด', '100% (ไม่ต้องชำระ ไม่ผ่าน Omise)'],
            ['ใช้กับ', $first->appliesToLabel()],
            ['สาขา', $branch?->name ?? 'ทุกสาขา'],
            ['ใช้ได้', ($first->max_uses ? $first->max_uses.' ครั้ง' : 'ไม่จำกัด').($count > 1 ? ' ต่อโค้ด' : ' รวม')],
            ['ต่อสมาชิก', $first->max_uses_per_member ? $first->max_uses_per_member.' ครั้ง' : 'ไม่จำกัด'],
            ['หมดอายุ', $first->expires_at?->locale('th')->isoFormat('D MMMM YYYY') ?? 'ไม่หมดอายุ'],
        ]);

        if ($mode !== Coupon::APPLIES_WITHOUT_TRAINER) {
            $this->warn('  การจองฟรีแบบมีเทรนเนอร์ภายนอก ยิมยังต้องจ่ายส่วนแบ่ง Trainer ตามตาราง ถ้าไม่ต้องการให้ใช้ --mode=without_trainer');
        }

        return self::SUCCESS;
    }

    protected function createOne(string $code, string $mode, ?Branch $branch, int $uses, int $perMember, int $days): Coupon
    {
        return Coupon::create([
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
