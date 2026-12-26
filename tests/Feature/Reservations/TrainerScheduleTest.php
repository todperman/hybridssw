<?php

namespace Tests\Feature\Reservations;

use App\Livewire\Reservations\BookingWizard;
use App\Livewire\Reservations\TrainerSchedule;
use App\Services\Reservations\TrainerAvailabilityGrid;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** ตาราง Trainer ของสมาชิก: ใครว่างชั่วโมงไหน แตะแล้วไปจองพร้อม Trainer */
class TrainerScheduleTest extends TestCase
{
    use BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-28 09:00'));
        Notification::fake();
    }

    #[Test]
    public function bookable_means_trainer_free_and_gym_free_and_busy_never_says_why(): void
    {
        $gym = $this->makeGym();
        $a = $this->makeAvailableTrainer($gym);
        $b = $this->makeTrainer($gym);
        $b->availabilities()->create(['day_of_week' => 2, 'start_time' => '17:00', 'end_time' => '20:00']);
        $b->timeOffs()->create(['date' => '2026-12-29', 'start_time' => '19:00', 'end_time' => '20:00', 'reason' => 'ธุระส่วนตัว']);
        $paused = $this->makeAvailableTrainer($gym, ['accepts_bookings' => false]);

        $me = $this->makeMember($gym);
        $stranger = $this->makeMember($gym);
        $stranger->user->update(['first_name' => 'คนแปลกหน้า']);
        $this->confirmManually($this->bookAsTrainee($gym, $stranger, [], $a, CarbonImmutable::parse('2026-12-29 18:00')));
        $mine = $this->confirmManually($this->bookAsTrainee($gym, $me, [], $a, CarbonImmutable::parse('2026-12-29 10:00')));

        $rows = collect(app(TrainerAvailabilityGrid::class)->memberDay($gym, CarbonImmutable::parse('2026-12-29'), $me->user))->keyBy(fn ($r) => $r['trainer']->id);

        $this->assertFalse($rows->has($paused->id), 'คนที่หยุดรับงานไม่โชว์ให้สมาชิก');

        $sa = collect($rows[$a->id]['slots'])->keyBy(fn ($s) => $s['start']->format('H:i'));
        $this->assertSame('mine', $sa['10:00']['state']);
        $this->assertSame('busy', $sa['18:00']['state']);
        $this->assertSame('free', $sa['17:00']['state']);
        $this->assertSame(1, $sa['17:00']['run'], '18:00 ยิมถูกจองแล้ว จึงต่อได้ชั่วโมงเดียว');

        // B ว่าง 17–20 แต่ 18:00 ยิมถูกจอง 19:00 ลา → จองได้แค่ 17:00
        $sb = collect($rows[$b->id]['slots'])->keyBy(fn ($s) => $s['start']->format('H:i'));
        $this->assertSame('off', $sb['12:00']['state']);
        $this->assertSame('free', $sb['17:00']['state']);
        $this->assertSame('busy', $sb['18:00']['state']);
        $this->assertSame('busy', $sb['19:00']['state'], 'ลาแสดงเป็นไม่ว่าง ไม่บอกเหตุผล');
        $this->assertSame('17:00–20:00', $rows[$b->id]['opens']);

        $this->actingAs($me->user)->get('/member/trainers?d=2026-12-29')
            ->assertOk()
            ->assertSee('ตาราง Trainer')
            ->assertSee($a->user->displayName())
            ->assertDontSee('คนแปลกหน้า')
            ->assertDontSee('ธุระส่วนตัว');
    }

    #[Test]
    public function tapping_a_free_hour_offers_lengths_and_opens_booking_with_the_trainer_picked(): void
    {
        $gym = $this->makeGym(['max_booking_hours' => 3]);
        $trainer = $this->makeAvailableTrainer($gym);
        $me = $this->makeMember($gym);

        Livewire::actingAs($me->user)->test(TrainerSchedule::class)
            ->call('selectDay', '2026-12-29')
            ->call('pick', $trainer->id, '18:00')
            ->assertSet('picked', ['trainer' => $trainer->id, 'time' => '18:00'])
            ->assertSee(route('member.book', ['date' => '2026-12-29', 'start' => '18:00', 'hours' => 3, 'trainer' => $trainer->id]))
            ->assertDontSee(route('member.book', ['date' => '2026-12-29', 'start' => '18:00', 'hours' => 4, 'trainer' => $trainer->id]));

        $page = Livewire::actingAs($me->user)
            ->withQueryParams(['date' => '2026-12-29', 'start' => '18:00', 'hours' => 2, 'trainer' => $trainer->id])
            ->test(BookingWizard::class);

        $this->assertSame($trainer->id, $page->instance()->trainerId);
        $this->assertSame('18:00', $page->instance()->start);
        $this->assertSame([], $page->instance()->missingSteps());
    }

    #[Test]
    public function a_trainer_who_got_busy_meanwhile_is_not_preselected(): void
    {
        $gym = $this->makeGym();
        $trainer = $this->makeAvailableTrainer($gym);
        $other = $this->makeAvailableTrainer($gym);
        $me = $this->makeMember($gym);
        // อีกกลุ่มจอง Trainer คนนี้ไว้ที่ช่วงอื่นที่ทับ 18:00 ไม่ได้ (ยิมเดียว) จึงทดสอบด้วยวันลา
        $trainer->timeOffs()->create(['date' => '2026-12-29', 'start_time' => null, 'end_time' => null, 'reason' => 'ลาทั้งวัน']);

        $page = Livewire::actingAs($me->user)
            ->withQueryParams(['date' => '2026-12-29', 'start' => '18:00', 'hours' => 1, 'trainer' => $trainer->id])
            ->test(BookingWizard::class);

        $this->assertNull($page->instance()->trainerId);
        $this->assertStringContainsString('ไม่ว่างช่วงนี้แล้ว', $page->instance()->error);
    }

    #[Test]
    public function the_strip_counts_trainers_with_a_bookable_hour_and_dates_stay_in_the_window(): void
    {
        $gym = $this->makeGym(['booking_window_days' => 5]);
        $this->makeAvailableTrainer($gym);
        $this->makeAvailableTrainer($gym);
        $me = $this->makeMember($gym);

        $strip = app(TrainerAvailabilityGrid::class)->memberStrip($gym, CarbonImmutable::parse('2026-12-28'), 6);
        $this->assertSame(2, $strip['2026-12-29']['trainers']);

        Livewire::actingAs($me->user)->test(TrainerSchedule::class)
            ->assertSet('date', '2026-12-28')
            ->call('selectDay', '2027-01-30')->assertSet('date', '2026-12-28')
            ->call('selectDay', '2026-12-01')->assertSet('date', '2026-12-28')
            ->call('selectDay', '2027-01-02')->assertSet('date', '2027-01-02');

        $this->actingAs($me->user)->get('/member/reservations')->assertOk()->assertSee(route('member.trainers'));
    }

    #[Test]
    public function only_members_can_open_it(): void
    {
        $gym = $this->makeGym();
        $trainer = $this->makeAvailableTrainer($gym);

        $this->get('/member/trainers')->assertRedirect(route('login'));
        $this->actingAs($trainer->user)->get('/member/trainers')->assertStatus(403);
    }

    #[Test]
    public function the_day_strip_tells_full_apart_from_not_accepting_closed_and_past(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-28 21:30')); // จันทร์ ชั่วโมงสุดท้าย 21:00 เริ่มไปแล้ว
        $gym = $this->makeGym(['booking_window_days' => 10]);
        $gym->scheduleExceptions()->create(['date' => '2026-12-31', 'type' => 'closed']);

        // Trainer คนเดียว รับงานเฉพาะอังคาร 18:00–19:00 และพุธ 18:00–19:00 ลาวันศุกร์
        $t = $this->makeTrainer($gym);
        $t->availabilities()->create(['day_of_week' => 2, 'start_time' => '18:00', 'end_time' => '19:00']);
        $t->availabilities()->create(['day_of_week' => 3, 'start_time' => '18:00', 'end_time' => '19:00']);
        $t->availabilities()->create(['day_of_week' => 5, 'start_time' => '18:00', 'end_time' => '19:00']);
        $t->timeOffs()->create(['date' => '2027-01-01', 'start_time' => null, 'end_time' => null, 'reason' => 'ลา']);

        // อังคารถูกจองแล้ว
        $this->confirmManually($this->bookAsTrainee($gym, $this->makeMember($gym), [], $t, CarbonImmutable::parse('2026-12-29 18:00')));

        $strip = app(TrainerAvailabilityGrid::class)->memberStrip($gym, CarbonImmutable::parse('2026-12-28'), 6);

        $this->assertSame('past', $strip['2026-12-28']['state']);
        $this->assertSame('full', $strip['2026-12-29']['state'], 'มี Trainer เปิดรับแต่ถูกจองหมด');
        $this->assertSame('open', $strip['2026-12-30']['state']);
        $this->assertSame(1, $strip['2026-12-30']['trainers']);
        $this->assertSame('closed', $strip['2026-12-31']['state']);
        $this->assertSame('off', $strip['2027-01-01']['state'], 'ลาทั้งวัน = ไม่เปิดรับ');
        $this->assertSame('off', $strip['2027-01-02']['state'], 'ไม่ได้ตั้งเวลา = ไม่เปิดรับ');

        $me = $this->makeMember($gym);
        $this->actingAs($me->user)->get('/member/trainers?d=2027-01-02')->assertOk()
            ->assertSee('ไม่เปิดรับ')->assertSee('เต็ม')->assertSee('ยิมปิด')->assertSee('หมดเวลา')
            ->assertSee('ไม่เปิดรับงานวันที่เลือก')->assertDontSee('ไม่เปิดรับงานวันนี้');
    }
}
