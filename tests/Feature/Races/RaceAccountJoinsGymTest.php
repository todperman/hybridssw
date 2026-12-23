<?php

namespace Tests\Feature\Races;

use App\Enums\MemberStatus;
use App\Enums\UserRole;
use App\Livewire\Member\JoinGym;
use App\Models\Branch;
use App\Notifications\AccountNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** บัญชีที่สมัครแข่งไว้ ใช้บัญชีเดิมเป็นสมาชิกยิมและจองยิมได้ ไม่ต้องสมัครใหม่ และสลับไปมาระหว่างสองฝั่งได้ */
class RaceAccountJoinsGymTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-23 10:00'));
        Notification::fake();
    }

    #[Test]
    public function a_racer_opening_the_gym_pages_is_taken_to_the_join_page_with_their_details_filled_in(): void
    {
        $branch = $this->makeGym();
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'เดี่ยว หญิง'));
        $racer = $entry->user;

        $this->actingAs($racer);
        $this->get('/dashboard')->assertRedirect(route('race.my'));
        $this->get(route('member.book'))->assertRedirect(route('member.join'));
        $this->get(route('member.reservations'))->assertRedirect(route('member.join'));

        Livewire::test(JoinGym::class)
            ->assertSee($racer->email)
            ->assertSet('branch_id', $branch->id)
            ->assertSet('gender', 'female')
            ->assertSet('emergency_contact_name', 'แม่')
            ->assertSet('emergency_contact_phone', '0898765432')
            ->assertSet('asksPhone', false)
            ->assertDontSee('type="password"', false);
    }

    #[Test]
    public function joining_creates_a_gym_profile_on_the_same_account_and_waits_for_approval(): void
    {
        config(['gym.registration.member_approval' => true]);
        $branch = $this->makeGym();
        $admin = $this->makeAdmin($branch);
        $race = $this->makeRace();
        $racer = $this->enter($this->category($race, 'เดี่ยว ชาย'))->user;
        $password = $racer->password;

        Livewire::actingAs($racer)->test(JoinGym::class)
            ->call('join')
            ->assertHasErrors(['accept'])
            ->set('accept', true)
            ->call('join')
            ->assertHasNoErrors()
            ->assertRedirect(route('member.pending'));

        $racer->refresh();
        $member = $racer->member;
        $this->assertNotNull($member);
        $this->assertSame(MemberStatus::Pending, $member->status);
        $this->assertSame([$branch->id, $branch->id], [$member->branch_id, $racer->branch_id]);
        $this->assertSame(['male', 'แม่', '0898765432'], [$member->gender, $member->emergency_contact_name, $member->emergency_contact_phone]);
        $this->assertSame(UserRole::Member, $racer->role);
        $this->assertSame($password, $racer->password, 'รหัสผ่านเดิม');

        Notification::assertSentTo($racer, AccountNotice::class);
        Notification::assertSentTo($admin, AccountNotice::class, fn (AccountNotice $n) => str_contains($n->title, 'สมาชิกใหม่'));

        // ใบสมัครแข่งยังอยู่ และหน้ายิมมีเมนูกลับไปงานแข่ง
        $this->actingAs($racer);
        $this->get(route('race.my'))->assertOk()->assertSee('รออนุมัติสมาชิกยิม');
        $this->get(route('member.join'))->assertRedirect(route('member.pending'));

        $member->update(['status' => MemberStatus::Active, 'approved_at' => now()]);
        $this->get('/dashboard')->assertRedirect(route('member.reservations'));
        $this->get(route('member.book'))->assertOk()->assertSee(route('race.my'), false)->assertSee('งานแข่ง');
        $this->get(route('race.my'))->assertOk()->assertSee('เทรนต่อที่ยิม');
    }

    #[Test]
    public function without_approval_the_racer_books_right_away(): void
    {
        config(['gym.registration.member_approval' => false]);
        $this->makeGym();
        $racer = $this->enter($this->category($this->makeRace(), 'เดี่ยว ชาย'))->user;

        Livewire::actingAs($racer)->test(JoinGym::class)
            ->set('accept', true)
            ->set('hospital_staff', true)->set('staff_reference', 'EMP-1234')
            ->call('join')
            ->assertRedirect(route('member.book'));

        $member = $racer->fresh()->member;
        $this->assertSame(MemberStatus::Active, $member->status);
        $this->assertSame('บุคลากร/แพทย์ รพ. · EMP-1234', $member->benefit_claim);
    }

    #[Test]
    public function an_account_without_a_phone_or_race_details_fills_them_in(): void
    {
        $this->makeGym();
        $user = $this->makeRacer(['phone' => null]);

        Livewire::actingAs($user)->test(JoinGym::class)
            ->assertSet('asksPhone', true)
            ->assertSet('emergency_contact_name', '')
            ->set('accept', true)
            ->call('join')
            ->assertHasErrors(['phone', 'emergency_contact_name', 'emergency_contact_phone'])
            ->set('phone', '081-234-5678')->set('emergency_contact_name', 'พี่')->set('emergency_contact_phone', '0899999999')
            ->call('join')
            ->assertHasNoErrors();

        $this->assertSame('0812345678', $user->fresh()->phone);
    }

    #[Test]
    public function the_race_pages_link_to_the_gym_for_racers_only(): void
    {
        $this->makeGym();
        $race = $this->makeRace();
        $racer = $this->enter($this->category($race, 'เดี่ยว ชาย'))->user;

        $this->actingAs($racer)->get(route('race.my'))->assertOk()
            ->assertSee('จองยิมด้วยบัญชีนี้')->assertSee(route('member.join'), false);
        $this->get($race->url())->assertOk()->assertSee(route('member.book'), false);

        // เทรนเนอร์และเจ้าหน้าที่มีหน้าของตัวเอง ไม่ต้องเป็นสมาชิกยิม
        $staff = $this->makeAdmin(Branch::first());
        $this->actingAs($staff)->get(route('race.my'))->assertOk()->assertDontSee('จองยิมด้วยบัญชีนี้');
        $this->get(route('member.join'))->assertRedirect(route('dashboard'));
        $this->get(route('member.book'))->assertForbidden();
    }

    #[Test]
    public function when_the_gym_does_not_take_public_members_the_page_says_so(): void
    {
        config(['gym.registration.allow_public_members' => false]);
        $this->makeGym();
        $racer = $this->makeRacer();

        Livewire::actingAs($racer)->test(JoinGym::class)
            ->assertSee('ยังไม่เปิดรับสมาชิกทั่วไป')
            ->set('accept', true)
            ->call('join')
            ->assertStatus(404);

        $this->assertNull($racer->fresh()->member);
    }
}
