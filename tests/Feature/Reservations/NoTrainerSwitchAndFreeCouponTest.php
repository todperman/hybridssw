<?php

namespace Tests\Feature\Reservations;

use App\Enums\ReservationStatus;
use App\Exceptions\ReservationException;
use App\Filament\Resources\Branches\Pages\EditBranch;
use App\Livewire\Reservations\BookingWizard;
use App\Models\Coupon;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\TrainerEarning;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** สวิตช์ "สมาชิกทุกคนจองแบบไม่มี Trainer ได้" รายสาขา และคำสั่งสร้างโค้ดฟรี 100% */
class NoTrainerSwitchAndFreeCouponTest extends TestCase
{
    use BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-30 09:00'));
        Notification::fake();
    }

    #[Test]
    public function switched_off_members_need_the_personal_privilege_as_before(): void
    {
        $gym = $this->makeGym(['pricing' => config('gym.pricing')]);
        $member = $this->makeMember($gym);

        try {
            $this->reservations()->create($gym, $this->tomorrowAt(18), 1, [$member->id], $member->id, null, $member->user, Reservation::VIA_TRAINEE);
            $this->fail('ปิดสวิตช์แล้วต้องมีสิทธิ์รายคน');
        } catch (ReservationException $e) {
            $this->assertSame('trainer_required', $e->reason);
        }

        $page = Livewire::actingAs($member->user)->test(BookingWizard::class);
        $this->assertFalse($page->instance()->mayGoWithoutTrainer);
    }

    #[Test]
    public function switched_on_any_member_and_their_guests_can_book_without_a_trainer_at_the_no_trainer_price(): void
    {
        $gym = $this->makeGym(['pricing' => config('gym.pricing'), 'allow_no_trainer' => true]);
        $member = $this->makeMember($gym);

        $r = $this->reservations()->create($gym, $this->tomorrowAt(18), 1, [$member->id], $member->id, null, $member->user, Reservation::VIA_TRAINEE, null, [['name' => 'เพื่อน', 'phone' => '0811111111']]);

        $this->assertNull($r->trainer_id);
        $this->assertSame('950.00', (string) $r->amount, '2 คนไม่มี Trainer ฿950');

        $page = Livewire::actingAs($member->user)->test(BookingWizard::class)
            ->call('selectDay', $this->tomorrowAt()->toDateString())
            ->call('pickStart', '10:00');
        $this->assertTrue($page->instance()->mayGoWithoutTrainer);
        $page->assertSee('คุณเข้าใช้ยิมเองได้โดยไม่ต้องมี Trainer');

        $this->actingAs($member->user)->get('/services')->assertOk()->assertSee('สมาชิกทุกคนเลือกเข้าใช้ยิมเองได้');
    }

    #[Test]
    public function an_admin_flips_the_switch_on_the_branch_form(): void
    {
        $gym = $this->makeGym();
        $this->actingAs($this->makeAdmin($gym));

        Livewire::test(EditBranch::class, ['record' => $gym->getRouteKey()])
            ->assertSee('เปิดให้สมาชิกทุกคนจองแบบไม่มี Trainer')
            ->fillForm(['allow_no_trainer' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($gym->fresh()->allow_no_trainer);
    }

    #[Test]
    public function the_command_makes_an_unguessable_100_percent_code_that_confirms_without_payment(): void
    {
        $gym = $this->makeGym(['pricing' => config('gym.pricing'), 'allow_no_trainer' => true]);

        $this->artisan('coupons:free', ['--mode' => 'without_trainer', '--uses' => 5, '--days' => 30])
            ->expectsOutputToContain('HSFREE-')
            ->assertSuccessful();

        $coupon = Coupon::sole();
        $this->assertMatchesRegularExpression('/^HSFREE-[A-HJ-KM-NP-Z2-9]{6}$/', $coupon->code);
        $this->assertSame(Coupon::TYPE_PERCENT, $coupon->type);
        $this->assertSame('100.00', (string) $coupon->value);
        $this->assertSame(5, $coupon->max_uses);
        $this->assertSame(1, $coupon->max_uses_per_member);
        $this->assertSame('2027-01-29', $coupon->expires_at->toDateString());

        $member = $this->makeMember($gym);
        $r = $this->reservations()->create($gym, $this->tomorrowAt(18), 1, [$member->id], $member->id, null, $member->user, Reservation::VIA_TRAINEE, strtolower($coupon->code));

        $this->assertSame('0.00', (string) $r->amount);
        $this->assertSame(ReservationStatus::Confirmed, $r->status);
        $this->assertSame(0, Payment::count(), 'ไม่สร้างรายการชำระ');
        $this->assertSame(0, TrainerEarning::count(), 'ไม่มี Trainer จึงไม่มีส่วนแบ่ง');

        // ใช้ซ้ำคนเดิมไม่ได้
        try {
            $this->reservations()->create($gym, $this->tomorrowAt(20), 1, [$member->id], $member->id, null, $member->user, Reservation::VIA_TRAINEE, $coupon->code);
            $this->fail('ต่อสมาชิก 1 ครั้ง');
        } catch (ReservationException $e) {
            $this->assertSame('coupon_member_limit', $e->reason);
        }
    }

    #[Test]
    public function the_command_accepts_a_chosen_code_and_refuses_duplicates_and_bad_modes(): void
    {
        $this->makeGym();

        $this->artisan('coupons:free', ['--code' => 'hs-guest-2027', '--uses' => 0, '--days' => 0])->assertSuccessful();
        $c = Coupon::where('code', 'HS-GUEST-2027')->sole();
        $this->assertNull($c->max_uses);
        $this->assertNull($c->expires_at);

        $this->artisan('coupons:free', ['--code' => 'HS-GUEST-2027'])->assertFailed();
        $this->artisan('coupons:free', ['--mode' => 'everyone'])->assertFailed();
        $this->artisan('coupons:free', ['--code' => 'ฟรี'])->assertFailed();
    }

    #[Test]
    public function a_batch_makes_separate_single_use_codes_for_individual_people(): void
    {
        $gym = $this->makeGym(['pricing' => config('gym.pricing')]);

        $this->artisan('coupons:free', ['--count' => 5])
            ->expectsOutputToContain('สร้าง 5 โค้ด')
            ->assertSuccessful();

        $codes = Coupon::orderBy('id')->get();
        $this->assertCount(5, $codes);
        $this->assertCount(5, $codes->pluck('code')->unique());
        $codes->each(fn (Coupon $c) => $this->assertSame(1, $c->max_uses, 'แต่ละโค้ดใช้ได้ครั้งเดียว'));
        $codes->each(fn (Coupon $c) => $this->assertSame(Coupon::APPLIES_BOTH, $c->applies_to));

        // คนแรกใช้โค้ดแรกแล้ว คนอื่นใช้โค้ดเดียวกันไม่ได้
        $trainer = $this->makeAvailableTrainer($gym);
        $a = $this->makeMember($gym);
        $b = $this->makeMember($gym);
        $r = $this->reservations()->create($gym, $this->tomorrowAt(18), 1, [$a->id], $a->id, $trainer, $a->user, Reservation::VIA_TRAINEE, $codes[0]->code);
        $this->assertSame(ReservationStatus::Confirmed, $r->status);

        try {
            $this->reservations()->create($gym, $this->tomorrowAt(10), 1, [$b->id], $b->id, $trainer, $b->user, Reservation::VIA_TRAINEE, $codes[0]->code);
            $this->fail('โค้ดใช้ครบแล้ว');
        } catch (ReservationException $e) {
            $this->assertSame('coupon_exhausted', $e->reason);
        }

        $this->artisan('coupons:free', ['--count' => 2, '--code' => 'SAME'])->assertFailed();
    }

    #[Test]
    public function a_branch_that_never_set_prices_shows_the_prices_in_use_and_saves_without_errors(): void
    {
        $gym = $this->makeGym(['pricing' => null]);
        $this->actingAs($this->makeAdmin($gym));

        $page = Livewire::test(EditBranch::class, ['record' => $gym->getRouteKey()]);
        $state = $page->instance()->data;
        $this->assertSame(530, (int) $state['pricing']['with_trainer']['extra_per_person']);
        $this->assertSame(400, (int) $state['pricing']['without_trainer']['extra_per_person']);
        $this->assertCount(5, $state['pricing']['without_trainer']['tiers']);

        $page->fillForm(['allow_no_trainer' => true])->call('save')->assertHasNoFormErrors();

        $gym->refresh();
        $this->assertTrue($gym->allow_no_trainer);
        $this->assertEquals([500, 950, 1350, 1700, 2000], $gym->pricing['without_trainer']['tiers']);
        $this->assertSame(950.0, $gym->priceTable()->perHour(2, false));
    }

    #[Test]
    public function an_empty_price_table_cannot_be_saved(): void
    {
        $gym = $this->makeGym(['pricing' => config('gym.pricing')]);
        $this->actingAs($this->makeAdmin($gym));

        Livewire::test(EditBranch::class, ['record' => $gym->getRouteKey()])
            ->set('data.pricing.without_trainer.tiers', [])
            ->call('save')
            ->assertHasFormErrors(['pricing.without_trainer.tiers']);

        $this->assertTrue($gym->fresh()->priceTable()->isSet(), 'ราคาเดิมยังอยู่');
    }
}
