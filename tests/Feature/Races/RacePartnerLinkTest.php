<?php

namespace Tests\Feature\Races;

use App\Filament\Resources\RaceEntries\Pages\ListRaceEntries;
use App\Livewire\Race\AthleteJoin;
use App\Livewire\Race\EntryPage;
use App\Livewire\Race\RacerSignup;
use App\Livewire\Race\Registration;
use App\Services\Races\RaceRegistrationService;
use App\Support\RaceAthletePhoto;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/**
 * ลิงก์ให้คู่เซ็นแบบยินยอม (ผู้แข่งรายงานว่า "พอถึงหน้าให้คู่เซ็น error" 15 ธ.ค. 2569)
 *
 * - เปิดลิงก์ด้วยบัญชีที่ไม่ใช่ของคู่ (มักเป็นมือถือของผู้สมัคร) ต้องรู้ตั้งแต่เปิดหน้า ไม่ใช่หลังเซ็นจนจบ
 *   และมีทางให้คู่เซ็นบนเครื่องเดียวกันได้ (ออกจากระบบ แล้วกลับมาที่ลิงก์)
 * - คู่ที่ยังไม่มีบัญชีไปหน้าสร้างบัญชีนักกีฬาที่เติมข้อมูลให้ ไม่ใช่หน้าเข้าสู่ระบบของยิม
 */
class RacePartnerLinkTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00'));
        Notification::fake();
    }

    protected function doubles(): array
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'คู่ ผสม'), partner: ['email' => 'mate@example.test', 'first_name' => 'มิ้นท์', 'phone' => '0891112222'], sign: false);

        return [$race, $entry, $entry->partner()];
    }

    #[Test]
    public function the_registrant_opening_the_partner_link_is_told_up_front_and_can_hand_the_phone_over(): void
    {
        [, $entry, $partner] = $this->doubles();
        $owner = $entry->user;

        $page = Livewire::actingAs($owner)->test(AthleteJoin::class, ['token' => $partner->claim_token])
            ->assertSee('หน้านี้สำหรับ มิ้นท์ ใจดี')
            ->assertSee('ซึ่งเป็นผู้สมัครใบนี้')
            ->assertSee('ให้ มิ้นท์ เซ็นบนเครื่องนี้')
            ->assertSee('หรือส่งลิงก์ให้ มิ้นท์ เปิดบนมือถือของตัวเอง')
            // ไม่มีฟอร์มให้กรอกและเซ็นเปล่า ๆ แล้วค่อยเจอ error ตอนกดยืนยัน
            ->assertDontSee('ยืนยันข้อมูลและเซ็น')
            ->call('confirm')
            ->assertSet('error', null);

        $this->assertNull($partner->fresh()->user_id);

        // คู่ยังไม่มีบัญชี: ออกจากบัญชีผู้สมัคร ไปสร้างบัญชีของคู่ แล้วกลับมาที่ลิงก์เดิม
        $page->call('switchAccount')->assertRedirect(route('race.signup'));
        $this->assertGuest();
        $this->assertSame(route('race.athlete', $partner->claim_token), session('url.intended'));
    }

    #[Test]
    public function an_account_already_racing_in_another_entry_is_told_before_filling_anything(): void
    {
        [$race, , $partner] = $this->doubles();
        // คู่ใช้บัญชีอีกอันที่ลงเดี่ยวไว้แล้ว (อีเมลคนละอันกับที่ผู้สมัครกรอกให้)
        $mate = $this->makeRacer(['email' => 'mint.other@example.test']);
        $other = $this->enter($this->category($race, 'เดี่ยว หญิง'), $mate);

        Livewire::actingAs($mate)->test(AthleteJoin::class, ['token' => $partner->claim_token])
            ->assertSee('ซึ่งมีชื่อลงแข่งในใบสมัคร '.$other->reference.' ของงานนี้แล้ว')
            ->assertDontSee('ยืนยันข้อมูลและเซ็น')
            ->assertDontSee('หรือส่งลิงก์ให้')
            // อีเมลที่ผู้สมัครกรอกให้ยังไม่มีบัญชี สลับบัญชีพาไปสร้างบัญชี
            ->call('switchAccount')
            ->assertRedirect(route('race.signup'));
    }

    #[Test]
    public function signed_out_partners_without_an_account_land_on_a_prefilled_racer_signup_and_come_back_to_sign(): void
    {
        [, $entry, $partner] = $this->doubles();

        $this->get($partner->claimUrl())->assertRedirect(route('race.signup'));
        $this->assertSame($partner->claimUrl(), session('url.intended'));

        Livewire::test(RacerSignup::class)
            ->assertSet('first_name', 'มิ้นท์')
            ->assertSet('last_name', 'ใจดี')
            ->assertSet('email', 'mate@example.test')
            ->assertSet('phone', '0891112222')
            ->assertSee($entry->user->displayName().' สมัคร')
            ->assertSee('สร้างบัญชีของ มิ้นท์ เองเพื่ออ่านและเซ็นแบบยินยอม')
            ->set('password', 'Race-Day-2570!')
            ->set('password_confirmation', 'Race-Day-2570!')
            ->set('accept', true)
            ->call('register')
            ->assertHasNoErrors()
            ->assertRedirect($partner->claimUrl());

        $this->assertAuthenticated();
        $this->get($partner->claimUrl())->assertOk()->assertSee('ยืนยันข้อมูลและเซ็น')->assertDontSee('หน้านี้สำหรับ');
    }

    #[Test]
    public function signed_out_partners_who_already_have_an_account_get_the_race_login_with_their_email(): void
    {
        [, , $partner] = $this->doubles();
        $this->makeRacer(['email' => 'mate@example.test']);

        $this->get($partner->claimUrl())->assertRedirect(route('login'));

        Volt::test('pages.auth.login')
            ->assertSet('form.email', 'mate@example.test')
            ->assertSee('เข้าสู่ระบบด้วยบัญชีของ มิ้นท์ เองเพื่ออ่านและเซ็นแบบยินยอม')
            // ทางสมัครด้านล่างไปหน้าสร้างบัญชีนักกีฬา ไม่ใช่สมัครสมาชิกยิมหรือเทรนเนอร์
            ->assertSee('สร้างบัญชีนักกีฬา')
            ->assertDontSee('สมัครเป็นเทรนเนอร์');

        // หน้าเข้าสู่ระบบปกติ (ไม่ได้มาจากงานแข่ง) ไม่เปลี่ยน
        session()->forget('url.intended');
        Volt::test('pages.auth.login')->assertSet('form.email', '')->assertSee('สมัครเป็นเทรนเนอร์');
    }

    #[Test]
    public function the_registrant_can_let_the_partner_sign_on_the_same_phone_then_come_back_to_pay(): void
    {
        [, $entry, $partner] = $this->doubles();
        $owner = $entry->user;

        Livewire::actingAs($owner)->test(EntryPage::class, ['reference' => $entry->reference])
            ->assertSee('ให้ มิ้นท์ เซ็นบนเครื่องนี้')
            ->call('signOnThisDevice', $partner->id)
            ->assertRedirect(route('race.signup'));

        $this->assertGuest();
        $this->assertSame($partner->claimUrl(), session('url.intended'));

        // คู่เซ็นแล้วบนเครื่องเดียวกัน: ปุ่มให้ผู้สมัครกลับมาชำระ
        $mate = $this->makeRacer(['email' => 'mate@example.test']);
        app(RaceRegistrationService::class)->claim($partner, $mate,
            $this->athlete(['gender' => 'female', 'email' => 'mate@example.test', 'first_name' => 'มิ้นท์']), $this->consentFor('มิ้นท์ ใจดี'));

        Livewire::actingAs($mate)->test(EntryPage::class, ['reference' => $entry->reference])
            ->assertSee('ให้ '.$owner->displayName().' ชำระบนเครื่องนี้')
            // คู่ไม่ใช่ผู้สมัคร ส่งลิงก์แทนผู้สมัครไม่ได้
            ->call('signOnThisDevice', $partner->id)
            ->assertNoRedirect()
            ->call('switchToPayer')
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertSame(route('race.entry', $entry->reference), session('url.intended'));
    }

    #[Test]
    public function the_wizard_tells_the_registrant_the_partner_signs_by_link_not_after_payment(): void
    {
        $race = $this->makeRace();
        $owner = $this->makeRacer();

        Livewire::actingAs($owner)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $this->category($race, 'คู่ ผสม')->id)
            ->assertSee('ได้ลิงก์ทางอีเมลเพื่ออ่านและเซ็นแบบยินยอมเอง')
            ->assertDontSee('ได้ลิงก์ยืนยันทางอีเมลหลังชำระ');
    }

    #[Test]
    public function the_admin_entry_list_shows_every_athletes_profile_photo(): void
    {
        [, $entry, $partner] = $this->doubles();
        $entry->athletes->firstWhere('position', 1)->update(['photo' => 'races/'.$entry->race_id.'/athletes/owner.jpg']);
        $this->actingAs($this->makeAdmin($this->makeGym()));

        Livewire::test(ListRaceEntries::class)
            ->assertSee(url(RaceAthletePhoto::url('races/'.$entry->race_id.'/athletes/owner.jpg')), false)
            // คนที่ยังไม่มีรูปเป็นวงกลมอักษรแรกของชื่อ
            ->assertSee(RaceAthletePhoto::placeholder($partner->first_name), false);
    }

    #[Test]
    public function the_photo_placeholder_uses_the_first_letter_and_keeps_thai_leading_vowels(): void
    {
        $decode = fn (string $uri) => base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')));

        $this->assertStringContainsString('>ม</text>', $decode(RaceAthletePhoto::placeholder('มิ้นท์')));
        $this->assertStringContainsString('>เอ</text>', $decode(RaceAthletePhoto::placeholder('เอก')));
        $this->assertStringContainsString('>J</text>', $decode(RaceAthletePhoto::placeholder('john')));
        $this->assertStringContainsString('>?</text>', $decode(RaceAthletePhoto::placeholder(null)));
    }
}
