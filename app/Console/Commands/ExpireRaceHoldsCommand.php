<?php

namespace App\Console\Commands;

use App\Services\Races\RaceApplicationService;
use App\Services\Races\RaceRegistrationService;
use Illuminate\Console\Command;

/** ปิดใบสมัครแข่งที่เลยเวลาชำระ คืนที่ให้คนอื่น และแจ้งผู้สมัคร */
class ExpireRaceHoldsCommand extends Command
{
    protected $signature = 'races:expire-holds';

    protected $description = 'ปิดใบสมัครแข่งที่หมดเวลาชำระเงิน';

    public function handle(RaceRegistrationService $races, RaceApplicationService $applications): int
    {
        $this->info('ปิด '.$races->expireDue().' ใบ');
        // ใบสมัครช่างภาพ/ร้านค้าที่อนุมัติแล้วแต่เลยกำหนดชำระ
        $this->info('ปิดใบช่างภาพ/ร้านค้า '.$applications->expireDue().' ใบ');

        return self::SUCCESS;
    }
}
