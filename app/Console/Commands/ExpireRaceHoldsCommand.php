<?php

namespace App\Console\Commands;

use App\Services\Races\RaceRegistrationService;
use Illuminate\Console\Command;

/** ปิดใบสมัครแข่งที่เลยเวลาชำระ คืนที่ให้คนอื่น และแจ้งผู้สมัคร */
class ExpireRaceHoldsCommand extends Command
{
    protected $signature = 'races:expire-holds';

    protected $description = 'ปิดใบสมัครแข่งที่หมดเวลาชำระเงิน';

    public function handle(RaceRegistrationService $races): int
    {
        $this->info('ปิด '.$races->expireDue().' ใบ');

        return self::SUCCESS;
    }
}
