<?php

namespace Tests\Feature\Races;

use App\Filament\Resources\Races\Pages\EditRace;
use App\Livewire\Race\EntryPage;
use App\Models\Payment;
use App\Models\Race;
use App\Notifications\RaceNotice;
use App\Services\Races\RaceEditions;
use App\Services\Races\RacePaymentService;
use App\Support\RaceDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** กำหนดการวันงาน: ช่วงปล่อยตัวแต่ละประเภท (เวลาประมาณการ) ที่ผู้แข่งเห็นตั้งแต่เลือกประเภทจนถึง E-ticket */
class RaceScheduleTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00'));
        Notification::fake();
    }

    #[Test]
    public function every_category_gets_its_start_window_from_the_organisers_schedule(): void
    {
        $race = $this->makeRace();

        $expected = [
            'เดี่ยว เด็ก' => '09:00–10:00 น.', 'คู่ เด็ก' => '09:00–10:00 น.',
            'คู่ ชาย' => '10:00–11:30 น.', 'คู่ หญิง' => '11:30–13:00 น.', 'คู่ ผสม' => '13:00–14:30 น.',
            'เดี่ยว ชาย' => '14:30–16:45 น.', 'เดี่ยว หญิง' => '16:45–19:00 น.',
        ];

        foreach ($expected as $name => $window) {
            $this->assertSame($window, $race->startWindowLabel($this->category($race, $name)), $name);
        }

        $this->assertSame('09:00–19:00', $race->scheduleSpan());

        // migration ใช้แถวจากฐานข้อมูลตรง ๆ ผลต้องตรงกับที่ผูกจากโมเดล
        $rows = DB::table('race_categories')->where('race_id', $race->id)->get(['id', 'team_size', 'gender_rule', 'max_age']);
        $this->assertEquals($race->schedule, RaceDefaults::schedule($rows));
    }

    #[Test]
    public function the_race_page_lists_the_windows_with_the_estimate_note(): void
    {
        $race = $this->makeRace();

        $this->get('/race/'.$race->slug)->assertOk()
            ->assertSee('09:00–19:00 น.')
            ->assertSee('ประเภทเด็ก')
            ->assertSee('ปล่อยตัวช่วง 14:30–16:45 น.')
            ->assertSee('ปล่อยตัวช่วง 09:00–10:00 น.')
            ->assertSee('ยืนยันเวลาปล่อยตัวอีกครั้งทาง SMS และอีเมล');

        // ไม่มีหมายเหตุ ไม่แสดงกล่องหมายเหตุ
        $race->update(['schedule_note' => null]);
        $this->get('/race/'.$race->slug)->assertOk()->assertDontSee('ยืนยันเวลาปล่อยตัวอีกครั้ง');
    }

    #[Test]
    public function racers_see_their_window_on_the_ticket_calendar_and_confirmation_email(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'เดี่ยว ชาย'));
        app(RacePaymentService::class)->recordSuccess($entry, Payment::PROVIDER_MANUAL, '490', null, $this->makeAdmin($this->makeGym()));

        Notification::assertSentTo($entry->user, RaceNotice::class, fn (RaceNotice $n) => str_contains($n->title, 'ยืนยันการสมัครแล้ว')
            && ($n->details['ช่วงปล่อยตัว (ประมาณ)'] ?? null) === '14:30–16:45 น.'
            && in_array(RaceDefaults::scheduleNote(), $n->next, true));

        // 14:30–16:45 เวลาไทย = 07:30–09:45 UTC ในปฏิทิน
        Livewire::actingAs($entry->user)->test(EntryPage::class, ['reference' => $entry->reference])
            ->assertSee('ช่วงปล่อยตัว (ประมาณ)')
            ->assertSee('14:30–16:45 น.')
            ->assertSee('20270220T073000Z%2F20270220T094500Z', false);
    }

    #[Test]
    public function the_next_edition_points_its_windows_at_its_own_categories(): void
    {
        $race = $this->makeRace();
        $next = app(RaceEditions::class)->next($race, CarbonImmutable::parse('2027-08-21 07:30'));

        $this->assertSame('14:30–16:45 น.', $next->startWindowLabel($this->category($next, 'เดี่ยว ชาย')));
        $this->assertNull($next->startWindow($this->category($race, 'เดี่ยว ชาย')), 'ไม่ชี้กลับไปประเภทของครั้งก่อน');
    }

    #[Test]
    public function admins_type_times_loosely_and_link_rows_to_categories(): void
    {
        $race = $this->makeRace();
        $kids = $this->category($race, 'เดี่ยว เด็ก');
        $this->actingAs($this->makeAdmin($this->makeGym()));

        Livewire::test(EditRace::class, ['record' => $race->id])
            ->set('data.schedule', [
                ['time' => '7.30', 'end' => '', 'title' => 'เปิดจุดรายงานตัว', 'category_ids' => []],
                ['time' => '9.00', 'end' => '9.45', 'title' => 'เด็กเดี่ยว', 'category_ids' => [(string) $kids->id]],
            ])
            ->set('data.schedule_note', 'เวลาอาจเปลี่ยน')
            ->call('save')
            ->assertHasNoFormErrors();

        $race->refresh();
        $this->assertSame(['07:30', '09:00'], array_column($race->schedule, 'time'));
        $this->assertSame('09:00–09:45 น.', $race->startWindowLabel($kids));
        $this->assertNull($race->startWindowLabel($this->category($race, 'เดี่ยว ชาย')), 'ประเภทที่ไม่ผูกไม่มีช่วงปล่อยตัว');
        $this->assertSame('07:30–09:45', $race->scheduleSpan());

        Livewire::test(EditRace::class, ['record' => $race->id])
            ->set('data.schedule', [['time' => '09:00', 'end' => 'บ่ายสอง', 'title' => 'x', 'category_ids' => []]])
            ->call('save')
            ->assertHasFormErrors();
    }

    #[Test]
    public function clock_times_are_read_the_way_people_type_them(): void
    {
        $this->assertSame('09:00', Race::clockTime('9.00'));
        $this->assertSame('16:45', Race::clockTime('16:45 น.'));
        $this->assertNull(Race::clockTime('24:00'));
        $this->assertNull(Race::clockTime('หลังพิธีเปิด'));
    }
}
