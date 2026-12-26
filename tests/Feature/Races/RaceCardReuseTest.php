<?php

namespace Tests\Feature\Races;

use App\Enums\RaceEntryStatus;
use App\Exceptions\RaceCardConfirmation;
use App\Exceptions\RaceException;
use App\Livewire\Race\Cards;
use App\Models\Race;
use App\Models\RaceCard;
use App\Models\RaceEntry;
use App\Models\RaceTimingToken;
use App\Models\User;
use App\Services\Races\RaceCardService;
use App\Support\RaceCardStock;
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
 * การ์ดใช้วน: การ์ดหนึ่งใบผ่านมือหลายคนในวันแข่งวันเดียว
 * สนามทดสอบ: ประตูร่วมออกตัว/เส้นชัย (G) เข้า/ออกสถานี 1 (I1 O1) และออกสถานี 8 (O8) เป็นจุดสุดท้าย
 */
class RaceCardReuseTest extends TestCase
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
        $this->map(['G' => RaceCourse::SHARED, 'I1' => 'ST1-IN', 'O1' => 'ST1-OUT', 'O8' => 'ST8-OUT']);
    }

    protected function map(array $readers): void
    {
        $this->race->readers()->delete();

        foreach ($readers as $code => $point) {
            $this->race->readers()->create(['code' => $code, 'checkpoint' => $point]);
        }
    }

    protected function racer(string $name, string $bib, string $category = 'เดี่ยว ชาย'): RaceEntry
    {
        // สมัครไว้ก่อนวันแข่ง
        $now = CarbonImmutable::now();
        $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));
        $entry = $this->enter($this->category($this->race, $category));
        $entry->update(['status' => RaceEntryStatus::Confirmed, 'confirmed_at' => now(), 'bib' => $bib]);
        $entry->athletes()->where('position', 1)->update(['first_name' => $name]);
        $this->travelTo($now);

        return $entry->fresh('athletes');
    }

    protected function at(string $time): static
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-20 '.$time));

        return $this;
    }

    protected function give(RaceEntry $entry, int $minor, int $position = 1, bool $confirmed = false): RaceCard
    {
        return app(RaceCardService::class)->register($entry->athletes->firstWhere('position', $position), $minor, $this->staff, $confirmed);
    }

    /** @param  array<int, array{0: string, 1: string}>  $reads  [เครื่องอ่าน, เวลา] */
    protected function read(int $minor, array $reads): void
    {
        $this->postJson('/api/race-timing/v1/hits', ['hits' => array_map(fn (array $r) => [
            'r' => $r[0], 'b' => $minor, 't' => CarbonImmutable::parse('2027-02-20 '.$r[1])->getTimestampMs(), 'boot' => 1, 'seq' => ++$this->seq,
        ], $reads)], ['Authorization' => 'Bearer '.$this->token])->assertOk()->assertJsonPath('rejected', []);
    }

    /** หนึ่งรอบเต็มของสนาม: ออกตัว สถานี 1 สถานี 8 เส้นชัย */
    protected function lap(int $minor, string $start, string $in, string $out, string $last, string $finish): void
    {
        $this->read($minor, [['G', $start], ['I1', $in], ['O1', $out], ['O8', $last], ['G', $finish]]);
    }

    protected function board(): RaceLiveBoard
    {
        return new RaceLiveBoard($this->race->fresh());
    }

    protected function row(RaceEntry $entry): array
    {
        return $this->board()->rows()->first(fn (array $r) => $r['entry']->id === $entry->id);
    }

    protected function stock(): RaceCardStock
    {
        return RaceCardStock::build($this->race->fresh(), $this->board());
    }

    protected function minors(string $group): array
    {
        return array_column($this->stock()->groups[$group], 'minor');
    }

    #[Test]
    public function one_card_times_three_racers_in_a_day_and_each_keeps_their_own_time(): void
    {
        [$a, $b, $c] = [$this->racer('เอ', '1'), $this->racer('บี', '2'), $this->racer('ซี', '3')];

        // เอเข้าเส้นชัยแล้ว ลงให้บีได้เลยโดยไม่ต้องกดรับคืน
        $this->at('08:00')->give($a, 45);
        $this->at('09:02')->lap(45, '08:10:00', '08:14:00', '08:18:00', '09:00:00', '09:01:00');
        $this->at('09:10')->give($b, 45);
        $this->assertSame([RaceCard::RETURNED, '09:10'], [$a->cards()->sole()->release_reason, $a->cards()->sole()->released_at->format('H:i')]);

        // ข้อมูลของบีมาถึงเว็บช้า (เน็ตหลุด) หลังจากการ์ดไปอยู่กับซีแล้ว
        $this->at('10:30')->give($c, 45, confirmed: true);
        $this->at('11:40')->lap(45, '09:20:00', '09:25:00', '09:30:00', '10:20:00', '10:21:30');
        $this->lap(45, '10:40:00', '10:43:00', '10:46:00', '11:30:00', '11:31:00');

        $this->assertSame([51 * 60000, 61 * 60000 + 30000, 51 * 60000], [$this->row($a)['total_ms'], $this->row($b)['total_ms'], $this->row($c)['total_ms']]);
        $this->assertSame(240000, $this->row($a)['splits']['ST1-IN']);
        $this->assertSame(300000, $this->row($b)['splits']['ST1-IN']);
        $this->assertTrue($this->board()->handovers()->isEmpty());
        $this->assertSame(['1', '2', '3'], [$a->fresh()->bib, $b->fresh()->bib, $c->fresh()->bib], 'การ์ดไม่เปลี่ยน BIB ที่ออกไว้');
    }

    #[Test]
    public function a_card_still_on_course_needs_a_confirmation_before_it_moves_or_is_returned(): void
    {
        [$a, $b] = [$this->racer('เอ', '1'), $this->racer('บี', '2')];
        $this->at('08:00')->give($a, 45);
        $this->at('08:20')->read(45, [['G', '08:10:00'], ['I1', '08:14:00']]);

        foreach ([fn () => $this->give($b, 45), fn () => app(RaceCardService::class)->returnByMinor($this->race, 45, $this->staff)] as $try) {
            try {
                $try();
                $this->fail('คนที่กำลังแข่งต้องถามก่อน');
            } catch (RaceCardConfirmation $e) {
                $this->assertStringContainsString('เอ', $e->getMessage());
                $this->assertStringContainsString('กำลังแข่ง ล่าสุดเข้า', $e->getMessage());
            }
        }

        $this->assertSame(1, $a->heldCards()->count());

        // หน้าโต๊ะ: พิมพ์เลขผิด กดใส่ใหม่ แล้วเอยังถือการ์ดอยู่ กด Enter ซ้ำก็ไม่ใช่การยืนยัน
        $desk = Livewire::actingAs($this->staff)->test(Cards::class, ['slug' => $this->race->slug, 'mode' => 'return'])->call('setMode', 'return')
            ->set('returning', '45')->call('returnCard')->assertSee('คืนจริง ไม่แข่งต่อ')
            ->set('returning', '45')->call('returnCard')->assertSee('คืนจริง ไม่แข่งต่อ')
            ->call('confirmNo')->assertDontSee('คืนจริง ไม่แข่งต่อ');
        $this->assertSame(1, $a->heldCards()->count());

        // ออกจากการแข่งขันจริง ยืนยันแล้วคืน การ์ดพร้อมแจกต่อ
        $desk->set('returning', '45')->call('returnCard')->call('confirmYes')->assertSee('รับคืนการ์ด 45 ของ เอ');
        $this->assertSame([45], $this->minors(RaceCardStock::READY));

        // คืนผิดใบ: เอถือต่อ เวลาระหว่างนั้นไม่หาย
        $this->at('08:25');
        $desk->call('reopen', $a->cards()->sole()->id)->assertSee('กลับเป็นของ เอ');
        $this->read(45, [['O1', '08:22:00']]);
        $this->assertSame(12 * 60000, $this->row($a)['splits']['ST1-OUT']);

        // ลงให้บีโดยยืนยันว่าเอคืนแล้ว
        $second = $b->athletes->first();
        $desk->call('setMode', 'give')->call('choose', $b->reference)
            ->set('minor.'.$second->id, '45')->call('register', $second->id)->assertSee('เอ ใจดี คืนการ์ดแล้ว ส่งต่อได้')
            ->call('confirmYes')->assertSee('การ์ด 45 เป็นของ บี ใจดี แล้ว รับต่อจาก เอ');
        $this->assertSame([0, 1], [$a->heldCards()->count(), $b->heldCards()->count()]);

        // การ์ดไปอยู่กับคนอื่นแล้ว ย้อนการคืนไม่ได้
        $desk->call('setMode', 'return')->assertSee('ส่งต่อแล้ว')->assertDontSee('คืนผิดใบ');
        $this->expectException(RaceException::class);
        app(RaceCardService::class)->reopen($a->cards()->sole(), $this->staff);
    }

    #[Test]
    public function a_reused_card_given_out_before_it_was_registered_asks_for_the_real_start(): void
    {
        [$a, $b] = [$this->racer('เอ', '1'), $this->racer('บี', '2')];
        $this->at('08:00')->give($a, 45);
        $this->at('09:02')->lap(45, '08:10:00', '08:14:00', '08:18:00', '09:00:00', '09:01:00');

        // เอยืนแถวเส้นชัย แล้วการ์ดถูกส่งให้บีโดยไม่ลงทะเบียน บีผ่านจุดออกตัวสองช่วงแล้ววิ่งถึงสถานี 1
        $this->at('09:30')->read(45, [['G', '09:01:30'], ['G', '09:10:00'], ['G', '09:20:00'], ['G', '09:20:05'], ['I1', '09:24:00'], ['O1', '09:28:00']]);
        $handover = $this->board()->handovers()->sole();
        $this->assertSame([45, $a->id, null], [$handover['minor'], $handover['previous']->id, $handover['next']]);
        $this->assertSame(51 * 60000, $this->row($a)['total_ms'], 'เวลาของเอไม่เปลี่ยน');
        $this->actingAs($this->staff)->get(route('race.monitor', $this->race->slug))->assertSee('การ์ดที่ใช้ต่อแต่ลงทะเบียนไม่ทัน 1 ใบ')->assertSee('การ์ด 45 ยังไม่มีเจ้าของใหม่');

        $this->assertSame([[45], []], [$this->minors(RaceCardStock::LOOSE), $this->minors(RaceCardStock::COLLECT)], 'ยังวิ่งอยู่ ไปตามเก็บจากเอไม่ได้');

        // ลงทะเบียนให้บีทีหลัง ระบบไม่เดาว่าครั้งไหนคือออกตัว ให้เลือก
        $card = $this->give($b, 45);
        $this->read(45, [['O8', '09:30:00']]);
        $this->assertNull($this->row($b)['start_at']);
        $handover = $this->board()->handovers()->sole();
        $this->assertSame([$b->id, ['09:10:00', '09:20:05']], [$handover['next']->id, array_map(fn ($t) => $t->format('H:i:s'), $handover['starts'])]);
        $this->get(route('race.monitor', $this->race->slug))->assertSee('การ์ด 45 BIB 002 เลือกเวลาออกตัว');

        $desk = Livewire::actingAs($this->staff)->test(Cards::class, ['slug' => $this->race->slug])->call('choose', $b->reference)
            ->assertSee('การ์ด 45 ถูกอ่านในสนามก่อนลงทะเบียนให้ใบนี้')->assertSee('ออกตัว 09:20:05')
            // เวลาที่เครื่องอ่านไม่เคยเห็นเลือกไม่ได้
            ->call('countFrom', $card->id, CarbonImmutable::parse('2027-02-20 09:15:00')->getTimestampMs())->assertSee('ไม่มีเวลานี้ให้เลือกแล้ว')
            ->call('countFrom', $card->id, CarbonImmutable::parse('2027-02-20 09:20:05')->getTimestampMs())->assertSee('นับเวลาออกตัวของการ์ด 45 เป็น 09:20:05')
            ->assertDontSee('ถูกอ่านในสนามก่อนลงทะเบียน');

        $this->assertSame(['ST1-IN' => 235000, 'ST1-OUT' => 475000], array_intersect_key($this->row($b)['splits'], ['ST1-IN' => 1, 'ST1-OUT' => 1]));
        $this->assertSame(51 * 60000, $this->row($a)['total_ms']);
        $this->assertTrue($this->board()->handovers()->isEmpty());
        $this->assertThrows(fn () => $desk->call('countFrom', $a->cards()->sole()->id));
    }

    #[Test]
    public function staff_can_say_the_earlier_reads_were_not_this_racer(): void
    {
        [$a, $b] = [$this->racer('เอ', '1'), $this->racer('บี', '2')];
        $this->at('08:00')->give($a, 45);
        $this->at('09:30')->lap(45, '08:10:00', '08:14:00', '08:18:00', '09:00:00', '09:01:00');
        $this->read(45, [['G', '09:10:00'], ['I1', '09:12:00'], ['O1', '09:13:00']]);
        $card = $this->give($b, 45);

        Livewire::actingAs($this->staff)->test(Cards::class, ['slug' => $this->race->slug])->call('choose', $b->reference)
            ->assertSee('ไม่ใช่ใบนี้ ไม่ต้องนับ')->call('countFrom', $card->id)->assertDontSee('ไม่ใช่ใบนี้ ไม่ต้องนับ');
        $this->assertTrue($this->board()->handovers()->isEmpty());
        $this->assertSame('not_started', $this->row($b)['status']);

        $this->at('10:40')->lap(45, '09:40:00', '09:45:00', '09:50:00', '10:30:00', '10:31:00');
        $this->assertSame(51 * 60000, $this->row($b)['total_ms']);
    }

    #[Test]
    public function carrying_a_returned_card_past_one_gate_raises_no_alarm(): void
    {
        $a = $this->racer('เอ', '1');
        $this->at('08:00')->give($a, 45);
        $this->at('09:30')->lap(45, '08:10:00', '08:14:00', '08:18:00', '09:00:00', '09:01:00');
        app(RaceCardService::class)->returnByMinor($this->race, 45, $this->staff);
        $this->at('09:50')->read(45, [['G', '09:40:00'], ['I1', '09:41:00'], ['G', '09:45:00']]);

        $this->assertTrue($this->board()->handovers()->isEmpty());
        $this->assertSame([], $this->board()->timing()['unknown_minors'], 'การ์ดที่คืนแล้วไม่ใช่การ์ดที่ไม่รู้จัก');
    }

    #[Test]
    public function a_finish_reader_beside_the_desk_does_not_finish_the_next_racer(): void
    {
        $this->map(['S' => 'START', 'I1' => 'ST1-IN', 'O1' => 'ST1-OUT', 'F' => 'FINISH']);
        [$a, $b] = [$this->racer('เอ', '1'), $this->racer('บี', '2')];
        $this->at('08:00')->give($a, 45);
        $this->at('09:02')->read(45, [['S', '08:10:00'], ['I1', '08:14:00'], ['O1', '08:18:00'], ['F', '09:01:00']]);
        $this->at('09:03')->give($b, 45);

        // การ์ดยังอยู่แถวเส้นชัยตอนส่งต่อ แล้วผ่านอีกครั้งระหว่างรอปล่อยตัว
        $this->at('09:12')->read(45, [['F', '09:03:20']]);
        $this->assertSame('not_started', $this->row($b)['status']);
        $this->read(45, [['S', '09:08:00'], ['F', '09:08:30'], ['S', '09:10:00'], ['I1', '09:13:00']]);
        $this->assertSame(['running', 180000], [$this->row($b)['status'], $this->row($b)['splits']['ST1-IN']]);

        $this->at('10:05')->read(45, [['O1', '09:20:00'], ['F', '10:00:00']]);
        $this->assertSame([50 * 60000, 51 * 60000], [$this->row($b)['total_ms'], $this->row($a)['total_ms']]);
    }

    #[Test]
    public function the_first_partner_to_finish_can_pass_the_card_on_while_the_pair_is_still_racing(): void
    {
        $pair = $this->racer('มานะ', '10', 'คู่ ผสม');
        $next = $this->racer('บี', '2');
        $this->at('08:00')->give($pair, 101);
        $this->give($pair, 102, 2);
        $this->at('09:02')->lap(101, '08:10:00', '08:14:00', '08:18:00', '09:00:00', '09:01:00');
        $this->read(102, [['G', '08:10:00'], ['I1', '08:14:10']]);

        $this->at('09:03')->give($next, 101);
        try {
            $this->give($next, 102);
            $this->fail('คนที่สองยังไม่เข้าเส้นชัย');
        } catch (RaceCardConfirmation) {
        }

        $this->at('10:30')->read(102, [['O8', '09:02:00'], ['G', '09:04:00']]);
        $this->lap(101, '09:20:00', '09:24:00', '09:28:00', '10:10:00', '10:12:00');
        $this->assertSame(54 * 60000, $this->row($pair)['total_ms'], 'เวลาทีมหยุดที่คนที่สอง');
        $this->assertSame(52 * 60000, $this->row($next)['total_ms']);
    }

    #[Test]
    public function returned_racers_stay_served_and_the_stock_page_says_if_the_next_window_has_enough_cards(): void
    {
        $race = $this->race;
        $race->update(['schedule' => [
            ['time' => '08:00', 'end' => '09:00', 'title' => 'เดี่ยว ชาย', 'category_ids' => [$this->category($race, 'เดี่ยว ชาย')->id]],
            ['time' => '10:00', 'end' => '11:00', 'title' => 'คู่ ผสม', 'category_ids' => [$this->category($race, 'คู่ ผสม')->id]],
        ]]);
        [$a, $b] = [$this->racer('เอ', '1'), $this->racer('บี', '2')];
        $pair = $this->racer('มานะ', '10', 'คู่ ผสม');
        $a->update(['checked_in_at' => now()]);

        $desk = Livewire::actingAs($this->staff)->test(Cards::class, ['slug' => $race->slug])->call('setMode', 'stock')
            ->assertSee('ยังไม่รู้ว่างานนี้มีการ์ดเลขอะไรบ้าง')
            ->set('numbers', '1-3x')->call('saveNumbers')->assertSee('ใส่เป็นช่วงหรือเลขคั่นด้วยจุลภาค')
            ->set('numbers', '1 - 2, 45')->call('saveNumbers')->assertSee('ตั้งชุดการ์ดของงานเป็น 3 ใบแล้ว')
            ->assertSee('เดี่ยว ชาย 08:00–09:00 น. ต้องแจกอีก');
        $this->assertSame([1, 2, 45], $race->fresh()->cardNumberList());

        $this->at('08:00')->give($a, 45);
        $this->give($b, 1);
        $this->at('09:02')->lap(45, '08:10:00', '08:14:00', '08:18:00', '09:00:00', '09:01:00');
        $this->read(1, [['G', '08:30:00'], ['I1', '08:34:00']]);

        $stock = $this->stock();
        $this->assertSame([[2], [45], [1]], [$this->minors(RaceCardStock::READY), $this->minors(RaceCardStock::COLLECT), $this->minors(RaceCardStock::RACING)]);
        $this->assertSame(['คู่ ผสม', 2, 1], [$stock->next()['title'], $stock->next()['waiting'], $stock->next()['short']]);
        $desk->call('$refresh')->assertSee('ขาด')->assertSee('เก็บจากคนที่เข้าเส้นชัยแล้วได้ 1 ใบ');
        $this->actingAs($this->staff)->get(route('race.monitor', $race->slug))->assertSee('การ์ดไม่พอสำหรับคู่ ผสม ขาด 1 ใบ');

        // คืนแล้ว: เอไม่กลับไปอยู่ในรายการที่ต้องแจก และไม่ขึ้นเตือนว่าเช็กอินแล้วไม่มีการ์ด
        $desk->call('setMode', 'return')->assertSee('เข้าเส้นชัย 09:01')->set('returning', '45')->call('returnCard');
        $this->assertSame([2, 45], $this->minors(RaceCardStock::READY));
        $this->assertSame([2, 1, 0], [$this->board()->cards()['given'], $this->board()->cards()['held'], $this->board()->cards()['missing_checked_in']]);
        $desk->call('setMode', 'give')->assertSee('ยังไม่ครบ 1')->assertSee('ครบแล้ว 2')->call('filter', 'done')->assertSee('คืนแล้ว')
            ->call('choose', $a->reference)->assertSee('คืนการ์ด')->assertDontSee('เลขการ์ด (Minor)');

        // เลขนอกชุดการ์ดที่ตั้งไว้: ถามก่อน เผื่อพิมพ์ผิด
        $first = $pair->athletes->firstWhere('position', 1);
        $desk->call('choose', $pair->reference)->set('minor.'.$first->id, '450')->call('register', $first->id)
            ->assertSee('การ์ด 450 ไม่อยู่ในชุดการ์ดของงาน')->call('confirmYes')->assertSee('การ์ด 450 เป็นของ มานะ');

        // การ์ดที่ถูกเปลี่ยนออกกลางทางต้องตรวจก่อนแจกต่อ และดูได้ว่าใบไหนอยู่กับใครมาบ้าง
        $this->give($b, 2);
        $this->assertSame([[45], [1]], [$this->minors(RaceCardStock::READY), $this->minors(RaceCardStock::CHECK)]);
        $desk->call('setMode', 'stock')->call('inspect', 45)->assertSee('08:00–09:02')->assertSee('เอ ใจดี');
    }

    #[Test]
    public function the_desk_reader_offers_a_finished_racers_card_for_the_next_one(): void
    {
        $this->race->readers()->create(['code' => 'DESK', 'checkpoint' => RaceCourse::DESK]);
        [$a, $b, $c] = [$this->racer('เอ', '1'), $this->racer('บี', '2'), $this->racer('ซี', '3')];
        $this->at('08:00')->give($a, 45);
        $this->give($c, 46);
        $this->at('09:02')->lap(45, '08:10:00', '08:14:00', '08:18:00', '09:00:00', '09:01:00');
        $this->read(46, [['G', '08:10:00'], ['I1', '08:15:00']]);
        $this->read(45, [['DESK', '09:02:00']]);
        $this->read(46, [['DESK', '09:02:00']]);

        $near = app(RaceCardService::class)->nearby($this->race)->pluck('free', 'minor')->all();
        ksort($near);
        $this->assertSame([45 => true, 46 => false], $near);
        Livewire::actingAs($this->staff)->test(Cards::class, ['slug' => $this->race->slug])->call('choose', $b->reference)
            ->assertSee('แตะเพื่อใช้ใบนี้')->assertSee('ของ ซี')
            ->call('register', $b->athletes->first()->id, 45)->assertSee('รับต่อจาก เอ');
    }

    #[Test]
    public function the_race_server_gets_who_held_each_card_and_when(): void
    {
        [$a, $b] = [$this->racer('เอ', '1'), $this->racer('บี', '2')];
        $this->at('08:00')->give($a, 45);
        $headers = ['Authorization' => 'Bearer '.$this->token];
        $etag = $this->getJson('/api/race-timing/v1/tags', $headers)->assertOk()->headers->get('ETag');
        $this->at('09:30')->lap(45, '08:10:00', '08:14:00', '08:18:00', '09:00:00', '09:01:00');
        $this->give($b, 45);

        $response = $this->getJson('/api/race-timing/v1/tags', $headers + ['If-None-Match' => $etag])->assertOk()
            ->assertJsonPath('count', 1)->assertJsonPath('tags.0.bibNumber', 2);
        $this->assertSame([
            [45, 1, null, '2027-02-20T09:30:00.000+07:00'],
            [45, 2, '2027-02-20T09:30:00.000+07:00', null],
        ], array_map(fn (array $h) => [$h['minor'], $h['bibNumber'], $h['from'], $h['until']], $response->json('history')));

        // คืนครบทุกใบแล้ว ประวัติยังอยู่ให้คำนวณผลทางการ
        app(RaceCardService::class)->returnByMinor($this->race, 45, $this->staff, confirmed: true);
        $this->getJson('/api/race-timing/v1/tags', $headers)->assertJsonPath('count', 0)->assertJsonCount(2, 'history');
    }

    #[Test]
    public function card_number_ranges_are_read_strictly(): void
    {
        $this->assertSame([1, 2, 3, 10], Race::parseCardNumbers(' 1-3, 10 , 2'));
        $this->assertSame([1, 2], Race::parseCardNumbers('1 – 2'));
        $this->assertSame([], Race::parseCardNumbers(''));

        foreach (['a', '3-1', '0', '1-60000', '1--3', '70000', '1-1500, 3000-4500'] as $bad) {
            $this->assertNull(Race::parseCardNumbers($bad), $bad);
        }
    }
}
