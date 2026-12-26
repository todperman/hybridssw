<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Pages\TrainerAvailability;
use App\Services\Reservations\TrainerAvailabilityGrid;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** หลังบ้าน: ตารางเวลาว่างของ Trainer ทั้งสาขาในหนึ่งวัน */
class TrainerAvailabilityPageTest extends TestCase
{
    use BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-28 09:00'));
        Notification::fake();
    }

    #[Test]
    public function each_cell_shows_free_booked_pending_leave_off_and_blocked_like_the_booking_page(): void
    {
        $gym = $this->makeGym(); // เปิด 06:00–22:00
        $busy = $this->makeAvailableTrainer($gym);
        $evening = $this->makeTrainer($gym);
        $evening->availabilities()->create(['day_of_week' => 2, 'start_time' => '17:00', 'end_time' => '21:00']);
        $evening->timeOffs()->create(['date' => '2026-12-29', 'start_time' => '19:00', 'end_time' => '20:00', 'reason' => 'ธุระ']);
        $paused = $this->makeAvailableTrainer($gym, ['accepts_bookings' => false]);
        $nothing = $this->makeTrainer($gym);

        $member = $this->makeMember($gym);
        $confirmed = $this->confirmManually($this->bookAsTrainee($gym, $member, [], $busy, CarbonImmutable::parse('2026-12-29 18:00'), hours: 2));
        $pending = $this->bookAsTrainee($gym, $this->makeMember($gym), [], $busy, CarbonImmutable::parse('2026-12-29 10:00'));

        $grid = app(TrainerAvailabilityGrid::class)->day($gym, CarbonImmutable::parse('2026-12-29'));
        $rows = collect($grid['rows'])->keyBy(fn ($r) => $r['trainer']->id);

        $this->assertSame('booked', $rows[$busy->id]['cells']['18:00']['status']);
        $this->assertTrue($rows[$busy->id]['cells']['18:00']['first']);
        $this->assertSame('booked', $rows[$busy->id]['cells']['19:00']['status']);
        $this->assertFalse($rows[$busy->id]['cells']['19:00']['first']);
        $this->assertSame($confirmed->id, $rows[$busy->id]['cells']['19:00']['reservation']->id);
        $this->assertSame('pending', $rows[$busy->id]['cells']['10:00']['status']);
        $this->assertSame('free', $rows[$busy->id]['cells']['12:00']['status']);

        $this->assertSame('off', $rows[$evening->id]['cells']['12:00']['status']);
        $this->assertSame('free', $rows[$evening->id]['cells']['17:00']['status']);
        $this->assertSame('leave', $rows[$evening->id]['cells']['19:00']['status']);

        $this->assertSame('blocked', $rows[$paused->id]['cells']['12:00']['status']);
        $this->assertSame('หยุดรับงานใหม่', $rows[$paused->id]['reason']);

        $this->assertTrue($rows[$nothing->id]['noSchedule']);
        $this->assertSame(0, $rows[$nothing->id]['free']);

        // 17:00 ว่าง 2 คน (busy + evening), 19:00 ไม่มีใครว่าง (busy ติดงาน evening ลา)
        $this->assertSame(2, $grid['freeBySlot']['17:00']);
        $this->assertSame(0, $grid['freeBySlot']['19:00']);

        // หมดเวลากันแล้ว รายการรอชำระไม่นับเป็นงาน
        $this->travel(31)->minutes();
        $after = collect(app(TrainerAvailabilityGrid::class)->day($gym, CarbonImmutable::parse('2026-12-29'))['rows'])->keyBy(fn ($r) => $r['trainer']->id);
        $this->assertSame('free', $after[$busy->id]['cells']['10:00']['status']);
        $this->assertNotSame($pending->id, $after[$busy->id]['cells']['10:00']['reservation']?->id);
    }

    #[Test]
    public function today_marks_hours_already_gone_as_past(): void
    {
        $gym = $this->makeGym();
        $t = $this->makeAvailableTrainer($gym);

        $rows = app(TrainerAvailabilityGrid::class)->day($gym, CarbonImmutable::parse('2026-12-28'))['rows'];

        $this->assertSame('past', $rows[0]['cells']['08:00']['status']);
        $this->assertSame('free', $rows[0]['cells']['10:00']['status']);
    }

    #[Test]
    public function the_page_renders_with_links_and_navigates_days(): void
    {
        $gym = $this->makeGym();
        $trainer = $this->makeAvailableTrainer($gym);
        $r = $this->confirmManually($this->bookAsTrainee($gym, $this->makeMember($gym), [], $trainer, CarbonImmutable::parse('2026-12-29 18:00')));
        $admin = $this->makeAdmin($gym);

        $this->actingAs($admin)->get('/admin/trainer-availability?d=2026-12-29')
            ->assertOk()
            ->assertSee('เวลาว่างเทรนเนอร์')
            ->assertSee($trainer->user->name)
            ->assertSee('/admin/reservations/'.$r->id)
            ->assertSee('Trainer ว่าง');

        Livewire::actingAs($admin)->test(TrainerAvailability::class)
            ->assertSet('date', '2026-12-28')
            ->call('shiftDay', 1)->assertSet('date', '2026-12-29')
            ->call('selectDay', 'not-a-date')->assertSet('date', '2026-12-29')
            ->set('date', '2026-12-31')->assertSet('date', '2026-12-31');

        $this->actingAs($admin)->get('/admin/reservations-calendar')->assertOk()->assertSee('เวลาว่างเทรนเนอร์');
    }

    #[Test]
    public function branch_staff_only_see_their_own_branch(): void
    {
        $gym = $this->makeGym();
        $other = $this->makeGym(['code' => 'B2', 'name' => 'สาขาสอง']);
        $foreign = $this->makeAvailableTrainer($other);
        $foreign->user->update(['first_name' => 'ครูสาขาสอง']);

        $staff = $this->makeAdmin($gym);
        $staff->update(['role' => UserRole::Staff, 'branch_id' => $gym->id]);

        Livewire::actingAs($staff->fresh())->test(TrainerAvailability::class, ['branch' => $other->id])
            ->assertSet('branchId', $gym->id)
            ->assertDontSee('ครูสาขาสอง');
    }
}
