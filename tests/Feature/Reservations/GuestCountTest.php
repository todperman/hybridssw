<?php

namespace Tests\Feature\Reservations;

use App\Enums\TrainerType;
use App\Exceptions\ReservationException;
use App\Livewire\Reservations\BookingWizard;
use App\Models\MemberType;
use App\Models\Reservation;
use App\Models\TrainerEarning;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** จองคนเดียวแต่ระบุว่ามากี่คน: ผู้ติดตามที่ไม่มีบัญชีนับรวมในราคาและส่วนแบ่ง */
class GuestCountTest extends TestCase
{
    use BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00'));
        Notification::fake();
    }

    protected function gym(): \App\Models\Branch
    {
        return $this->makeGym(['pricing' => config('gym.pricing'), 'payout' => null, 'max_trainees' => 6]);
    }

    #[Test]
    public function one_member_books_for_three_and_pays_the_three_person_price(): void
    {
        $gym = $this->gym();
        $booker = $this->makeMember($gym);
        $trainer = $this->makeAvailableTrainer($gym, ['type' => TrainerType::External, 'bank_code' => 'KBANK', 'bank_account_number' => '1234567890', 'bank_account_name' => 'ครู']);

        $r = $this->reservations()->create($gym, $this->tomorrowAt(18), 2, [$booker->id], $booker->id, $trainer, $booker->user, Reservation::VIA_TRAINEE, null, [['name' => 'บี', 'phone' => '0811111111'], ['name' => 'ซี', 'phone' => '082-222-2222']]);

        $this->assertSame(2, $r->guest_count);
        $this->assertSame([['name' => 'บี', 'phone' => '0811111111'], ['name' => 'ซี', 'phone' => '0822222222']], $r->fresh()->guestList(), 'เบอร์เก็บเป็นตัวเลขล้วน');
        $this->assertSame(3, $r->peopleCount());
        $this->assertSame('3900.00', (string) $r->amount, '3 คนมี Trainer ฿1,950 × 2 ชม.');
        $this->assertSame('3 คน (ผู้ติดตาม 2)', $r->peopleLabel());

        $this->confirmManually($r);
        $e = TrainerEarning::where('reservation_id', $r->id)->sole();
        $this->assertSame(3, $e->people);
        $this->assertSame('2400.00', $e->amount, 'ส่วนแบ่งคิดจาก 3 คน');
    }

    #[Test]
    public function free_benefit_applies_only_to_members_and_guests_pay_their_share(): void
    {
        $gym = $this->gym();
        $admin = $this->makeAdmin($gym);
        $staff = $this->makeMember($gym);
        $staff->setMemberType(MemberType::where('code', 'hospital_staff')->firstOrFail(), null, $admin, 'ทดสอบ');

        $r = $this->reservations()->create($gym, $this->tomorrowAt(18), 1, [$staff->id], $staff->id, $this->makeAvailableTrainer($gym), $staff->user, Reservation::VIA_TRAINEE, null, [['name' => 'เพื่อน', 'phone' => '0833333333']]);

        $this->assertSame('775.00', (string) $r->amount, '2 คน ฿1,550 หักส่วนของบุคลากร ฿775 ผู้ติดตามจ่ายส่วนของตัวเอง');
    }

    #[Test]
    public function the_total_head_count_is_capped_and_guests_need_a_trainer_under_the_all_rule(): void
    {
        $gym = $this->gym();
        $admin = $this->makeAdmin($gym);
        $booker = $this->makeMember($gym);

        try {
            $this->reservations()->create($gym, $this->tomorrowAt(18), 1, [$booker->id], $booker->id, $this->makeAvailableTrainer($gym), $booker->user, Reservation::VIA_TRAINEE, null, array_fill(0, 6, ['name' => 'ก', 'phone' => '0811111111']));
            $this->fail('7 คนต้องเกินเพดาน 6');
        } catch (ReservationException $e) {
            $this->assertSame('group_size', $e->reason);
        }

        $booker->setNoTrainerPrivilege(true, $admin, 'ทดสอบ');
        config(['gym.reservation.no_trainer_rule' => 'all']);

        try {
            $this->reservations()->create($gym, $this->tomorrowAt(10), 1, [$booker->id], $booker->id, null, $booker->user, Reservation::VIA_TRAINEE, null, [['name' => 'ก', 'phone' => '0811111111']]);
            $this->fail('ผู้ติดตามไม่มีสิทธิ์เข้าใช้เอง');
        } catch (ReservationException $e) {
            $this->assertSame('trainer_required', $e->reason);
        }

        $solo = $this->reservations()->create($gym, $this->tomorrowAt(10), 1, [$booker->id], $booker->id, null, $booker->user, Reservation::VIA_TRAINEE);
        $this->assertSame(0, $solo->guest_count);
    }

    #[Test]
    public function the_booking_page_lets_a_member_pick_how_many_people_are_coming(): void
    {
        $gym = $this->gym();
        $booker = $this->makeMember($gym);
        $trainer = $this->makeAvailableTrainer($gym);

        $page = Livewire::actingAs($booker->user)->test(BookingWizard::class)
            ->call('selectDay', $this->tomorrowAt()->toDateString())
            ->call('pickStart', '18:00')
            ->call('chooseTrainer', $trainer->id)
            ->call('setPeople', 3)
            ->assertSet('people', 3)
            ->assertSee('ผู้ติดตาม 2 คน')
            ->assertCount('guestRows', 2);

        $this->assertSame(3, $page->instance()->quote->people);
        $this->assertSame(1950.0, $page->instance()->quote->amount);

        // เพิ่มเพื่อนที่เป็นสมาชิก = แทนที่ผู้ติดตามหนึ่งคน จำนวนรวมยังเป็น 3
        $friend = $this->makeMember($gym);
        $friend->user->update(['phone' => '0811112222']);
        $page->set('lookup', '0811112222')->call('addMember')->assertSet('people', 3)->assertSee('ผู้ติดตาม 1 คน');

        // ลดต่ำกว่าจำนวนสมาชิกไม่ได้ เกินเพดานไม่ได้
        $page->call('setPeople', 1)->assertSet('people', 2)->call('setPeople', 99)->assertSet('people', 6)->assertCount('guestRows', 4)->call('setPeople', 3)->assertCount('guestRows', 1);

        // ยังไม่กรอกชื่อ/เบอร์ผู้ติดตาม = จองไม่ได้ เบอร์ผิดรูปแบบก็ไม่ได้
        $page->call('submit')->assertHasErrors(['guestRows.0.name', 'guestRows.0.phone']);
        $page->set('guestRows.0.name', 'ต้น')->set('guestRows.0.phone', '12345')->call('submit')->assertHasErrors(['guestRows.0.phone']);
        $page->set('guestRows.0.phone', '089-123-4567')->call('submit')->assertHasNoErrors();

        $r = Reservation::latest('id')->firstOrFail();
        $this->assertSame(1, $r->guest_count);
        $this->assertSame([['name' => 'ต้น', 'phone' => '0891234567']], $r->guestList());
        $this->assertSame(2, $r->participants()->count());
        $this->assertSame(3, $r->peopleCount());

        $this->actingAs($booker->user)->get('/reservations/'.$r->reference)->assertOk()->assertSee('ต้น')->assertSee('089-123-4567')->assertSee('3 คน (ผู้ติดตาม 1)');
    }

    #[Test]
    public function the_service_refuses_guests_without_a_name_or_a_mobile_number(): void
    {
        $gym = $this->gym();
        $booker = $this->makeMember($gym);
        $trainer = $this->makeAvailableTrainer($gym);

        foreach ([[['name' => '', 'phone' => '0811111111'], 'guest_name'], [['name' => 'ก', 'phone' => '021234567'], 'guest_phone'], [['name' => 'ก', 'phone' => ''], 'guest_phone']] as [$guest, $reason]) {
            try {
                $this->reservations()->create($gym, $this->tomorrowAt(18), 1, [$booker->id], $booker->id, $trainer, $booker->user, Reservation::VIA_TRAINEE, null, [$guest]);
                $this->fail('ต้องปฏิเสธ '.$reason);
            } catch (ReservationException $e) {
                $this->assertSame($reason, $e->reason);
            }
        }

        $this->assertSame(0, Reservation::count());
    }

    #[Test]
    public function admins_see_guest_names_and_phones(): void
    {
        $gym = $this->gym();
        $booker = $this->makeMember($gym);
        $r = $this->reservations()->create($gym, $this->tomorrowAt(18), 1, [$booker->id], $booker->id, $this->makeAvailableTrainer($gym), $booker->user, Reservation::VIA_TRAINEE, null, [['name' => 'น้องเอ', 'phone' => '0812223333']]);

        $this->actingAs($this->makeAdmin($gym))->get('/admin/reservations/'.$r->id)->assertOk()->assertSee('น้องเอ · 081-222-3333')->assertSee('รวมทั้งหมด 2 คน');
    }

    #[Test]
    public function the_book_button_says_what_is_missing_and_is_not_locked_by_guest_fields(): void
    {
        $gym = $this->gym();
        $booker = $this->makeMember($gym);
        $trainer = $this->makeAvailableTrainer($gym);

        $page = Livewire::actingAs($booker->user)->test(BookingWizard::class);
        $this->assertSame(['เลือกเวลาเริ่ม'], $page->instance()->missingSteps());
        $page->assertSee('ยังขาด: เลือกเวลาเริ่ม');

        $page->call('selectDay', $this->tomorrowAt()->toDateString())->call('pickStart', '18:00');
        $this->assertSame(['เลือก Trainer'], $page->instance()->missingSteps());

        // มีผู้ติดตามที่ยังไม่กรอก ปุ่มยังกดได้ แล้วขึ้นข้อความใต้ช่องแทน
        $page->call('chooseTrainer', $trainer->id)->call('setPeople', 2);
        $this->assertSame([], $page->instance()->missingSteps());
        $page->call('submit')->assertHasErrors(['guestRows.0.name', 'guestRows.0.phone']);
        $this->assertSame(0, Reservation::count());
    }

    #[Test]
    public function the_bar_says_when_no_trainer_is_free_at_the_chosen_time(): void
    {
        $gym = $this->gym();
        $booker = $this->makeMember($gym);

        $page = Livewire::actingAs($booker->user)->test(BookingWizard::class)
            ->call('selectDay', $this->tomorrowAt()->toDateString())
            ->call('pickStart', '18:00');

        $this->assertSame(['ไม่มี Trainer ว่างเวลานี้ ลองเลือกเวลาอื่น'], $page->instance()->missingSteps());
        $page->assertSee('ยังขาด: ไม่มี Trainer ว่างเวลานี้');
    }

    #[Test]
    public function with_the_branch_switch_on_the_bar_points_to_going_without_a_trainer(): void
    {
        $gym = $this->gym();
        $gym->update(['allow_no_trainer' => true]);
        $booker = $this->makeMember($gym);

        $page = Livewire::actingAs($booker->user)->test(BookingWizard::class)
            ->call('selectDay', $this->tomorrowAt()->toDateString())
            ->call('pickStart', '18:00');

        $this->assertSame([], $page->instance()->missingSteps(), 'ตั้งต้นที่เข้าใช้เองอยู่แล้ว');

        $page->call('chooseWithTrainer');
        $this->assertSame(['ไม่มี Trainer ว่างเวลานี้ เลือก "เข้าใช้เอง ไม่มี Trainer" ได้'], $page->instance()->missingSteps());

        $page->call('chooseTrainer', null);
        $this->assertSame([], $page->instance()->missingSteps());
        $page->call('submit')->assertHasNoErrors();
        $this->assertNull(Reservation::sole()->trainer_id);
    }

    #[Test]
    public function with_the_branch_switch_on_step_4_starts_on_going_without_a_trainer(): void
    {
        $gym = $this->gym();
        $gym->update(['allow_no_trainer' => true]);
        $trainer = $this->makeAvailableTrainer($gym);
        $booker = $this->makeMember($gym);

        $page = Livewire::actingAs($booker->user)->test(BookingWizard::class)
            ->call('selectDay', $this->tomorrowAt()->toDateString())
            ->call('pickStart', '10:00');

        $this->assertTrue($page->get('noTrainer'), 'ตั้งต้นที่เข้าใช้เอง');
        $this->assertSame([], $page->instance()->missingSteps());

        // เลือกมี Trainer แล้วเปลี่ยนจำนวนคน ไม่สลับกลับไปเข้าใช้เองเอง
        $page->call('chooseWithTrainer')->call('setPeople', 2)->call('setPeople', 1);
        $this->assertFalse($page->get('noTrainer'));
        $this->assertSame(['เลือก Trainer หรือเข้าใช้เอง'], $page->instance()->missingSteps());

        $page->call('chooseTrainer', $trainer->id)->call('submit')->assertHasNoErrors();
        $this->assertSame($trainer->id, Reservation::sole()->trainer_id);
    }

    #[Test]
    public function with_the_switch_off_step_4_still_starts_on_choosing_a_trainer(): void
    {
        $gym = $this->gym();
        $booker = $this->makeMember($gym);

        $page = Livewire::actingAs($booker->user)->test(BookingWizard::class);
        $this->assertFalse($page->get('noTrainer'));
    }
}
