<?php

namespace Tests\Feature\Races;

use App\Enums\PaymentStatus;
use App\Enums\RaceEntryStatus;
use App\Enums\UserRole;
use App\Models\RaceEntry;
use App\Support\RaceMonitor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** แดชบอร์ดงานแข่งของทีมจัดงาน /race/{slug}/monitor */
class RaceMonitorTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00'));
        Notification::fake();
    }

    /** ใบที่ชำระแล้ว พร้อมการชำระสำเร็จหนึ่งรายการ */
    protected function paid(RaceEntry $e, string $at, array $payment = []): RaceEntry
    {
        $e->update(['status' => RaceEntryStatus::Confirmed, 'confirmed_at' => $at]);
        $e->payments()->create(array_merge([
            'provider' => 'omise', 'method' => 'promptpay', 'provider_charge_id' => 'chrg_'.$e->id,
            'amount' => $e->amount, 'status' => PaymentStatus::Succeeded, 'paid_at' => $at,
        ], $payment));

        return $e->fresh();
    }

    #[Test]
    public function only_accounts_that_can_open_the_back_office_see_the_dashboard(): void
    {
        $race = $this->makeRace(['registration_closes_at' => '2027-01-05 23:59']);
        $url = '/race/'.$race->slug.'/monitor';

        $this->get($url)->assertRedirect(route('login'));

        $this->actingAs($this->makeRacer())->get($url)->assertForbidden();

        $gym = $this->makeGym();
        $this->actingAs($this->makeAdmin($gym))->get($url)
            ->assertOk()
            ->assertSee($race->title())
            ->assertSee('จาก 280 ที่')
            ->assertSee('ไม่มีงานค้าง');

        $staff = $this->makeAdmin($gym);
        $staff->update(['role' => UserRole::Staff]);
        $this->actingAs($staff)->get($url)->assertOk();

        $staff->update(['is_active' => false]);
        $this->actingAs($staff->fresh())->get($url)->assertForbidden();

        $this->actingAs($this->makeAdmin($gym))->get('/race/no-such-race/monitor')->assertNotFound();
    }

    #[Test]
    public function places_follow_the_same_holding_rule_as_registration_and_fill_the_grid_in_payment_order(): void
    {
        $race = $this->makeRace(['registration_opens_at' => '2026-12-10 09:00', 'registration_closes_at' => '2027-01-05 23:59']);
        $solo = $this->paid($this->enter($this->category($race, 'เดี่ยว ชาย')), '2026-12-14 08:00');
        $pair = $this->paid($this->enter($this->category($race, 'คู่ ผสม'), partner: ['email' => 'mate@example.test']), '2026-12-12 08:00');
        $waiting = $this->enter($this->category($race, 'เดี่ยว หญิง'));
        $lapsed = $this->enter($this->category($race, 'เดี่ยว ชาย'));
        $lapsed->update(['hold_expires_at' => now()->subMinute()]);
        $cancelled = $this->enter($this->category($race, 'คู่ ชาย'));
        $cancelled->update(['status' => RaceEntryStatus::Cancelled, 'cancelled_at' => now()]);

        $m = new RaceMonitor($race->fresh());

        $this->assertSame(['capacity' => 280, 'confirmed' => 2, 'holding' => 1, 'open' => 277], $m->places());

        $grid = $m->grid();
        $this->assertCount(280, $grid);
        // ชำระก่อนได้ช่องก่อน คู่เป็นช่องแบ่งครึ่ง แล้วตามด้วยรอชำระ และที่ว่าง
        $this->assertSame(['confirmed', 'team'], [$grid[0]['state'], $grid[0]['shape']]);
        $this->assertStringContainsString('คู่ ผสม', $grid[0]['title']);
        $this->assertSame(['confirmed', 'solo'], [$grid[1]['state'], $grid[1]['shape']]);
        $this->assertSame('holding', $grid[2]['state']);
        $this->assertSame(['open', null], [$grid[3]['state'], $grid[3]['title']]);

        $rows = $m->categories()->keyBy(fn ($r) => $r['category']->name);
        $this->assertSame([1, 0, 2, 780.0], [$rows['คู่ ผสม']['confirmed'], $rows['คู่ ผสม']['holding'], $rows['คู่ ผสม']['athletes'], $rows['คู่ ผสม']['revenue']]);
        $this->assertSame(1, $rows['เดี่ยว หญิง']['holding']);

        $this->assertSame(['people' => 3, 'male' => 2, 'female' => 1], array_intersect_key($m->athletes(), array_flip(['people', 'male', 'female'])));

        // ยอดสะสมรายวันเริ่มที่วันเปิดรับ จบวันนี้
        $days = collect($m->signups()['days']);
        $this->assertSame('2026-12-10', $days->first()['date']->toDateString());
        $this->assertSame('2026-12-15', $days->last()['date']->toDateString());
        $this->assertSame([0, 1, 1, 2, 2], $days->slice(1)->pluck('total')->values()->all());
    }

    #[Test]
    public function money_counts_successful_payments_minus_refunds_and_flags_payments_that_need_review(): void
    {
        $race = $this->makeRace(['registration_closes_at' => '2027-01-05 23:59']);
        $this->paid($this->enter($this->category($race, 'เดี่ยว ชาย')), '2026-12-14 08:00', ['method' => 'card']);
        $refunded = $this->paid($this->enter($this->category($race, 'เดี่ยว หญิง')), '2026-12-14 09:00');
        $refunded->payments()->update(['refunded_amount' => 490]);

        // จ่ายหลังหมดเวลา ระบบยืนยันให้ไม่ได้ ต้องตรวจ
        $late = $this->enter($this->category($race, 'เดี่ยว ชาย'));
        $late->update(['status' => RaceEntryStatus::Expired]);
        $late->payments()->create([
            'provider' => 'omise', 'method' => 'promptpay', 'provider_charge_id' => 'chrg_late', 'amount' => 490,
            'status' => PaymentStatus::Succeeded, 'paid_at' => now(), 'needs_review' => true,
        ]);
        $this->enter($this->category($race, 'คู่ ชาย'));

        $m = new RaceMonitor($race->fresh());
        $money = $m->money();

        $this->assertSame(980.0, $money['collected']);
        $this->assertSame([490.0, 1], [$money['review'], $money['review_count']]);
        $this->assertSame([780.0, 1], [$money['awaiting'], $money['awaiting_count']]);
        $this->assertCount(2, $money['methods'], 'แยกตามช่องทาง: บัตร และพร้อมเพย์');
        $this->assertSame(980.0, (float) collect($money['methods'])->sum('amount'));
        $this->assertSame(['critical', 1], [$m->actions()[0]['tone'], $m->actions()[0]['count']]);
    }

    #[Test]
    public function the_action_list_names_partners_who_have_not_confirmed_and_holds_about_to_lapse(): void
    {
        $race = $this->makeRace(['registration_closes_at' => '2027-01-05 23:59']);
        $this->paid($this->enter($this->category($race, 'คู่ หญิง'), partner: ['email' => 'mate@example.test']), '2026-12-14 08:00');
        $soon = $this->enter($this->category($race, 'เดี่ยว ชาย'));
        $soon->update(['hold_expires_at' => now()->addMinutes(4)]);

        $actions = collect((new RaceMonitor($race->fresh()))->actions())->keyBy('icon');

        $this->assertSame(1, $actions['lucide-user-round-x']['count']);
        $this->assertSame(1, $actions['lucide-hourglass']['count']);
        $this->assertArrayNotHasKey('lucide-ticket', $actions->all(), 'ยังไม่ถึงช่วงเตือน BIB (7 วันก่อนแข่ง)');
    }

    #[Test]
    public function pace_projects_when_the_race_fills_or_how_many_places_it_reaches_by_close(): void
    {
        $race = $this->makeRace(['registration_opens_at' => '2026-12-01 09:00', 'registration_closes_at' => '2027-01-05 23:59', 'capacity' => 20]);

        foreach (range(1, 7) as $d) {
            $this->paid($this->enter($this->category($race, 'เดี่ยว ชาย')), now()->subDays($d)->addHour()->toDateTimeString());
        }

        $pace = (new RaceMonitor($race->fresh()))->pace();

        // 7 ใบใน 7 วัน = วันละ 1 ที่ เหลือ 13 ที่ เต็มราว 28 ธ.ค. ก่อนปิดรับ
        $this->assertSame(1.0, $pace['per_day']);
        $this->assertSame('2026-12-28', $pace['fill_date']->toDateString());
        $this->assertTrue($pace['fills_before_close']);
        $this->assertSame(20, $pace['at_close']);

        $race->update(['capacity' => 300]);
        $pace = (new RaceMonitor($race->fresh()))->pace();
        $this->assertFalse($pace['fills_before_close']);
        $this->assertSame(29, $pace['at_close'], '7 ใบ + วันละ 1 อีกราว 21.6 วันถึงปิดรับ');
    }

    #[Test]
    public function on_race_day_the_grid_shows_check_in_by_bib(): void
    {
        $race = $this->makeRace(['event_starts_at' => '2027-01-09 07:30', 'registration_closes_at' => '2027-01-05 23:59']);
        $a = $this->paid($this->enter($this->category($race, 'เดี่ยว ชาย')), '2026-12-14 08:00');
        $b = $this->paid($this->enter($this->category($race, 'เดี่ยว หญิง')), '2026-12-13 08:00');
        $a->update(['bib' => '12']);
        $b->update(['bib' => '3', 'checked_in_at' => '2027-01-09 06:10']);

        $this->travelTo(CarbonImmutable::parse('2027-01-09 06:30'));
        $m = new RaceMonitor($race->fresh());

        $this->assertSame(RaceMonitor::PHASE_RACE_DAY, $m->phase());
        $this->assertSame(['checked', 'waiting'], array_column($m->grid(), 'state'));
        $this->assertStringStartsWith('BIB 003 ·', $m->grid()[0]['title']);
        $this->assertSame(['confirmed' => 2, 'checked_in' => 1, 'bibs' => 2], $m->checkIn());

        $gym = $this->makeGym();
        $this->actingAs($this->makeAdmin($gym))->get('/race/'.$race->slug.'/monitor')
            ->assertOk()->assertSee('เช็กอินแล้ว')->assertSee('ยังไม่เช็กอิน');
    }
}
