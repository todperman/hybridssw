<?php

namespace App\Console\Commands;

use App\Enums\RaceStatus;
use App\Filament\Resources\Races\RaceResource;
use App\Models\Race;
use App\Models\RaceCategory;
use App\Services\Races\RaceEditions;
use App\Support\RaceDefaults;
use App\Support\ThaiDate;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * สร้างงาน Srisawan Hybrid Race ครั้งที่ 1 บนเซิร์ฟเวอร์จริงด้วยคำสั่งเดียว (เจ้าของงานขอ 15 ธ.ค. 2569: "สร้างงานแข่งให้เลย งานแรก")
 *
 * ใช้ค่าตั้งต้นชุดเดียวกับปุ่ม "สร้าง" ในหลังบ้าน (ประเภท ราคา 300 ที่ สถานที่ ผู้สนับสนุน เงินรางวัล กติกา)
 * บวกวันแข่งและวันปิดรับสมัครที่เจ้าของงานให้ไว้ รันซ้ำได้: ถ้ามีงานแข่งอยู่แล้วจะไม่สร้างหรือแก้อะไรเลย
 */
class CreateFirstRaceCommand extends Command
{
    protected $signature = 'races:create-first
        {--publish : เผยแพร่ทันที เปิดหน้าเว็บและรับสมัครได้เลย ไม่ถาม}
        {--draft : สร้างเป็นร่าง ไม่ถาม}';

    protected $description = 'สร้างงาน Srisawan Hybrid Race ครั้งที่ 1 พร้อมประเภท ราคา และวันรับสมัคร (ถ้ายังไม่มีงานแข่ง)';

    /** วันแข่งเสาร์ 9 ม.ค. 2570 (เจ้าของงาน) เวลา 07:30 เป็นค่าที่ตั้งไว้ก่อน แก้ได้ในหลังบ้าน */
    public const EVENT_STARTS_AT = '2027-01-09 07:30';

    /** ปิดรับสมัคร 5 ม.ค. 2570 23:59 (เจ้าของงาน) */
    public const REGISTRATION_CLOSES_AT = '2027-01-05 23:59';

    public function handle(RaceEditions $editions): int
    {
        if ($existing = Race::withTrashed()->orderBy('edition')->first()) {
            $this->warn('มีงานแข่งอยู่แล้ว: '.$existing->title().($existing->trashed() ? ' (อยู่ในถังขยะ กู้คืนได้ในหลังบ้าน)' : ' · '.$existing->stateLabel()).' จึงไม่ได้สร้างซ้ำ');
            $this->line('แก้ไขที่หลังบ้าน → งานแข่ง หรือเปิดดู '.$existing->url());

            return self::SUCCESS;
        }

        $publish = match (true) {
            (bool) $this->option('publish') => true,
            (bool) $this->option('draft'), ! $this->input->isInteractive() => false,
            default => $this->confirm('เผยแพร่เลยไหม? (ตอบ yes = หน้าเว็บเปิดให้ทุกคนและรับสมัครได้ทันที, no = สร้างเป็นร่างให้ตรวจก่อน)', false),
        };

        $race = DB::transaction(function () use ($editions, $publish) {
            $race = Race::create(RaceDefaults::race(1) + [
                'status' => ($publish ? RaceStatus::Published : RaceStatus::Draft)->value,
                'event_starts_at' => Carbon::parse(self::EVENT_STARTS_AT),
                'registration_opens_at' => now(),
                'registration_closes_at' => Carbon::parse(self::REGISTRATION_CLOSES_AT),
            ]);

            $editions->seedCategories($race);

            return $race->fresh('categories');
        });

        $this->newLine();
        $this->info('สร้าง '.$race->title().' แล้ว · '.($publish ? 'เผยแพร่แล้ว เปิดรับสมัคร' : 'เป็นร่าง (ยังไม่มีใครเห็น)'));
        $this->table(['หัวข้อ', 'รายละเอียด'], [
            ['วันแข่ง', ThaiDate::long($race->event_starts_at).' · '.$race->event_starts_at->format('H:i').' น.'],
            ['ปิดรับสมัคร', ThaiDate::shortTime($race->registration_closes_at)],
            ['สถานที่', $race->venue_name],
            ['รับรวม', $race->capacity.' ที่ (ทีมคู่นับ 1)'],
            ['ลิงก์หน้างาน', $race->url()],
            ['แก้ไขในหลังบ้าน', $this->adminUrl($race)],
        ]);
        $this->table(['ประเภท', 'ราคา'], $race->categories->map(fn (RaceCategory $c) => [
            $c->name,
            (float) $c->price <= 0
                ? 'ฟรี (ราคาเต็ม ฿'.number_format((float) $c->list_price).')'
                : '฿'.number_format($c->perPerson($c->price)).' ต่อคน'.($c->team_size > 1 ? ' · ทีมชำระ ฿'.number_format((float) $c->price) : ''),
        ])->all());

        if (! $publish) {
            $this->line('ล็อกอินหลังบ้านแล้วเปิดลิงก์หน้างานเพื่อดูก่อน พร้อมแล้วเปลี่ยนสถานะเป็น "เผยแพร่" ในหลังบ้าน');
        }

        $this->line('ก่อนรับสมัครจริง: ตั้ง SMTP และอีเมลผู้ดูแลที่ หลังบ้าน → ตั้งค่าระบบ → อีเมลแจ้งเตือน และตรวจการรับเงินที่ ตั้งค่าระบบ → ชำระเงิน');

        return self::SUCCESS;
    }

    protected function adminUrl(Race $race): string
    {
        try {
            return RaceResource::getUrl('edit', ['record' => $race]);
        } catch (\Throwable) {
            return url('/admin/races/'.$race->getKey().'/edit');
        }
    }
}
