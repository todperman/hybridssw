<?php

namespace Tests\Feature\Races;

use App\Enums\RaceEntryStatus;
use App\Models\Race;
use App\Models\RaceCard;
use App\Models\RaceEntry;
use App\Models\RacePassing;
use App\Models\RaceResult;
use App\Models\RaceTimingToken;
use App\Support\RaceCourse;
use App\Support\RaceFieldSnapshot;
use App\Support\RaceLiveBoard;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/**
 * จอในสนาม (tools/race-bridge/race_board.py) ต้องได้ผลเดียวกับเว็บทุกแถว เพราะคำนวณเองตอนเน็ตหลุด
 * แก้กติกาใน RaceTimeline หรือ RaceLiveBoard แล้วเทสต์นี้ไม่ผ่าน = ต้องแก้ race_board.py ให้ตรงกัน
 */
class RaceFieldBoardTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected Race $race;

    private int $event = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Process::run(['python3', '--version'])->successful()) {
            $this->markTestSkipped('เครื่องนี้ไม่มี python3');
        }

        Notification::fake();
        $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));
        $this->race = $this->makeRace(['registration_opens_at' => '2027-01-01']);
    }

    protected function racer(string $category, ?string $bib): RaceEntry
    {
        $entry = $this->enter($this->category($this->race, $category));
        $entry->update(['status' => RaceEntryStatus::Confirmed, 'confirmed_at' => now(), 'bib' => $bib]);

        return $entry->fresh('athletes');
    }

    protected function card(RaceEntry $entry, int $position, int $minor, string $from, ?string $until = null, ?string $reason = null): void
    {
        $this->race->cards()->create([
            'race_entry_id' => $entry->id, 'race_athlete_id' => $entry->athletes->firstWhere('position', $position)->id, 'minor' => $minor,
            'registered_at' => '2027-02-20 '.$from, 'released_at' => $until ? '2027-02-20 '.$until : null, 'release_reason' => $until ? ($reason ?? RaceCard::RETURNED) : null,
        ]);
    }

    /** @param  list<array{0: string, 1: string, 2: ?int, 3?: ?string, 4?: ?string}>  $reads  [เครื่องอ่าน, เวลา, Minor, BIB, จุด] */
    protected function read(array $reads): void
    {
        collect($reads)->map(fn (array $r) => ['race_id' => $this->race->id, 'event_id' => 'e'.++$this->event, 'reader' => $r[0], 'passed_at' => '2027-02-20 '.$r[1], 'minor' => $r[2], 'bib' => $r[3] ?? null, 'checkpoint' => $r[4] ?? null, 'created_at' => now()])
            ->chunk(1000)->each(fn ($rows) => RacePassing::insert($rows->all()));
    }

    /** ผลของสองฝั่งในรูปเดียวกัน */
    protected function assertSameBoard(string $why): void
    {
        $race = $this->race->fresh();
        [, $token] = RaceTimingToken::issue($race, 'สนาม');
        $auth = ['Authorization' => 'Bearer '.$token];
        // ใช้ข้อมูลจาก API จริง ไม่ใช่จากคลาสภายใน
        $snapshot = json_decode($this->get('/api/race-timing/v1/sync', $auth)->assertOk()->getContent())->data;
        $reads = [];
        $after = 0;

        do {
            $page = json_decode($this->get('/api/race-timing/v1/passings?after='.$after, $auth)->assertOk()->getContent());
            $reads = [...$reads, ...$page->data];
            $after = $page->next;
        } while ($page->more);

        $run = Process::input(json_encode(['snapshot' => $snapshot, 'reads' => $reads, 'now_ms' => now()->getTimestampMs()]))
            ->run(['python3', '-B', base_path('tools/race-bridge/race_board.py')]);
        $this->assertTrue($run->successful(), $run->errorOutput());
        $field = json_decode($run->output(), true);

        $web = new RaceLiveBoard($race, rehearsal: true);
        $ms = fn (?CarbonImmutable $at) => $at?->getTimestampMs();
        $this->assertSame($web->rows()->map(fn (array $r) => [
            'entry' => $r['entry']->id, 'status' => $r['status'], 'official' => $r['official'], 'start_ms' => $ms($r['start_at']), 'last_code' => $r['last_code'],
            'last_ms' => $ms($r['last_at']), 'progress' => $r['progress'], 'total_ms' => $r['total_ms'], 'rank' => $r['rank'], 'gap_ms' => $r['gap_ms'],
            'label' => $web->progressLabel($r), 'stations' => array_column($web->stationStates($r), 'state'),
            'partner' => $r['partner'] ? ['at_ms' => $ms($r['partner']['at']), 'manual' => $ms($r['partner']['manual'])] : null,
            'waiting' => $r['waiting'] ? ['code' => $r['waiting']['code'], 'at_ms' => $ms($r['waiting']['at'])] : null,
            'lap' => $r['lap'] ? ['leg' => $r['lap']['leg'], 'lap' => $r['lap']['lap'], 'of' => $r['lap']['of'], 'at_ms' => $r['lap']['at']] : null,
        ])->all(), array_map(fn (array $r) => [
            'entry' => $r['entry'], 'status' => $r['status'], 'official' => $r['official'], 'start_ms' => $r['start_ms'], 'last_code' => $r['last_code'],
            'last_ms' => $r['last_ms'], 'progress' => $r['progress'], 'total_ms' => $r['total_ms'], 'rank' => $r['rank'], 'gap_ms' => $r['gap_ms'],
            'label' => $r['label'], 'stations' => $r['stations'], 'partner' => $r['partner'], 'waiting' => $r['waiting'],
            'lap' => $r['lap'],
        ], $field['rows']), $why);

        $this->assertSame(
            $web->latest(60)->map(fn (array $p) => [$p['entry']->id, $p['code'], $p['label'], $ms($p['at'])])->sort()->values()->all(),
            collect($field['latest'])->map(fn (array $p) => [$p['entry'], $p['code'], $p['label'], $p['at_ms']])->sort()->values()->all(),
            $why,
        );

        foreach ($race->cards()->held()->get() as $card) {
            $state = $web->cardState($card);
            $this->assertSame([$state['done'], $state['running']], [$field['cards'][$card->id]['done'], $field['cards'][$card->id]['running']], $why.' การ์ด '.$card->minor);
        }
    }

    #[Test]
    public function the_venue_screen_shows_what_the_website_shows(): void
    {
        foreach (['G' => RaceCourse::SHARED, 'I1' => 'ST1-IN', 'O1' => 'ST1-OUT', 'I5' => 'ST5-IN', 'O8' => 'ST8-OUT', 'F' => RaceCourse::FINISH, 'D' => RaceCourse::DESK, 'X' => null] as $code => $point) {
            $this->race->readers()->create(['code' => $code, 'checkpoint' => $point]);
        }

        $a = $this->racer('เดี่ยว ชาย', '7');
        $b = $this->racer('เดี่ยว ชาย', '012');
        $c = $this->racer('เดี่ยว ชาย', null);
        $this->racer('เดี่ยว หญิง', '30');
        $pair = $this->racer('คู่ ผสม', '101');
        $wait = $this->racer('คู่ ผสม', '102');
        $manual = $this->racer('คู่ ผสม', '103');
        $same = $this->racer('คู่ ผสม', '104');
        $byBib = $this->racer('คู่ ผสม', '105');
        $gone = $this->racer('เดี่ยว ชาย', '40');
        $official = $this->racer('เดี่ยว ชาย', '41');
        $out = $this->racer('เดี่ยว ชาย', '42');

        $this->travelTo(CarbonImmutable::parse('2027-02-20 10:30'));
        $this->assertSameBoard('ยังไม่มีใครออกตัว');

        // การ์ด 1001 ใช้วน: a ถือก่อน แล้ว b รับต่อหลังออกตัวไปแล้ว ส่วน c เปลี่ยนใบกลางทาง
        $this->card($a, 1, 1001, '08:00:00', '09:20:00');
        $this->card($b, 1, 1001, '09:25:00');
        $this->card($c, 1, 1002, '08:00:00', '08:40:00', RaceCard::REPLACED);
        $this->card($c, 1, 1003, '08:40:00');
        $this->card($pair, 1, 1010, '08:00:00');
        $this->card($pair, 2, 1011, '08:00:00');
        $this->card($wait, 1, 1012, '08:00:00');
        $this->card($wait, 2, 1013, '08:00:00');
        $this->card($manual, 1, 1014, '08:00:00');
        $this->card($manual, 2, 1015, '08:00:00');
        $this->card($same, 1, 1016, '08:00:00');
        $this->card($same, 2, 1016, '08:00:00');
        $this->card($gone, 1, 1020, '08:00:00', '08:05:00', RaceCard::MISTAKE);

        $this->read([
            ['G', '08:10:00.100', 1001], ['G', '08:11:00.250', 1001], ['I1', '08:20:00', 1001], ['O1', '08:25:00', 1001], ['G', '08:26:00', 1001], ['O8', '09:05:00', 1001], ['G', '09:10:30.750', 1001], ['G', '09:15:00', 1001],
            ['G', '09:22:00', 1001], ['F', '09:26:00', 1001], ['G', '09:30:00', 1001], ['I1', '09:41:00', 1001], ['O1', '09:46:00', 1001],
            ['G', '08:12:00', 1002], ['I1', '08:30:00', 1002], ['O1', '08:45:00', 1003], ['O1', '08:46:00', 1002], ['I5', '09:00:00', 1003],
            ['G', '08:30:00', 1010], ['G', '08:30:02', 1011], ['I1', '08:40:00', 1010], ['O8', '09:20:00', 1011], ['F', '09:25:00', 1010], ['F', '09:26:10.500', 1011],
            ['G', '08:31:00', 1012], ['I1', '08:41:00', 1012], ['O8', '09:21:00', 1012], ['F', '09:27:00', 1012],
            ['G', '08:32:00', 1014], ['I1', '08:42:00', 1014], ['O8', '09:22:00', 1014], ['F', '09:28:00', 1014],
            ['G', '08:33:00', 1016], ['I1', '08:43:00', 1016], ['O8', '09:23:00', 1016], ['F', '09:29:00', 1016],
            ['Z', '08:34:00', null, '105', 'START'], ['Z', '08:44:00', null, '105', 'ST2-IN'], ['Z', '09:24:00', null, '0105', 'FINISH'],
            ['G', '08:35:00', 1020], ['X', '08:36:00', 1001], ['NEW', '08:37:00', 1001], ['I1', '08:38:00', 999],
        ]);
        $this->race->passings()->create(['event_id' => RacePassing::STAFF_FINISH.$manual->id, 'checkpoint' => 'FINISH', 'passed_at' => '2027-02-20 09:29:40', 'created_at' => now()]);
        RaceResult::create(['race_id' => $this->race->id, 'race_entry_id' => $official->id, 'status' => 'finished', 'total_ms' => 3_500_000, 'penalty_ms' => 0, 'rank_category' => 1]);
        RaceResult::create(['race_id' => $this->race->id, 'race_entry_id' => $out->id, 'status' => 'dnf', 'penalty_ms' => 0]);
        $this->assertSameBoard('กลางการแข่งขัน');
        $this->assertSame('finished', (new RaceLiveBoard($this->race->fresh()))->rows()->first(fn (array $r) => $r['entry']->id === $byBib->id)['status']);

        // ล้างเวลาทดสอบเช้าวันแข่ง
        $this->race->update(['timing_from_at' => '2027-02-20 08:31:30']);
        $this->assertSameBoard('นับใหม่ตั้งแต่ 08:31:30');

        // จับคู่ประตูผิดแล้วแก้ ผลย้อนหลังเปลี่ยนตาม
        $this->race->readers()->where('code', 'O8')->update(['checkpoint' => null]);
        $this->assertSameBoard('ไม่มีเครื่องอ่านที่สถานีสุดท้าย');
    }

    #[Test]
    public function random_reads_give_the_same_board_on_both_sides(): void
    {
        mt_srand(20270109);

        foreach (['G' => RaceCourse::SHARED, 'S' => RaceCourse::START, 'I1' => 'ST1-IN', 'O1' => 'ST1-OUT', 'I4' => 'ST4-IN', 'O8' => 'ST8-OUT', 'F' => RaceCourse::FINISH] as $code => $point) {
            $this->race->readers()->create(['code' => $code, 'checkpoint' => $point]);
        }

        $entries = collect(range(1, 8))->map(fn (int $n) => $this->racer($n % 2 ? 'คู่ ผสม' : 'เดี่ยว ชาย', (string) $n));
        $this->travelTo(CarbonImmutable::parse('2027-02-20 12:00'));
        $clock = fn (int $s) => gmdate('H:i:s', 8 * 3600 + $s).'.'.str_pad((string) mt_rand(0, 999), 3, '0', STR_PAD_LEFT);

        for ($round = 1; $round <= 12; $round++) {
            $this->race->cards()->delete();
            $this->race->passings()->delete();

            foreach (range(1, 6) as $minor) {
                $at = mt_rand(0, 1200);

                for ($turn = mt_rand(1, 3); $turn > 0; $turn--) {
                    $entry = $entries->random();
                    $end = $at + mt_rand(600, 4000);
                    $this->card($entry, $entry->athletes->random()->position, $minor, substr($clock($at), 0, 8), mt_rand(0, 3) ? substr($clock($end), 0, 8) : null);
                    $at = $end + mt_rand(-300, 600);
                }
            }

            $reads = collect(range(1, 90))->map(fn () => [['G', 'S', 'I1', 'O1', 'I4', 'O8', 'F'][mt_rand(0, 6)], $clock(mt_rand(0, 12000)), mt_rand(1, 7)]);
            $this->read($reads->sortBy(1)->values()->all());
            $this->assertSameBoard("สุ่มรอบที่ {$round}");
        }
    }

    #[Test]
    public function lap_counting_gives_the_same_board_on_both_sides(): void
    {
        mt_srand(20270110);

        foreach (['S' => RaceCourse::START, 'L' => RaceCourse::LAP, 'I' => RaceCourse::ZONE_IN, 'O' => RaceCourse::ZONE_OUT] as $code => $point) {
            $this->race->readers()->create(['code' => $code, 'checkpoint' => $point]);
        }

        $entries = collect(range(1, 10))->map(fn (int $n) => $this->racer($n % 2 ? 'คู่ ผสม' : 'เดี่ยว ชาย', (string) $n));

        foreach ($entries as $i => $e) {
            foreach ($e->athletes as $a) {
                $this->card($e, $a->position, 1000 + $i * 2 + $a->position, '07:00:00');
            }
        }

        foreach ([5, 0, 2] as $round => $finish) {
            $this->race->update(['finish_laps' => $finish, 'run_laps' => $round === 2 ? 2 : 5]);
            $this->race->passings()->delete();
            $reads = [];

            foreach ($entries as $i => $e) {
                foreach ($e->athletes as $a) {
                    $t = 3600 + $i * 60 + mt_rand(0, 4);
                    $see = function (string $gate, float $at, int $miss = 7) use (&$reads, $i, $a) {
                        mt_rand(1, 100) <= $miss || $reads[] = [$gate, gmdate('H:i:s', 25200 + (int) $at).'.'.str_pad((string) mt_rand(0, 999), 3, '0', STR_PAD_LEFT), 1000 + $i * 2 + $a->position];
                    };
                    mt_srand(1000 * $round + $i);
                    $see('S', $t, 0);

                    for ($leg = 1; $leg <= 9; $leg++) {
                        $lap = mt_rand(24, 50);

                        for ($n = 1; $n <= ($leg > 8 ? $finish : $this->race->run_laps); $n++) {
                            $t += $lap;
                            $see('L', $t);
                            $see('I', $t + 3);
                            $see('O', $t + 4);
                            $see('S', $t + 10, 30);
                        }

                        $t += mt_rand(40, 260);
                        mt_rand(0, 3) || $see('L', $t - 20);
                        $see('O', $t);
                        $see('S', $t + 8);
                    }
                }
            }

            usort($reads, fn (array $a, array $b) => $a[1] <=> $b[1]);
            $this->read($reads);

            foreach (['08:20:00', '09:00:00', '12:00:00'] as $now) {
                $this->travelTo(CarbonImmutable::parse('2027-02-20 '.$now));
                $this->assertSameBoard("จบ {$finish} รอบ เวลา {$now}");
            }

            $this->assertGreaterThan(4, (new RaceLiveBoard($this->race->fresh()))->rows()->where('status', 'finished')->count());
        }
    }

    #[Test]
    public function rehearsal_times_count_at_the_venue_before_race_day(): void
    {
        $this->race->readers()->create(['code' => 'G', 'checkpoint' => RaceCourse::START]);
        $entry = $this->racer('เดี่ยว ชาย', '7');
        $this->travelTo(CarbonImmutable::parse('2027-02-19 15:00'));
        $this->race->cards()->create(['race_entry_id' => $entry->id, 'race_athlete_id' => $entry->athletes->first()->id, 'minor' => 5, 'registered_at' => '2027-02-19 14:00']);
        RacePassing::create(['race_id' => $this->race->id, 'event_id' => 'r1', 'reader' => 'G', 'minor' => 5, 'passed_at' => '2027-02-19 14:30', 'created_at' => now()]);

        $this->assertSameBoard('ยังไม่กดเริ่มซ้อม');
        $this->race->update(['timing_from_at' => '2027-02-19 14:10']);
        $this->assertSameBoard('กำลังซ้อม');
        $this->assertStringNotContainsString($entry->athletes->first()->email, json_encode(RaceFieldSnapshot::build($this->race->fresh())), 'ไม่ส่งข้อมูลติดต่อไปที่สนาม');
    }

    /** โปรแกรมในสนามรีสตาร์ตโปรแกรมแข่งที่ต่อฐานข้อมูลไม่ได้ให้เอง และไม่บอกว่าเครื่องอ่านเสียเพราะเหตุนั้น */
    #[Test]
    public function the_venue_program_repairs_itself(): void
    {
        $check = Process::run(['python3', '-B', base_path('tools/race-bridge/test_bridge.py')]);

        $this->assertTrue($check->successful(), $check->output().$check->errorOutput());
    }

    /** หน้าในสนามใช้หน้าตาชุดเดียวกับเว็บ แก้ app.css แล้วต้องสร้าง site.css ใหม่ */
    #[Test]
    public function the_venue_pages_use_the_same_styles_as_the_website(): void
    {
        $check = Process::run(['python3', '-B', base_path('tools/race-bridge/site_css.py'), '--check']);

        $this->assertTrue($check->successful(), $check->output().$check->errorOutput());
    }
}
