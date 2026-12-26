<?php

namespace Tests\Feature\Races;

use App\Enums\RaceEntryStatus;
use App\Enums\RaceStatus;
use App\Filament\Resources\Races\Pages\EditRace;
use App\Filament\Resources\Races\RelationManagers\TimingTokensRelationManager;
use App\Livewire\Race\Live;
use App\Models\Race;
use App\Models\RaceEntry;
use App\Models\RacePassing;
use App\Models\RaceTimingToken;
use App\Support\RaceLiveBoard;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/**
 * ระบบจับเวลาวันแข่ง: Race server ดึงรายชื่อตาม BIB ส่งเวลาผ่านประตูกับผลทางการเข้ามา แล้วเว็บแสดงผลสด
 * การ์ด BLE ตั้ง Minor = BIB ทีมคู่ใช้ BIB เดียวกัน
 */
class RaceTimingTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00'));
        Notification::fake();
    }

    /** ใบที่ชำระแล้วพร้อม BIB */
    protected function racer(Race $race, string $category, string $bib, string $name = 'สมชาย'): RaceEntry
    {
        $entry = $this->enter($this->category($race, $category));
        $entry->update(['status' => RaceEntryStatus::Confirmed, 'confirmed_at' => now(), 'bib' => $bib]);
        $entry->athletes()->where('position', 1)->update(['first_name' => $name]);

        return $entry->fresh();
    }

    /** @return array<string, string> */
    protected function auth(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }

    protected function pass(Race $race, string $bib, string $checkpoint, string $at): void
    {
        RacePassing::create(['race_id' => $race->id, 'event_id' => uniqid('e', true), 'bib' => $bib, 'checkpoint' => $checkpoint, 'passed_at' => $at, 'created_at' => $at]);
    }

    #[Test]
    public function the_api_answers_json_and_refuses_missing_wrong_and_revoked_tokens(): void
    {
        $race = $this->makeRace();
        [$token, $plain] = RaceTimingToken::issue($race, 'Race server');

        $this->getJson('/api/race-timing/v1/race')->assertUnauthorized()->assertJsonPath('code', 'invalid_token');
        // ไม่ส่ง Accept มาก็ได้ JSON
        $this->get('/api/race-timing/v1/race', ['Authorization' => 'Bearer hrt_wrong'])->assertUnauthorized()->assertJsonPath('code', 'invalid_token');
        $this->post('/api/race-timing/v1/passings', [], ['Authorization' => 'Bearer '.$plain])->assertUnprocessable()->assertJsonValidationErrors('passings');

        $this->assertSame(64, strlen($token->token_hash));
        $this->assertStringNotContainsString($plain, json_encode($token->fresh()->toArray()));
        $this->assertNotNull($token->fresh()->last_used_at);

        $token->update(['revoked_at' => now()]);
        $this->getJson('/api/race-timing/v1/race', $this->auth($plain))->assertUnauthorized();
    }

    #[Test]
    public function the_race_server_gets_the_course_and_a_start_list_keyed_by_bib_without_private_details(): void
    {
        $race = $this->makeRace();
        [, $plain] = RaceTimingToken::issue($race, 'Race server');
        $this->racer($race, 'คู่ ผสม', '12');
        $this->racer($race, 'เดี่ยว ชาย', '7');
        $this->enter($this->category($race, 'เดี่ยว หญิง')); // ยังไม่ชำระ ไม่อยู่ในรายชื่อ

        $codes = collect($this->getJson('/api/race-timing/v1/race', $this->auth($plain))->assertOk()->json('data.checkpoints'))->pluck('code');
        $this->assertCount(18, $codes, 'ออกตัว เข้าออก 8 สถานี และเส้นชัย');
        $this->assertSame(['START', 'ST1-IN', 'ST1-OUT'], $codes->take(3)->all());
        $this->assertSame('FINISH', $codes->last());

        $list = $this->getJson('/api/race-timing/v1/start-list', $this->auth($plain))->assertOk()
            ->assertJsonPath('meta.count', 2)
            ->assertJsonPath('data.0.bib', '7')
            ->assertJsonPath('data.0.card_minor', 7)
            ->assertJsonPath('data.1.card_minor', 12)
            ->assertJsonPath('data.1.team_size', 2)
            ->assertJsonCount(2, 'data.1.athletes')
            ->assertJsonPath('data.0.athletes.0.run_5k_minutes', 28);
        $athlete = $list->json('data.0.athletes.0');
        foreach (['email', 'phone', 'medical_note', 'emergency_phone'] as $private) {
            $this->assertArrayNotHasKey($private, $athlete);
        }

        // รายชื่อไม่เปลี่ยน ได้ 304 ไม่ต้องส่งซ้ำ
        $this->get('/api/race-timing/v1/start-list', $this->auth($plain) + ['If-None-Match' => $list->headers->get('ETag')])->assertStatus(304);
    }

    #[Test]
    public function passings_are_stored_once_checked_one_by_one_and_unknown_bibs_are_reported(): void
    {
        $race = $this->makeRace();
        [, $plain] = RaceTimingToken::issue($race, 'Race server');
        $this->racer($race, 'เดี่ยว ชาย', '7');
        $batch = ['passings' => [
            ['id' => 'r1-0001', 'bib' => '7', 'checkpoint' => 'START', 'at' => '2027-02-20T00:30:00.250Z', 'reader' => 'START-A', 'rssi' => -61],
            ['id' => 'r1-0002', 'bib' => '7', 'checkpoint' => 'st1-in', 'at' => '2027-02-20T07:33:10.040+07:00'],
            ['id' => 'r1-0003', 'bib' => '99', 'checkpoint' => 'START', 'at' => '2027-02-20T07:30:01+07:00'],
            ['id' => 'r1-0004', 'bib' => '7', 'checkpoint' => 'start gate', 'at' => '2027-02-20T07:30:01+07:00'],
            ['id' => 'r1-0005', 'bib' => '7', 'checkpoint' => 'FINISH', 'at' => '2027-03-20T07:30:01+07:00'],
        ]];

        $this->postJson('/api/race-timing/v1/passings', $batch, $this->auth($plain))->assertOk()
            ->assertJsonPath('accepted', 3)
            ->assertJsonPath('duplicates', 0)
            ->assertJsonPath('rejected.0.reason', 'invalid_checkpoint')
            ->assertJsonPath('rejected.1.reason', 'time_out_of_range')
            ->assertJsonPath('unmatched_bibs', ['99']);

        // ส่งซ้ำหลังเน็ตกลับมา: ไม่เก็บซ้ำ
        $this->postJson('/api/race-timing/v1/passings', $batch, $this->auth($plain))->assertOk()
            ->assertJsonPath('accepted', 0)
            ->assertJsonPath('duplicates', 3);

        $start = $race->passings()->where('event_id', 'r1-0001')->sole();
        $this->assertSame('2027-02-20 07:30:00.250', $start->passed_at->format('Y-m-d H:i:s.v'), 'เวลา UTC แปลงเป็นเวลาไทย เก็บถึงมิลลิวินาที');
        $this->assertSame(['START-A', -61], [$start->reader, $start->rssi]);
        $this->assertSame('ST1-IN', $race->passings()->where('event_id', 'r1-0002')->value('checkpoint'));
    }

    #[Test]
    public function the_live_board_ranks_finishers_by_time_then_runners_by_progress_and_official_results_win(): void
    {
        $race = $this->makeRace();
        [, $plain] = RaceTimingToken::issue($race, 'Race server');
        $a = $this->racer($race, 'เดี่ยว ชาย', '1', 'เอ');
        $b = $this->racer($race, 'เดี่ยว ชาย', '2', 'บี');
        $c = $this->racer($race, 'เดี่ยว ชาย', '3', 'ซี');
        $d = $this->racer($race, 'เดี่ยว ชาย', '4', 'ดี');

        // เอยืนในคอกปล่อยตัวก่อน เครื่องอ่านเห็น START สองครั้ง ใช้ครั้งหลังสุดก่อนประตูถัดไป เลน B อ่านซ้ำใช้ครั้งแรก
        $this->pass($race, '1', 'START', '2027-02-20 07:29:50');
        $this->pass($race, '1', 'START', '2027-02-20 07:30:00');
        $this->pass($race, '1', 'ST1-IN', '2027-02-20 07:33:00');
        $this->pass($race, '1', 'ST1-IN', '2027-02-20 07:33:01');
        $this->pass($race, '1', 'ST1-OUT', '2027-02-20 07:36:30');
        $this->pass($race, '1', 'FINISH', '2027-02-20 08:30:00');
        $this->pass($race, '2', 'START', '2027-02-20 07:30:00');
        $this->pass($race, '2', 'FINISH', '2027-02-20 08:20:00');
        $this->pass($race, '3', 'START', '2027-02-20 07:30:05');
        $this->pass($race, '3', 'ST1-IN', '2027-02-20 07:34:00');

        $board = new RaceLiveBoard($race->fresh(), CarbonImmutable::parse('2027-02-20 08:40:05'));
        $rows = $board->rows()->keyBy(fn ($r) => $r['entry']->id);

        $this->assertSame([$b->id, $a->id, $c->id, $d->id], $board->rows()->map(fn ($r) => $r['entry']->id)->all());
        $this->assertSame([1, 'finished', 3000000, 0], [$rows[$b->id]['rank'], $rows[$b->id]['status'], $rows[$b->id]['total_ms'], $rows[$b->id]['gap_ms']]);
        $this->assertSame([2, 3600000, 600000], [$rows[$a->id]['rank'], $rows[$a->id]['total_ms'], $rows[$a->id]['gap_ms']]);
        $this->assertSame(180000, $rows[$a->id]['splits']['ST1-IN'], 'นับจาก START ครั้งหลังสุด');
        $this->assertSame([180000, 210000], array_column(array_slice($board->segmentsFor($rows[$a->id]), 0, 2), 'ms'), 'วิ่ง 1 แล้วสถานี 1');
        $this->assertSame([3, 'running', 'ST1-IN', 4200000], [$rows[$c->id]['rank'], $rows[$c->id]['status'], $rows[$c->id]['last_code'], $rows[$c->id]['elapsed_ms']]);
        $this->assertSame([null, 'not_started'], [$rows[$d->id]['rank'], $rows[$d->id]['status']]);
        $this->assertSame(['not_started' => 1, 'running' => 1, 'finished' => 2, 'out' => 0], $board->counts());
        $this->assertSame(1, collect($board->onCourse())->firstWhere('label', 'SkiErg')['count'] ?? collect($board->onCourse())->where('kind', 'station')->first()['count']);

        // ผลทางการทับผลสด: บีถูกตัดสิทธิ์ เอได้ที่ 1 จากเวลาที่ปรับโทษแล้ว
        $this->postJson('/api/race-timing/v1/results', ['final' => true, 'results' => [
            ['bib' => '1', 'status' => 'finished', 'total_ms' => 3615000, 'penalty_ms' => 15000, 'rank_category' => 1, 'splits' => ['ST1-IN' => 180000, 'finish' => 3615000]],
            ['bib' => '2', 'status' => 'dsq', 'note' => 'ข้ามสถานี'],
            ['bib' => '55', 'status' => 'dns'],
        ]], $this->auth($plain))->assertOk()->assertJsonPath('saved', 2)->assertJsonPath('unmatched_bibs', ['55'])->assertJsonPath('final', true);

        $this->postJson('/api/race-timing/v1/results', ['results' => [['bib' => '3', 'status' => 'finished']]], $this->auth($plain))
            ->assertUnprocessable()->assertJsonValidationErrors('results.0.total_ms');

        $board = new RaceLiveBoard($race->fresh(), CarbonImmutable::parse('2027-02-20 08:41:00'));
        $rows = $board->rows()->keyBy(fn ($r) => $r['entry']->id);
        $this->assertTrue($board->isOfficial());
        $this->assertSame([1, 'finished', 3615000, true, 15000], [$rows[$a->id]['rank'], $rows[$a->id]['status'], $rows[$a->id]['total_ms'], $rows[$a->id]['official'], $rows[$a->id]['penalty_ms']]);
        $this->assertSame([null, 'dsq'], [$rows[$b->id]['rank'], $rows[$b->id]['status']]);
        $this->assertSame(3615000, $rows[$a->id]['splits']['FINISH'], 'รหัสจุดเป็นตัวพิมพ์ใหญ่');
    }

    #[Test]
    public function the_live_page_is_public_searchable_and_has_a_venue_screen_mode(): void
    {
        $race = $this->makeRace();
        $this->racer($race, 'เดี่ยว ชาย', '7', 'ฟ้าใส');
        $this->racer($race, 'เดี่ยว หญิง', '8', 'น้ำฝน');

        $this->get(route('race.live', $race->slug))->assertOk()->assertSee('ผลสด')->assertSee('ยังไม่เริ่มแข่ง')->assertSee('ฟ้าใส')->assertSee('BIB 007');

        $this->pass($race, '7', 'START', '2027-02-20 07:30:00');
        $this->pass($race, '7', 'FINISH', '2027-02-20 08:21:09');
        $this->pass($race, '8', 'START', '2027-02-20 07:30:00');
        $this->pass($race, '8', 'ST1-IN', '2027-02-20 07:33:00');
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:30'));

        Livewire::test(Live::class, ['slug' => $race->slug])
            ->assertSee('51:09')
            ->assertSee('กำลังแข่ง')
            ->assertSee('เข้า SkiErg')
            ->set('search', 'น้ำฝน')
            ->assertSee('BIB 008')
            ->assertDontSee('BIB 007')
            ->set('search', 'ไม่มีชื่อนี้')
            ->assertSee('ไม่พบ');

        $this->get(route('race.live', ['slug' => $race->slug, 'screen' => 1]))->assertOk()->assertSee('ผ่านประตูล่าสุด')->assertSee('ฟ้าใส');

        $race->update(['status' => RaceStatus::Draft]);
        $this->get(route('race.live', $race->slug))->assertNotFound();
    }

    #[Test]
    public function the_venue_screen_stays_on_the_chosen_category_and_never_rotates(): void
    {
        $race = $this->makeRace();
        [$men, $women] = [$this->category($race, 'เดี่ยว ชาย'), $this->category($race, 'เดี่ยว หญิง')];
        $this->racer($race, 'เดี่ยว ชาย', '7', 'ฟ้าใส');
        $this->racer($race, 'เดี่ยว หญิง', '8', 'น้ำฝน');
        $this->pass($race, '7', 'START', '2027-02-20 07:30:00');
        $this->travelTo(CarbonImmutable::parse('2027-02-20 07:31:00'));

        // ยังไม่ได้เลือก: ขึ้นประเภทที่เพิ่งมีคนผ่านประตู
        $screen = Livewire::withQueryParams(['screen' => 'true'])->test(Live::class, ['slug' => $race->slug])
            ->assertSet('category', $men->id)->assertSee('ฟ้าใส')->assertDontSee('น้ำฝน');

        // อีกประเภทเริ่มแข่ง เวลาผ่านไปนาน จอยังอยู่ที่เดิม
        $this->pass($race, '8', 'START', '2027-02-20 07:32:00');

        foreach (['07:32:05', '07:32:20', '07:32:35', '07:47:00'] as $time) {
            $this->travelTo(CarbonImmutable::parse('2027-02-20 '.$time));
            $screen->call('$refresh')->assertSet('category', $men->id)->assertSee('ฟ้าใส')->assertDontSee('น้ำฝน');
        }

        $screen->call('chooseCategory', $women->id)->assertSee('น้ำฝน')->assertDontSee('ฟ้าใส');

        // ลิงก์ที่ระบุประเภทเปิดตรงประเภทนั้น ประเภทที่ไม่มีจริงกลับไปใช้ค่าตั้งต้น
        $this->get(route('race.live', ['slug' => $race->slug, 'screen' => 'true', 'category' => $men->id]))->assertOk()->assertSee('ฟ้าใส')->assertDontSee('น้ำฝน');
        $this->get(route('race.live', ['slug' => $race->slug, 'screen' => 1, 'category' => 999999]))->assertOk()->assertSee('น้ำฝน');
    }

    #[Test]
    public function the_venue_screen_shows_photos_team_names_and_where_each_team_is(): void
    {
        $race = $this->makeRace();
        $race->update(['schedule' => [['time' => '07:00', 'end' => '08:00', 'title' => 'คู่ ผสม', 'category_ids' => [$this->category($race, 'คู่ ผสม')->id]]]]);
        $named = $this->racer($race, 'คู่ ผสม', '21', 'มานะ');
        $plain = $this->racer($race, 'คู่ ผสม', '22', 'ปิติ');
        $named->update(['team_name' => 'สายฟ้าปากน้ำโพ']);
        $named->athletes()->where('position', 1)->update(['photo' => 'race-athletes/1/mana.jpg']);
        $this->travelTo(CarbonImmutable::parse('2027-02-20 07:05:00'));
        $screen = Livewire::withQueryParams(['screen' => '1'])->test(Live::class, ['slug' => $race->slug]);

        // ยังไม่มีใครออกตัว: เลือกประเภทจากช่วงปล่อยตัวตอนนี้ แสดงรูปและชื่อทุกทีม
        $screen->assertSet('category', $this->category($race, 'คู่ ผสม')->id)->assertSee('ปล่อยตัว 07:00–08:00 น.')
            ->assertSeeHtml('/media/race-athletes/1/mana.jpg')->assertSee('สายฟ้าปากน้ำโพ')->assertSee('มานะ & สมหญิง')
            ->assertSee('ปิติ & สมหญิง')->assertSee('BIB 022')->assertDontSee('ผ่านประตูล่าสุด');

        foreach (['START' => '07:10:00', 'ST1-IN' => '07:14:00', 'ST1-OUT' => '07:18:00', 'ST2-IN' => '07:22:00'] as $code => $time) {
            $this->pass($race, '21', $code, '2027-02-20 '.$time);
        }

        foreach (['START' => '07:11:00', 'ST1-IN' => '07:15:00', 'ST1-OUT' => '07:20:00'] as $code => $time) {
            $this->pass($race, '22', $code, '2027-02-20 '.$time);
        }

        $this->travelTo(CarbonImmutable::parse('2027-02-20 07:25:00'));
        $screen->call('$refresh')->assertSeeHtmlInOrder(['สายฟ้าปากน้ำโพ', '15:00', 'เข้า Sled Push', 'ปิติ &amp; สมหญิง', '14:00', 'ออก SkiErg', 'ผ่านประตูล่าสุด'])
            ->assertSee('ผ่านแล้ว 1 จาก 8 สถานี');

        $board = new RaceLiveBoard($race->fresh());
        $states = fn (RaceEntry $e) => array_column($board->stationStates($board->rows()->first(fn ($r) => $r['entry']->id === $e->id)), 'state');
        $this->assertSame(['done', 'in', 'todo', 'todo', 'todo', 'todo', 'todo', 'todo'], $states($named));
        $this->assertSame(['done', 'next', 'todo', 'todo', 'todo', 'todo', 'todo', 'todo'], $states($plain));
        $this->assertSame(['not_started' => 0, 'running' => 2, 'finished' => 0, 'out' => 0], $board->counts($this->category($race, 'คู่ ผสม')->id));
        $this->assertSame(0, $board->counts($this->category($race, 'เดี่ยว ชาย')->id)['running']);

        // ประเภทที่ยังไม่มีผู้แข่งก็เปิดได้
        $screen->call('chooseCategory', $this->category($race, 'คู่ ชาย')->id)->assertSee('ยังไม่มีผู้แข่งที่ชำระแล้วในประเภทนี้');
    }

    #[Test]
    public function the_dashboard_shows_whether_the_race_server_is_connected(): void
    {
        $race = $this->makeRace();
        [, $plain] = RaceTimingToken::issue($race, 'Race server');
        $admin = $this->makeAdmin($this->makeGym());

        $this->actingAs($admin)->get(route('race.monitor', $race->slug))->assertOk()->assertSee('ระบบจับเวลา')->assertSee('ยังไม่เคยเชื่อมต่อ');

        $this->postJson('/api/race-timing/v1/heartbeat', ['readers_online' => 22, 'readers_total' => 24, 'queue_size' => 0], $this->auth($plain))
            ->assertOk()->assertJsonPath('ok', true)->assertJsonStructure(['server_time']);

        $this->actingAs($admin)->get(route('race.monitor', $race->slug))->assertSee('Race server เชื่อมต่ออยู่')->assertSee('เครื่องอ่าน 22/24');

        $this->travel(5)->minutes();
        $this->actingAs($admin)->get(route('race.monitor', $race->slug))->assertSee('Race server ขาดการติดต่อ');
    }

    #[Test]
    public function admins_issue_and_revoke_timing_tokens_from_the_race_page(): void
    {
        $race = $this->makeRace();
        $this->actingAs($this->makeAdmin($this->makeGym()));

        Livewire::test(TimingTokensRelationManager::class, ['ownerRecord' => $race, 'pageClass' => EditRace::class])
            ->callTableAction('issue', data: ['name' => 'Race server หลัก'])
            ->assertNotified('คัดลอกโทเคนเก็บไว้ตอนนี้ ระบบจะไม่แสดงอีก');

        $token = $race->timingTokens()->sole();
        $this->assertSame('Race server หลัก', $token->name);

        Livewire::test(TimingTokensRelationManager::class, ['ownerRecord' => $race, 'pageClass' => EditRace::class])
            ->assertSee('Race server หลัก')
            ->callTableAction('revoke', $token);

        $this->assertNotNull($token->fresh()->revoked_at);
        $this->assertFalse($token->fresh()->isActive());
    }

    #[Test]
    public function the_race_page_says_racing_and_links_to_the_live_page_once_times_come_in(): void
    {
        $race = $this->makeRace(['event_starts_at' => '2027-02-20 09:00', 'event_ends_at' => '2027-02-20 19:00']);
        $page = fn () => $this->get($race->url())->assertOk();

        // เวลาที่ซ้อมไว้ก่อนวันแข่งไม่เปิดปุ่มผลสดให้คนทั่วไป
        $this->pass($race, '7', 'START', '2026-12-15 09:00:00');
        $page()->assertDontSee('ดูการแข่งขันสด');

        $this->travelTo(CarbonImmutable::parse('2027-02-20 09:20'));
        $page()->assertSee('กำลังแข่ง')->assertSee('ดูการแข่งขันสด')->assertSee(route('race.live', $race->slug))->assertDontSee('จบงานแล้ว');

        // เลยเวลาจบที่ตั้งไว้แต่ยังไม่พ้นวัน แข่งช้ากว่ากำหนดก็ยังไม่ขึ้นว่าจบ
        $this->travelTo(CarbonImmutable::parse('2027-02-20 20:00'));
        $this->assertSame('กำลังแข่ง', $race->fresh()->stateLabel());

        $race->forceFill(['results_final_at' => now()])->save();
        $page()->assertSee('จบงานแล้ว')->assertSee('ดูผลการแข่งขัน');

        $race->forceFill(['results_final_at' => null])->save();
        $this->travelTo(CarbonImmutable::parse('2027-02-21 08:00'));
        $this->assertSame('จบงานแล้ว', $race->fresh()->stateLabel());
    }
}
