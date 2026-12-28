<?php

namespace Tests\Feature\Races;

use App\Enums\RaceEntryStatus;
use App\Exceptions\RaceException;
use App\Filament\Resources\Races\Pages\EditRace;
use App\Filament\Resources\Races\RelationManagers\ReadersRelationManager;
use App\Livewire\Race\Cards;
use App\Livewire\Race\Live;
use App\Models\Race;
use App\Models\RaceCard;
use App\Models\RaceEntry;
use App\Models\RaceReader;
use App\Models\RaceTimingToken;
use App\Models\User;
use App\Services\Races\RaceCardService;
use App\Support\RaceCourse;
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
 * ทะเบียนการ์ดและเครื่องอ่าน ตามเอกสาร "การเก็บฐานข้อมูลสำหรับ ESP32 และ Beacon"
 * เว็บเป็นต้นทางของ Minor → ชื่อ → BIB และรับ hit ของเครื่องอ่าน (Reader ID + Minor) มาคำนวณผลสด
 */
class RaceCardTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected Race $race;

    protected User $staff;

    protected string $token;

    protected int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-02-20 06:00'));
        Notification::fake();
        $this->race = $this->makeRace(['registration_opens_at' => '2027-01-01']);
        $this->staff = $this->makeAdmin($this->makeGym());
        [, $this->token] = RaceTimingToken::issue($this->race, 'Race server');
    }

    protected function racer(string $category, string $name, ?string $bib = null): RaceEntry
    {
        $entry = $this->enter($this->category($this->race, $category));
        $entry->update(['status' => RaceEntryStatus::Confirmed, 'confirmed_at' => now(), 'bib' => $bib]);
        $entry->athletes()->where('position', 1)->update(['first_name' => $name]);

        return $entry->fresh('athletes');
    }

    protected function give(RaceEntry $entry, int $minor, int $position = 1): RaceCard
    {
        return app(RaceCardService::class)->register($entry->athletes->firstWhere('position', $position), $minor, $this->staff);
    }

    protected function reader(string $code, ?string $checkpoint): RaceReader
    {
        return $this->race->readers()->create(['code' => $code, 'checkpoint' => $checkpoint]);
    }

    /** payload ของ MQTT hyb/reader/<Reader-ID>/hit ตามเอกสาร */
    protected function hit(string $reader, int $minor, string $time, array $more = []): array
    {
        return array_merge([
            'r' => $reader, 'b' => $minor, 't' => CarbonImmutable::parse($time)->getTimestampMs(),
            'rssi' => -48, 'p' => 1, 'd' => 120, 'boot' => 123, 'seq' => ++$this->seq,
        ], $more);
    }

    protected function send(array $hits)
    {
        return $this->postJson('/api/race-timing/v1/hits', ['hits' => $hits], ['Authorization' => 'Bearer '.$this->token]);
    }

    protected function board(string $now, bool $rehearsal = false): RaceLiveBoard
    {
        return new RaceLiveBoard($this->race->fresh(), CarbonImmutable::parse($now), $rehearsal);
    }

    #[Test]
    public function staff_register_one_card_per_athlete_and_a_taken_card_names_its_holder(): void
    {
        $solo = $this->racer('เดี่ยว ชาย', 'สมชาย');
        $pair = $this->racer('คู่ ผสม', 'มานะ', '012');

        $card = $this->give($solo, 45);
        $this->assertSame('45', $solo->fresh()->bib, 'ยังไม่มี BIB ใช้เลขการ์ดตามผังสนาม');
        $this->assertSame('045', $solo->fresh()->bibLabel());
        $this->assertNull($card->verified_at);

        try {
            $this->give($pair, 45);
            $this->fail('การ์ดซ้ำข้ามทีมต้องไม่ผ่าน');
        } catch (RaceException $e) {
            $this->assertStringContainsString('สมชาย', $e->getMessage());
            $this->assertStringContainsString('BIB 045', $e->getMessage());
        }

        // เลขใหญ่กว่า 3 หลักใช้เป็นการ์ดได้ (ตัวอย่างในเอกสารใช้ 20543) แต่ไม่ใช้เป็น BIB
        $other = $this->racer('เดี่ยว หญิง', 'วันดี');
        $this->give($other, 20543);
        $this->assertSame('1', $other->fresh()->bib);

        // ทีมคู่: คนละใบ หรือสองใบเลขเดียวกันก็ได้
        $this->give($pair, 101);
        $this->give($pair, 101, 2);
        $this->assertSame(2, $pair->heldCards()->count());

        foreach ([0, 65536] as $bad) {
            try {
                $this->give($solo, $bad);
                $this->fail('Minor นอกช่วง 16 บิตต้องไม่ผ่าน');
            } catch (RaceException) {
                $this->assertSame(45, $solo->heldCards()->sole()->minor);
            }
        }

        $member = $this->makeRacer();
        $this->expectException(RaceException::class);
        app(RaceCardService::class)->register($solo->athletes->first(), 46, $member);
    }

    #[Test]
    public function a_cancelled_entry_does_not_hold_its_card(): void
    {
        $gone = $this->racer('เดี่ยว ชาย', 'สมชาย');
        $this->give($gone, 45);
        $gone->update(['status' => RaceEntryStatus::Cancelled]);
        $next = $this->racer('เดี่ยว ชาย', 'มานะ');

        $this->give($next, 45);

        $this->assertNotNull($gone->cards()->sole()->released_at);
        $this->expectException(RaceException::class);
        $this->give($gone, 46);
    }

    #[Test]
    public function the_race_server_pulls_the_registry_in_the_documents_field_names(): void
    {
        $solo = $this->racer('เดี่ยว ชาย', 'สมชาย', '1');
        $this->give($solo, 20543);
        $pair = $this->racer('คู่ ผสม', 'มานะ', '12');
        $this->give($pair, 60);
        $this->give($pair, 60, 2);
        $auth = ['Authorization' => 'Bearer '.$this->token];

        $response = $this->getJson('/api/race-timing/v1/tags', $auth)->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('tags.0.minor', 60)
            ->assertJsonPath('tags.1.minor', 20543)
            ->assertJsonPath('tags.1.major', 1)
            ->assertJsonPath('tags.1.ownerName', 'สมชาย ใจดี')
            ->assertJsonPath('tags.1.bibNumber', 1)
            ->assertJsonPath('tags.1.bibLabel', '001')
            ->assertJsonMissingPath('tags.0.phone');
        $this->assertStringContainsString(' & ', $response->json('tags.0.ownerName'), 'สองใบเลขเดียวกันรวมเป็นรายการเดียว');

        $this->get('/api/race-timing/v1/tags', $auth + ['If-None-Match' => $response->headers->get('ETag')])->assertStatus(304);
        $this->assertNotNull($this->race->timingTokens()->sole()->registry_pulled_at);

        $this->getJson('/api/race-timing/v1/start-list', $auth)
            ->assertJsonPath('data.0.bib_label', '001')
            ->assertJsonPath('data.0.card_minor', 20543)
            ->assertJsonPath('data.1.card_minors', [60]);

        $this->getJson('/api/race-timing/v1/tags')->assertUnauthorized();
    }

    #[Test]
    public function mqtt_hits_become_live_results_through_the_card_registry_and_the_reader_map(): void
    {
        // Reader ID ตามเอกสาร: ประตูเดียวใช้ออกตัวและเส้นชัย และมีเครื่องอ่านแค่สถานี 1 กับ 8
        foreach (['A1' => 'START-FINISH', 'B1' => 'START-FINISH', 'A2' => 'ST1-IN', 'B2' => 'ST1-IN', 'A3' => 'ST1-OUT', 'A8' => 'ST8-IN', 'A9' => 'ST8-OUT'] as $code => $point) {
            $this->reader($code, $point);
        }

        $a = $this->racer('เดี่ยว ชาย', 'เอ');
        $b = $this->racer('เดี่ยว ชาย', 'บี');
        $this->give($a, 20543);
        $this->give($b, 77);
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:30'));

        $hits = [
            $this->hit('A1', 20543, '07:29:50'), $this->hit('B1', 20543, '07:30:00.500'),
            $this->hit('A2', 20543, '07:33:00.500'), $this->hit('B2', 20543, '07:33:01'),
            $this->hit('A1', 20543, '07:34:00'), // วิ่งผ่านประตูร่วมกลางทาง ยังไม่ใช่เส้นชัย
            $this->hit('A3', 20543, '07:36:00.500'), $this->hit('A8', 20543, '08:10:00.500'), $this->hit('A9', 20543, '08:20:00.500'),
            $this->hit('B1', 20543, '08:21:00.750'), $this->hit('A1', 20543, '08:21:05'),
            $this->hit('A1', 77, '07:31:00'), $this->hit('A2', 77, '07:35:00'),
        ];
        $this->send($hits)->assertOk()->assertJsonPath('accepted', 12)->assertJsonPath('rejected', [])
            ->assertJsonPath('unmatched_minors', [])->assertJsonPath('unmapped_readers', []);
        $this->send($hits)->assertOk()->assertJsonPath('accepted', 0)->assertJsonPath('duplicates', 12);

        $board = $this->board('2027-02-20 08:30');
        $rows = $board->rows()->keyBy(fn ($r) => $r['entry']->id);
        $this->assertSame(['finished', 3060250, 1], [$rows[$a->id]['status'], $rows[$a->id]['total_ms'], $rows[$a->id]['rank']]);
        $this->assertSame(180000, $rows[$a->id]['splits']['ST1-IN']);
        $this->assertSame(['running', 'ST1-IN'], [$rows[$b->id]['status'], $rows[$b->id]['last_code']]);

        // แสดงเฉพาะช่วงที่วัดได้จริง สถานี 2–7 ที่ไม่มีเครื่องอ่านรวมเป็นช่วงเดียว
        $this->assertSame(['วิ่ง 1', 'SkiErg', 'วิ่ง 2–8 + สถานี 2–7', 'Wall Ball', 'วิ่งเข้าเส้นชัย'], array_column($board->segmentsFor($rows[$a->id]), 'label'));
        $this->assertSame([180000, 180000, 2040000, 600000, 60250], array_column($board->segmentsFor($rows[$a->id]), 'ms'));
        $this->assertSame(1, $board->legs()[0]['station']['count'], 'บีอยู่ในสถานี SkiErg');
    }

    #[Test]
    public function correcting_the_reader_map_recalculates_past_times(): void
    {
        $entry = $this->racer('เดี่ยว ชาย', 'เอ');
        $this->give($entry, 45);
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:00'));

        $this->send([$this->hit('A1', 45, '07:30:00'), $this->hit('B7', 45, '07:35:00'), $this->hit('ST1-OUT-A', 45, '07:40:00')])
            ->assertJsonPath('unmapped_readers', ['A1', 'B7']);
        $this->assertSame('ST1-OUT', $this->race->readers()->where('code', 'ST1-OUT-A')->value('checkpoint'), 'ชื่อที่บอกจุดอยู่แล้วจับคู่ให้เอง');
        $this->assertSame(['A1', 'B7'], $this->board('2027-02-20 08:00')->timing()['unmapped_readers']);

        $this->race->readers()->where('code', 'A1')->update(['checkpoint' => 'START']);
        $this->race->readers()->where('code', 'B7')->update(['checkpoint' => 'ST1-IN']);

        $row = $this->board('2027-02-20 08:00')->rows()->first();
        $this->assertSame(['running', 'ST1-OUT', 300000], [$row['status'], $row['last_code'], $row['splits']['ST1-IN']]);
    }

    #[Test]
    public function an_unregistered_card_is_never_guessed_as_someone_else(): void
    {
        $this->reader('A1', 'START');
        $this->reader('A2', 'ST1-IN');
        $holder = $this->racer('เดี่ยว ชาย', 'เจ้าของ BIB 45', '45');
        $late = $this->racer('เดี่ยว ชาย', 'มาช้า');
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:00'));

        // ยังไม่มีใครลงทะเบียนการ์ด: Minor = BIB ตามผังสนาม
        $this->send([$this->hit('A1', 45, '07:30:00')])->assertJsonPath('unmatched_minors', []);
        $this->assertSame('running', $this->board('2027-02-20 08:00')->rows()->first()['status']);

        // เริ่มใช้ทะเบียนแล้ว เจ้าของ BIB 45 ถือการ์ด 200 การ์ด 45 จึงไม่ใช่ของเขา
        $this->give($holder, 200);
        $this->send([$this->hit('A2', 45, '07:35:00')])->assertJsonPath('unmatched_minors', [45]);
        $board = $this->board('2027-02-20 08:00');
        $this->assertSame('not_started', $board->rows()->first()['status']);
        $this->assertSame([45], $board->timing()['unknown_minors']);

        // ลงทะเบียนการ์ด 45 ทีหลัง เวลาที่อ่านไว้ก่อนหน้าขึ้นให้คนที่ถือจริง
        $this->give($late, 45);
        $rows = $this->board('2027-02-20 08:00')->rows()->keyBy(fn ($r) => $r['entry']->id);
        $this->assertSame(['running', 'ST1-IN'], [$rows[$late->id]['status'], $rows[$late->id]['last_code']]);
    }

    #[Test]
    public function times_follow_the_person_when_a_card_is_replaced_returned_or_given_by_mistake(): void
    {
        foreach (['A1' => 'START', 'A2' => 'ST1-IN', 'A3' => 'ST1-OUT'] as $code => $point) {
            $this->reader($code, $point);
        }

        $a = $this->racer('เดี่ยว ชาย', 'เอ');
        $b = $this->racer('เดี่ยว ชาย', 'บี');
        $c = $this->racer('เดี่ยว ชาย', 'ซี');
        $this->give($a, 45);
        $wrong = $this->give($b, 50);
        app(RaceCardService::class)->release($wrong, $this->staff, RaceCard::MISTAKE);
        $this->give($b, 51);

        // การ์ดเอหลุดกลางทาง เปลี่ยนเป็น 90 ตอน 07:34
        $this->travelTo(CarbonImmutable::parse('2027-02-20 07:34'));
        $this->give($a, 90);
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:00'));
        $this->send([
            $this->hit('A1', 45, '07:30:00'), $this->hit('A2', 45, '07:33:00'),
            $this->hit('A3', 45, '07:35:00'), // การ์ดที่หลุดถูกเก็บผ่านประตู ไม่ใช่เอ
            $this->hit('A3', 90, '07:37:00'),
            $this->hit('A1', 50, '07:30:00'), // ลงผิดคน ไม่นับเป็นของบี
        ]);

        $rows = $this->board('2027-02-20 08:00')->rows()->keyBy(fn ($r) => $r['entry']->id);
        $this->assertSame(['ST1-IN' => 180000, 'ST1-OUT' => 420000], array_intersect_key($rows[$a->id]['splits'], ['ST1-IN' => 1, 'ST1-OUT' => 1]));
        $this->assertSame('not_started', $rows[$b->id]['status']);
        $this->assertSame([RaceCard::REPLACED, 90], [$a->cards()->orderBy('id')->first()->release_reason, $a->heldCards()->sole()->minor]);

        // คืนแล้วไปอยู่กับคนใหม่ เวลาหลังจากนั้นเป็นของคนใหม่
        app(RaceCardService::class)->returnByMinor($this->race, 90, $this->staff, confirmed: true);
        $this->give($c, 90);
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:30'));
        $this->send([$this->hit('A1', 90, '08:10:00'), $this->hit('A2', 90, '08:14:00')]);
        $rows = $this->board('2027-02-20 08:30')->rows()->keyBy(fn ($r) => $r['entry']->id);
        $this->assertSame(240000, $rows[$c->id]['splits']['ST1-IN']);
        $this->assertSame(180000, $rows[$a->id]['splits']['ST1-IN']);
    }

    #[Test]
    public function bad_hits_are_refused_one_by_one(): void
    {
        $this->send([
            $this->hit('A1', 45, '06:00:00'),
            ['r' => 'A1', 'b' => 0, 't' => now()->getTimestampMs(), 'boot' => 1, 'seq' => 9001],
            ['r' => 'A1', 'b' => 45, 't' => 5000, 'boot' => 1, 'seq' => 9002], // นาฬิกาเครื่องอ่านยังไม่ได้ตั้ง (ปี 1970)
            ['r' => '', 'b' => 45, 't' => now()->getTimestampMs(), 'boot' => 1, 'seq' => 9003],
            ['b' => ['x'], 'r' => 'A1', 't' => 'soon', 'boot' => 1, 'seq' => 9004],
            ['r' => 'A1', 'b' => 45, 't' => now()->getTimestampMs()], // ไม่มี boot/seq ใช้เวลาแทน
        ])->assertOk()->assertJsonPath('accepted', 2)
            ->assertJsonPath('rejected.*.index', [1, 2, 3, 4])
            ->assertJsonPath('rejected.0.reason', 'invalid_minor')
            ->assertJsonPath('rejected.1.reason', 'time_out_of_range');

        $this->send([])->assertUnprocessable();
        $this->postJson('/api/race-timing/v1/hits', ['hits' => [$this->hit('A1', 45, '06:00')]])->assertUnauthorized();
    }

    #[Test]
    public function rehearsal_times_stay_out_of_the_public_page_and_out_of_race_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-10 14:00'));
        $this->reader('A1', 'START');
        $this->reader('A2', 'ST1-IN');
        $entry = $this->racer('เดี่ยว ชาย', 'เอ');
        $this->give($entry, 45);

        Livewire::actingAs($this->staff)->test(ReadersRelationManager::class, ['ownerRecord' => $this->race, 'pageClass' => EditRace::class])
            ->callTableAction('countFromNow');
        $this->race->refresh();
        $this->travel(10)->minutes();
        $this->send([$this->hit('A1', 45, '2027-02-10 14:05'), $this->hit('A2', 45, '2027-02-10 14:08')])->assertJsonPath('accepted', 2);

        $this->assertSame('running', $this->board('2027-02-10 14:10', rehearsal: true)->rows()->first()['status']);
        $this->assertSame('not_started', $this->board('2027-02-10 14:10')->rows()->first()['status']);
        auth()->logout();
        Livewire::test(Live::class, ['slug' => $this->race->slug])->assertDontSee('กำลังซ้อม')->assertSee('ยังไม่เริ่มแข่ง');
        Livewire::actingAs($this->staff)->test(Live::class, ['slug' => $this->race->slug])->assertSee('กำลังซ้อม')->assertSee('เข้า SkiErg');

        // ถึงวันแข่ง เวลาซ้อมหายไปเองแม้ลืมกดเลิกซ้อม
        $this->travelTo(CarbonImmutable::parse('2027-02-20 07:00'));
        $this->assertSame('not_started', $this->board('2027-02-20 07:00', rehearsal: true)->rows()->first()['status']);

        // เช้าวันแข่งทดสอบเสร็จแล้วกดเริ่มนับใหม่
        $this->send([$this->hit('A1', 45, '2027-02-20 06:30')]);
        $this->assertSame('running', $this->board('2027-02-20 07:00')->rows()->first()['status']);
        $this->race->update(['timing_from_at' => now()]);
        $this->assertSame('not_started', $this->board('2027-02-20 07:00')->rows()->first()['status']);
    }

    #[Test]
    public function heartbeats_report_each_reader_and_the_dashboard_lists_what_needs_fixing(): void
    {
        $this->reader('A1', 'START-FINISH');
        $entry = $this->racer('เดี่ยว ชาย', 'เอ');
        $entry->update(['checked_in_at' => now()]);
        $other = $this->racer('เดี่ยว ชาย', 'บี');
        $this->give($other, 46);

        $this->postJson('/api/race-timing/v1/heartbeat', ['queue_size' => 3, 'readers' => [
            ['id' => 'A1', 'online' => true],
            ['id' => 'B1', 'online' => false, 'last_seen_at' => now()->subMinutes(4)->toIso8601String()],
        ]], ['Authorization' => 'Bearer '.$this->token])->assertOk();
        $this->assertTrue($this->race->readers()->where('code', 'A1')->sole()->isOnline());
        $this->assertFalse($this->race->readers()->where('code', 'B1')->sole()->isOnline());

        $this->send([$this->hit('B1', 999, '05:59:00'), $this->hit('A1', 46, '05:59:30')]);

        $this->actingAs($this->staff)->get(route('race.monitor', $this->race->slug))->assertOk()
            ->assertSee('เครื่องอ่าน 1/2')->assertSee('คิวค้างส่ง 3')
            ->assertSee('การ์ดที่ไม่อยู่ในทะเบียน 1 ใบ')->assertSee('Minor 999')
            ->assertSee('เครื่องอ่านที่ยังไม่จับคู่จุด 1 ตัว')->assertSee('เช็กอินแล้วแต่การ์ดยังไม่ครบ 1 ใบสมัคร')
            ->assertSee('ออกตัวและเส้นชัย')->assertSee('ออนไลน์ 1 จาก 2 ตัว');
    }

    #[Test]
    public function the_desk_page_finds_racers_registers_cards_and_takes_them_back(): void
    {
        $pair = $this->racer('คู่ ผสม', 'มานะ', '12');
        $solo = $this->racer('เดี่ยว ชาย', 'สมชาย', '7');
        $this->actingAs($this->makeRacer())->get(route('race.cards', $this->race->slug))->assertForbidden();
        $this->actingAs($this->staff)->get(route('race.cards', $this->race->slug))->assertOk()->assertSee('ลงทะเบียนการ์ดจับเวลา')->assertSee('012');

        [$first, $second] = $pair->athletes->sortBy('position')->values()->all();
        $desk = Livewire::actingAs($this->staff)->test(Cards::class, ['slug' => $this->race->slug])
            ->set('search', $pair->reference)->call('submitSearch')->assertSet('selected', $pair->reference)
            ->set('minor.'.$first->id, 'abc')->call('register', $first->id)->assertSee('ตัวเลขเท่านั้น')
            ->set('minor.'.$first->id, '101')->call('register', $first->id)->assertDispatched('focus-card')
            ->set('minor.'.$second->id, '102')->call('register', $second->id)->assertDispatched('focus-search')->assertSee('ทั้งทีมมีการ์ดครบแล้ว')
            ->call('checkIn')
            // BIB พิมพ์แบบไหนก็เจอ
            ->call('clear')->set('search', '007')->call('submitSearch')->assertSet('selected', $solo->reference);
        $this->assertNotNull($pair->fresh()->checked_in_at);

        // การ์ดของคนที่ยังไม่ได้แข่ง: บอกชื่อคนที่ถือและยังไม่ลงให้
        $mine = $solo->athletes->first();
        $desk->set('minor.'.$mine->id, '101')->call('register', $mine->id)->assertSee('การ์ด 101 ยังเป็นของ มานะ')->assertSee('เลขผิด ใส่ใหม่')->call('confirmNo')->assertDontSee('ยังเป็นของ');
        $this->assertSame(0, $solo->cards()->count());

        // ส่ง id ผู้แข่งของใบอื่นที่ไม่ได้เปิดอยู่ไม่ได้
        $this->assertThrows(fn () => $desk->call('register', $first->id, 300));

        $desk->call('setMode', 'return')->assertSee('ยังไม่คืน')
            ->set('returning', '101')->call('returnCard')->assertSee('รับคืนการ์ด 101')
            ->set('returning', '101')->call('returnCard')->assertSee('คืนไปแล้ว')
            ->set('returning', '555')->call('returnCard')->assertSee('ไม่พบการ์ด 555');
        $this->assertSame([102], $this->race->cards()->held()->pluck('minor')->all());
    }

    #[Test]
    public function a_desk_reader_shows_the_card_in_front_of_it_and_proves_it_is_real(): void
    {
        $this->reader('DESK-1', RaceCourse::DESK);
        $entry = $this->racer('เดี่ยว ชาย', 'สมชาย', '7');
        $athlete = $entry->athletes->first();

        $this->send([
            $this->hit('DESK-1', 210, '06:00:00', ['rssi' => -70]),
            $this->hit('DESK-1', 211, '06:00:00', ['rssi' => -35]),
            $this->hit('DESK-1', 212, '05:50:00', ['rssi' => -30]), // ค้างคิวมา ไม่ได้วางอยู่ตอนนี้
        ])->assertJsonPath('accepted', 3);
        $this->assertSame(0, $this->race->passings()->count(), 'โต๊ะลงทะเบียนไม่ใช่เวลาแข่ง');
        $this->assertSame([211, 210], app(RaceCardService::class)->nearby($this->race)->pluck('minor')->all(), 'ใบที่ใกล้ที่สุดขึ้นก่อน');

        Livewire::actingAs($this->staff)->test(Cards::class, ['slug' => $this->race->slug])
            ->call('choose', $entry->reference)->assertSee('แตะเพื่อใช้ใบนี้')
            ->call('register', $athlete->id, 211)->assertSee('เครื่องอ่านเห็นแล้ว');
        $this->assertNotNull($entry->heldCards()->sole()->verified_at);

        // พิมพ์เลขเอง: ยังไม่ยืนยันจนกว่าเครื่องอ่านจะเห็น
        $typed = $this->give($this->racer('เดี่ยว ชาย', 'มานะ'), 300);
        $this->assertNull($typed->verified_at);
        $this->send([$this->hit('DESK-1', 300, '06:00:00')]);
        $this->assertNotNull($typed->fresh()->verified_at);

        // ไม่มีเครื่องอ่านที่โต๊ะ: จุดไหนในสนามเห็นหลังลงทะเบียนก็ยืนยันได้ เวลาก่อนลงทะเบียนเป็นของคนอื่น
        $this->reader('A1', RaceCourse::START);
        $other = $this->give($this->racer('เดี่ยว ชาย', 'ปิติ'), 301);
        $this->send([$this->hit('A1', 301, '05:59:00')]);
        $this->assertNull($other->fresh()->verified_at);
        $this->send([$this->hit('A1', 301, '06:00:01')]);
        $this->assertNotNull($other->fresh()->verified_at);
    }

    #[Test]
    public function bibs_are_issued_in_category_order_without_touching_existing_numbers(): void
    {
        $kept = $this->racer('เดี่ยว ชาย', 'มีแล้ว', '2');
        $first = $this->racer('เดี่ยว ชาย', 'หนึ่ง');
        $second = $this->racer('เดี่ยว ชาย', 'สอง');
        $unpaid = $this->enter($this->category($this->race, 'เดี่ยว หญิง'));

        Livewire::actingAs($this->staff)->test(Cards::class, ['slug' => $this->race->slug])->assertSee('ออก BIB ให้ครบ')->call('issueBibs')->assertDontSee('ออก BIB ให้ครบ');

        $this->assertSame(['2', '1', '3', null], [$kept->fresh()->bib, $first->fresh()->bib, $second->fresh()->bib, $unpaid->fresh()->bib]);
    }

    #[Test]
    public function admins_map_readers_to_stations(): void
    {
        $this->actingAs($this->staff);
        $open = fn () => Livewire::test(ReadersRelationManager::class, ['ownerRecord' => $this->race, 'pageClass' => EditRace::class]);
        $open()->callTableAction('create', data: ['code' => 'A1', 'checkpoint' => 'START-FINISH'])->assertHasNoTableActionErrors();
        $open()->callTableAction('create', data: ['code' => 'A1', 'checkpoint' => 'ST1-IN'])->assertHasTableActionErrors(['code']);

        $reader = $this->race->readers()->sole();
        $open()->callTableAction('edit', $reader, data: ['checkpoint' => 'ST4-OUT', 'note' => 'เลน A'])->assertHasNoTableActionErrors()
            ->assertSee('สถานี 4 Burpee Broad Jump · ออก');
        $this->assertSame('ST4-OUT', $reader->fresh()->checkpoint);
    }

    /** ทีมคู่ผ่านออกตัวและสถานีสุดท้ายแล้ว เหลือเข้าเส้นชัย */
    protected function pairNearFinish(?int $second = 102): RaceEntry
    {
        foreach (['A1' => 'START-FINISH', 'A8' => 'ST8-IN', 'A9' => 'ST8-OUT'] as $code => $point) {
            $this->race->readers()->firstOrCreate(['code' => $code], ['checkpoint' => $point]);
        }

        $pair = $this->racer('คู่ ผสม', 'มานะ', '12');
        $this->give($pair, 101);
        $second && $this->give($pair, $second, 2);
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:22'));
        $this->send([
            $this->hit('A1', 101, '07:30:00'), $this->hit('A1', $second ?? 101, '07:30:01'),
            $this->hit('A8', 101, '08:10:00'), $this->hit('A9', $second ?? 101, '08:20:00'), $this->hit('A9', 101, '08:20:02'),
        ])->assertJsonPath('rejected', []);

        return $pair;
    }

    #[Test]
    public function a_pairs_clock_stops_when_the_second_partner_crosses_the_line(): void
    {
        $pair = $this->pairNearFinish();
        $this->send([$this->hit('A1', 101, '08:21:00'), $this->hit('A1', 101, '08:21:03')]);

        // คนแรกเข้าแล้ว ทีมยังวิ่งอยู่ คนแรกอ่านซ้ำไม่ใช่คนที่สอง
        $board = $this->board('2027-02-20 08:22');
        $row = $board->rows()->first();
        $this->assertSame(['running', null, 'รอคนที่สองเข้าเส้นชัย'], [$row['status'], $row['total_ms'], $board->progressLabel($row)]);
        $this->assertSame([$pair->athletes->firstWhere('position', 2)->id], $row['partner']['athletes']);
        Livewire::test(Live::class, ['slug' => $this->race->slug])->assertSee('รอคนที่สองเข้าเส้นชัย');

        // คนแรกคืนการ์ดก่อนคนที่สองเข้า ก็ยังนับครบสองคน
        app(RaceCardService::class)->returnByMinor($this->race, 101, $this->staff);
        $this->send([$this->hit('A1', 102, '08:21:40.500'), $this->hit('A1', 102, '08:21:44')]);
        $row = $this->board('2027-02-20 08:23')->rows()->first();
        $this->assertSame(['finished', 3099500, null], [$row['status'], $row['total_ms'], $row['partner']]);
        // จุดระหว่างทางใช้เวลาของใบหลัง (08:20:02) ออกตัวใช้ครั้งสุดท้ายก่อนไปจุดถัดไป
        $this->assertSame(3001000, $row['splits']['ST8-OUT']);
    }

    #[Test]
    public function a_pair_passes_a_point_only_when_both_cards_are_seen_close_together(): void
    {
        foreach (['A1' => 'START-FINISH', 'A2' => 'ST1-IN', 'A3' => 'ST1-OUT'] as $code => $point) {
            $this->race->readers()->firstOrCreate(['code' => $code], ['checkpoint' => $point]);
        }

        $pair = $this->racer('คู่ ผสม', 'มานะ', '12');
        $this->give($pair, 101);
        $this->give($pair, 102, 2);
        $second = $pair->athletes->firstWhere('position', 2)->id;
        $this->travelTo(CarbonImmutable::parse('2027-02-20 09:00'));
        $row = function (string $now) use (&$board) {
            return ($board = $this->board('2027-02-20 '.$now))->rows()->first();
        };

        // แตะใบเดียว ทีมยังไม่ออกตัว
        $this->send([$this->hit('A1', 101, '07:30:00')]);
        $r = $row('07:30:05');
        $this->assertSame(['not_started', null, 'รอคนที่สองออกตัว', [$second]], [$r['status'], $r['start_at'], $board->progressLabel($r), $r['waiting']['athletes']]);

        // อีกใบมาหลังเกินหนึ่งนาที ยังไม่ถือว่าพร้อมกัน พอเห็นใกล้กันจึงเริ่มจับเวลาจากใบหลัง
        $this->send([$this->hit('A1', 102, '07:31:30')]);
        $this->assertNull($row('07:31:35')['start_at']);
        $this->send([$this->hit('A1', 101, '07:32:10'), $this->hit('A1', 102, '07:32:14.500')]);
        $r = $row('07:32:20');
        $this->assertSame(['running', '07:32:14', null, 'ออกตัว'], [$r['status'], $r['start_at']->format('H:i:s'), $r['waiting'], $board->progressLabel($r)]);

        // คนแรกถึงสถานี 1 ก่อน ทีมยังอยู่ช่วงวิ่ง คู่ตามมาทันจึงนับ
        $this->send([$this->hit('A2', 102, '07:38:00')]);
        $r = $row('07:38:10');
        $this->assertSame(['START', 'รอคนที่สอง'.$board->checkpointLabel('ST1-IN')], [$r['last_code'], $board->progressLabel($r)]);
        Livewire::test(Live::class, ['slug' => $this->race->slug])->assertSee('รอคนที่สอง');
        $this->travelTo(CarbonImmutable::parse('2027-02-20 07:42'));
        $this->actingAs($this->staff)->get(route('race.monitor', $this->race->slug))->assertSee('ทีมคู่ที่เห็นการ์ดไม่ครบสองใบ 1 ทีม');
        $this->travelTo(CarbonImmutable::parse('2027-02-20 09:00'));

        // การ์ดของอีกคนอ่านไม่ติดที่สถานี 1 เลย แต่ทั้งคู่ออกจากสถานีพร้อมกัน จุดที่ขาดเติมให้เอง
        $this->send([$this->hit('A3', 101, '07:45:00'), $this->hit('A3', 102, '07:45:20')]);
        $r = $row('07:46:00');
        $this->assertSame(['ST1-OUT', 345500, 785500, null], [$r['last_code'], $r['splits']['ST1-IN'], $r['splits']['ST1-OUT'], $r['waiting']]);

        // ปรับช่วงห่างในหลังบ้านแล้วคำนวณใหม่ทันที
        $this->race->update(['pair_gap_seconds' => 10]);
        $this->assertSame('START', $row('07:46:00')['last_code']);

        // คืนการ์ดของคู่ที่ไม่แข่งต่อ ทีมนับจากใบที่เหลือ
        $this->race->update(['pair_gap_seconds' => 60]);
        $this->travelTo(CarbonImmutable::parse('2027-02-20 07:50'));
        app(RaceCardService::class)->returnByMinor($this->race, 102, $this->staff, confirmed: true);
        $this->travelTo(CarbonImmutable::parse('2027-02-20 09:00'));
        $this->send([$this->hit('A2', 101, '07:55:00')]);
        $this->assertNull($row('07:56:00')['waiting']);
    }

    #[Test]
    public function a_pair_that_cannot_be_told_apart_stops_at_the_first_card_and_staff_are_warned(): void
    {
        $pair = $this->pairNearFinish(101);
        $this->send([$this->hit('A1', 101, '08:21:00')]);
        $this->assertSame(3059000, $this->board('2027-02-20 08:22')->rows()->first()['total_ms']);
        $this->actingAs($this->staff)->get(route('race.monitor', $this->race->slug))->assertSee('ทีมคู่ที่การ์ดสองใบเลขเดียวกัน 1 ทีม');

        // โต๊ะเตือนตั้งแต่ตอนลงการ์ด และเปลี่ยนเป็นคนละเลขแล้วไม่เตือนอีก
        [$first, $second] = $pair->athletes->sortBy('position')->values()->all();
        $desk = Livewire::actingAs($this->staff)->test(Cards::class, ['slug' => $this->race->slug])->call('choose', $pair->reference)
            ->call('register', $second->id, 150)->assertDontSee('เหมือนกัน')
            ->call('register', $second->id, 101)->assertSee('การ์ดสองใบของทีมนี้เป็นเลข 101 เหมือนกัน');
        $desk->call('register', $first->id, 151)->assertDontSee('เหมือนกัน');
    }

    #[Test]
    public function a_pair_with_only_one_card_or_a_bib_from_the_race_server_finishes_on_that_read(): void
    {
        $this->pairNearFinish(null);
        $this->send([$this->hit('A1', 101, '08:21:00')]);
        $this->assertSame('finished', $this->board('2027-02-20 08:22')->rows()->first()['status']);

        // การ์ดคนที่สองลงทะเบียนตามมาทีหลัง ผลกลับเป็นรอ แล้ว Race server ยืนยันเวลาของทีมด้วย BIB ได้
        $this->give(RaceEntry::where('bib', '12')->sole(), 102, 2);
        $this->assertSame('running', $this->board('2027-02-20 08:22')->rows()->first()['status']);
        $this->postJson('/api/race-timing/v1/passings', ['passings' => [['id' => 'rs-1', 'bib' => '012', 'checkpoint' => 'FINISH', 'at' => '2027-02-20T08:21:30+07:00']]], ['Authorization' => 'Bearer '.$this->token])->assertJsonPath('accepted', 1);
        // การ์ดใบเดียวอ่านที่จุดออกตัวครั้งสุดท้าย 07:30:01
        $this->assertSame(3089000, $this->board('2027-02-20 08:22')->rows()->first()['total_ms']);
    }

    /** วิ่งหนึ่งช่วงตามผังสนาม: ผ่านจุดนับรอบ ทางเข้า ทางออก และจุดออกตัวทุกรอบ แล้วเข้าสถานี */
    private function leg(int $minor, CarbonImmutable $from, int $laps, bool $station = true): array
    {
        $hits = [];
        $see = function (string $gate, CarbonImmutable $at) use (&$hits, $minor) {
            $hits[] = $this->hit($gate, $minor, $at->format('H:i:s'));
        };

        for ($n = 1; $n <= $laps; $n++) {
            $from = $from->addSeconds(30);
            $see('L', $from);
            $see('I', $from->addSeconds(3));
            $see('O', $from->addSeconds(4));
            $n < $laps && $see('S', $from->addSeconds(10));
        }

        if ($station) {
            $see('O', $from = $from->addSeconds(90));
            $see('S', $from->addSeconds(7));
        }

        return [$hits, $from];
    }

    #[Test]
    public function laps_decide_when_a_racer_enters_a_station_and_when_the_race_ends(): void
    {
        foreach (['S' => 'START', 'L' => 'LAP', 'I' => 'STATION-IN', 'O' => 'STATION-OUT'] as $code => $point) {
            $this->reader($code, $point);
        }

        $entry = $this->racer('เดี่ยว ชาย', '012');
        app(RaceCardService::class)->register($entry->athletes->first(), 101, $this->staff);
        $t = CarbonImmutable::parse('2027-02-20 08:00:00');
        $this->travelTo($t->addHours(4));
        $this->send([$this->hit('S', 101, '08:00:00')]);
        $row = fn () => $this->board('2027-02-20 12:00')->rows()->first();
        $label = fn () => $this->board('2027-02-20 12:00')->progressLabel($row());

        [$hits, $end] = $this->leg(101, $t, 3, station: false);
        $this->send($hits);
        $this->assertSame(['running', 'START', 'วิ่งแล้ว 3/5 รอบ'], [$row()['status'], $row()['last_code'], $label()], 'วิ่งผ่านทางเข้าสถานียังไม่ใช่การเข้า');
        $this->assertSame('next', $this->board('2027-02-20 12:00')->stationStates($row())[0]['state']);

        [$hits] = $this->leg(101, $end, 2);
        $this->send(array_slice($hits, 0, -2));
        $this->assertSame('ST1-IN', $row()['last_code']);
        $this->race->passings()->delete();

        $all = [$this->hit('S', 101, '08:00:00')];

        for ($leg = 1; $leg <= 8; $leg++) {
            [$hits, $t] = $this->leg(101, $t, $leg === 3 ? 4 : 5);
            $all = [...$all, ...$hits];
        }

        [$last, $t] = $this->leg(101, $t, 5, station: false);
        collect([...$all, ...array_slice($last, 0, -3)])->chunk(100)->each(fn ($c) => $this->send($c->values()->all()));
        $this->assertSame(['running', 'ST8-OUT', 'วิ่งเข้าเส้นชัย 4/5 รอบ'], [$row()['status'], $row()['last_code'], $label()]);

        $this->actingAs($this->staff)->get(route('race.monitor', $this->race->slug))
            ->assertSee('นับรอบวิ่งได้ไม่ครบ 1 ใบ')->assertSee('4/5 รอบก่อนเข้า Sled Pull')->assertSee('น่าจะเข้าเส้นชัยแล้วแต่นับรอบไม่ครบ 1 ใบ');

        // รอบสุดท้ายอ่านไม่ติด เจ้าหน้าที่ใส่เวลาเอง แล้วเอาออกได้
        $desk = Livewire::actingAs($this->staff)->test(Cards::class, ['slug' => $this->race->slug])->call('choose', $entry->reference)->assertSee('วิ่งเข้าเส้นชัย 4/5 รอบ');
        $desk->set('finishTime', '08:01:00')->call('saveFinishTime')->assertSee('ต้องไม่ก่อนหน้านั้น');
        $desk->set('finishTime', '')->call('saveFinishTime')->assertSee('ชั่วโมง:นาที:วินาที');
        $desk->set('finishTime', $t->addSecond()->format('H:i:s'))->call('saveFinishTime')->assertSee('เจ้าหน้าที่ใส่เอง');
        $this->assertSame('finished', $row()['status']);
        $desk->call('saveFinishTime', true)->assertSee('เอาเวลาที่ใส่เองออกแล้ว');
        $this->assertSame('running', $row()['status']);

        // เครื่องอ่านเห็นรอบสุดท้าย = เข้าเส้นชัย และการเดินผ่านหลังจากนั้นไม่เปลี่ยนผล
        $this->send([...array_slice($last, -3), $this->hit('S', 101, '09:30:00'), $this->hit('L', 101, '09:31:00'), $this->hit('I', 101, '09:31:10')]);
        $this->assertSame(['finished', $t->diffInMilliseconds(CarbonImmutable::parse('2027-02-20 08:00:00'), true)], [$row()['status'], (float) $row()['total_ms']]);
        $this->assertCount(0, $this->board('2027-02-20 12:00')->handovers(), 'คนที่แข่งจบเดินผ่านประตูไม่ใช่การ์ดที่แจกต่อ');

        // กติกาแก้ได้ในหลังบ้าน ผลคำนวณใหม่ทันที
        Livewire::actingAs($this->staff)->test(ReadersRelationManager::class, ['ownerRecord' => $this->race, 'pageClass' => EditRace::class])
            ->callTableAction('timingRules', data: ['run_laps' => 5, 'finish_laps' => 0, 'pair_gap_seconds' => 45])->assertHasNoTableActionErrors();
        $this->assertSame([0, 45], [$this->race->fresh()->finish_laps, $this->race->fresh()->pair_gap_seconds]);
        $this->assertSame($row()['splits']['ST8-OUT'], $row()['total_ms']);
    }

    #[Test]
    public function staff_enter_the_second_partners_time_when_the_card_was_not_read(): void
    {
        $pair = $this->pairNearFinish();
        $this->send([$this->hit('A1', 101, '08:21:00.750')]);
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:22:30'));
        $this->actingAs($this->staff)->get(route('race.monitor', $this->race->slug))->assertDontSee('ทีมคู่เข้าเส้นชัยคนเดียว');
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:26'));
        $this->get(route('race.monitor', $this->race->slug))->assertSee('ทีมคู่เข้าเส้นชัยคนเดียว 1 ทีม')->assertSee('BIB 012 รอ 4 นาที');

        $desk = Livewire::actingAs($this->staff)->test(Cards::class, ['slug' => $this->race->slug])->call('choose', $pair->reference)
            ->assertSee('คนแรกเข้าเส้นชัย')->assertSee('08:21:00');

        foreach (['8.21' => 'ชั่วโมง:นาที:วินาที', '08:20:59' => 'ต้องไม่ก่อนหน้านั้น', '08:27:00' => 'ยังมาไม่ถึง'] as $bad => $why) {
            $desk->set('finishTime', $bad)->call('saveFinishTime')->assertSee($why);
        }

        $this->assertSame('running', $this->board('2027-02-20 08:26')->rows()->first()['status']);
        $desk->set('finishTime', '08:21:50')->call('saveFinishTime')->assertSee('บันทึกเวลาเข้าเส้นชัยเป็น 08:21:50')->assertSee('ทีมเข้าเส้นชัย 08:21:50 น. (เจ้าหน้าที่ใส่เอง)');
        $this->assertSame(3109000, $this->board('2027-02-20 08:26')->rows()->first()['total_ms']);
        $this->get(route('race.monitor', $this->race->slug))->assertDontSee('ทีมคู่เข้าเส้นชัยคนเดียว');

        // พิมพ์ผิดแก้ได้ ไม่ค้างสองรายการ
        $desk->set('finishTime', '08:21:35')->call('saveFinishTime');
        $this->assertSame(3094000, $this->board('2027-02-20 08:26')->rows()->first()['total_ms']);
        $this->assertSame(1, $this->race->passings()->where('event_id', 'like', 'staff:%')->count());
        $this->assertSame(2, $pair->auditLogs()->where('action', 'race.partner_finish')->count());

        // เวลาจริงจากเครื่องอ่านที่ค้างคิวตามมาทีหลัง ใช้แทนเวลาที่ใส่เอง
        $this->send([$this->hit('A1', 102, '08:21:33')]);
        $row = $this->board('2027-02-20 08:26')->rows()->first();
        $this->assertSame([3092000, null], [$row['total_ms'], $row['partner']]);

        // เดี่ยวหรือทีมที่ไม่ได้รอ ใส่ไม่ได้ คนนอกหลังบ้านใส่ไม่ได้ และ Race server ใช้รหัส staff: ไม่ได้
        foreach ([$this->staff, $this->makeRacer()] as $by) {
            try {
                app(RaceCardService::class)->recordFinish($pair, '08:21:40', $by);
                $this->fail('ต้องไม่ผ่าน');
            } catch (RaceException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->postJson('/api/race-timing/v1/passings', ['passings' => [['id' => 'staff:finish:'.$pair->id, 'bib' => '12', 'checkpoint' => 'FINISH', 'at' => '2027-02-20T08:21:30+07:00']]], ['Authorization' => 'Bearer '.$this->token])
            ->assertJsonPath('rejected.0.reason', 'invalid_id');
    }
}
