<?php

namespace Tests\Feature\Races;

use App\Exceptions\RaceException;
use App\Filament\Resources\RaceEntries\Pages\ListRaceEntries;
use App\Livewire\Race\AthleteJoin;
use App\Livewire\Race\EntryPage;
use App\Livewire\Race\RacerSignup;
use App\Livewire\Race\Registration;
use App\Models\RaceConsent;
use App\Models\RaceEntry;
use App\Notifications\RaceNotice;
use App\Services\Races\RaceConsentService;
use App\Support\RaceAthletePhoto;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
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
 * - อยู่ด้วยกัน คู่เซ็นเองบนเครื่องของผู้สมัครได้เลย ไม่ต้องมีบัญชี ไม่ต้องออกจากระบบ (ขอ 15 ธ.ค. 2569)
 *   บันทึกว่าเซ็นบนเครื่องของใคร ส่งสำเนาถึงอีเมลของคู่ และคู่ยังผูกบัญชีของตัวเองภายหลังได้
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

    /** ข้อมูลผู้แข่งแบบที่ฟอร์มในหน้าสมัครส่งมา (วันเกิดแยกช่อง ปี พ.ศ.) */
    protected function formFor(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'สมชาย', 'last_name' => 'ใจดี', 'nickname' => '', 'gender' => 'male',
            'bd_day' => 10, 'bd_month' => 5, 'bd_year' => 2538, 'email' => 'racer'.uniqid().'@example.test', 'phone' => '0812345678',
            'shirt_size' => 'M', 'run_5k_minutes' => 28, 'emergency_name' => 'แม่', 'emergency_phone' => '0898765432', 'medical_note' => '',
        ], $overrides);
    }

    protected function doubles(): array
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'คู่ ผสม'), partner: ['email' => 'mate@example.test', 'first_name' => 'มิ้นท์', 'phone' => '0891112222'], sign: false);

        return [$race, $entry, $entry->partner()];
    }

    #[Test]
    public function the_registrant_opening_the_partner_link_can_hand_the_phone_over_without_logging_out(): void
    {
        [, $entry, $partner] = $this->doubles();
        $owner = $entry->user;

        Livewire::actingAs($owner)->test(AthleteJoin::class, ['token' => $partner->claim_token])
            ->assertSee('ให้ มิ้นท์ เซ็นบนเครื่องนี้')
            ->assertSee('ไม่ต้องออกจากบัญชีของคุณ')
            ->assertSee(route('race.entry', [$entry->reference, 'sign' => $partner->id]), false)
            ->assertSee('หรือส่งลิงก์ให้ มิ้นท์ เปิดบนมือถือของตัวเอง')
            // ไม่มีฟอร์มให้กรอกและเซ็นด้วยบัญชีของผู้สมัคร
            ->assertDontSee('ยืนยันข้อมูลและเซ็น')
            ->call('confirm')
            ->assertSet('error', null);

        $this->assertAuthenticatedAs($owner);
        $this->assertNull($partner->fresh()->user_id);
    }

    #[Test]
    public function an_account_already_racing_doubles_elsewhere_is_told_before_filling_anything(): void
    {
        [$race, , $partner] = $this->doubles();
        // คู่ใช้บัญชีอีกอันที่ลงคู่กับคนอื่นไว้แล้ว (อีเมลคนละอันกับที่ผู้สมัครกรอกให้)
        $mate = $this->makeRacer(['email' => 'mint.other@example.test']);
        $other = $this->enter($this->category($race, 'คู่ หญิง'), $mate, partner: ['email' => 'friend@example.test']);

        Livewire::actingAs($mate)->test(AthleteJoin::class, ['token' => $partner->claim_token])
            ->assertSee('ซึ่งลงแข่งประเภทคู่ไว้แล้วในใบสมัคร '.$other->reference)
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
    public function the_partner_signs_on_the_registrants_phone_without_an_account_then_the_registrant_pays(): void
    {
        [, $entry, $partner] = $this->doubles();
        $owner = $entry->user;

        // มาจากปุ่มในหน้าลิงก์ของคู่ (?sign=) เปิดฟอร์มของคู่ทันที
        $page = Livewire::withQueryParams(['sign' => $partner->id])->actingAs($owner)->test(EntryPage::class, ['reference' => $entry->reference])
            ->assertSet('signing', $partner->id)
            ->assertSee('ส่งเครื่องให้ มิ้นท์ อ่านและเซ็นเอง')
            ->assertSee('ส่งสำเนาไปที่ mate@example.test')
            ->assertSee('ฉัน (มิ้นท์) อ่านและยอมรับ')
            ->set('consent', $this->consentFor('มิ้นท์ ใจดี'))
            ->call('sign')
            ->assertHasErrors(['consent.accept_rules'])
            ->assertSee('ให้ มิ้นท์ ติ๊กยอมรับกติกาการแข่งขันด้วย')
            ->set('consent.accept_rules', true)
            ->call('sign')
            ->assertHasNoErrors()
            ->assertSet('signing', null)
            ->assertSet('flash', 'เซ็นแบบรับทราบความเสี่ยงของ มิ้นท์ ใจดี แล้ว ส่งสำเนาไปที่ mate@example.test แล้ว ทุกคนเซ็นครบ ชำระเงินได้เลย');

        $this->assertAuthenticatedAs($owner);
        $partner->refresh();
        $consent = $partner->currentConsent();
        $this->assertSame(RaceConsent::METHOD_IN_PERSON, $consent->method);
        $this->assertSame($owner->id, $consent->signed_by_user_id);
        $this->assertSame('มิ้นท์ ใจดี บนเครื่องของ '.$owner->displayName(), $consent->signedByLabel());
        $this->assertNull($partner->user_id, 'คู่ไม่ต้องมีบัญชี');
        $this->assertNotNull($partner->accepted_at, 'คู่ยอมรับกติกาเองบนเครื่องนี้');
        $this->assertTrue($partner->signedInPerson());
        $this->assertFalse($partner->acceptedByGuardian());
        $this->assertNotNull($partner->linkUrl(), 'ยังผูกบัญชีของตัวเองภายหลังได้');
        $this->assertTrue($entry->fresh()->canPayNow());

        // คู่ได้สำเนาทางอีเมลของตัวเอง ใครไม่ได้เซ็นเองจะรู้ทันที
        Notification::assertSentOnDemand(RaceNotice::class, fn (RaceNotice $n, $c, $notifiable) => $notifiable->routes['mail'] === 'mate@example.test'
            && str_contains($n->title, 'สำเนาแบบยินยอมที่คุณเซ็น') && $n->url === $partner->linkUrl()
            && str_contains($n->body, 'บนเครื่องของ '.$owner->displayName()));

        $page->assertSee('ชำระเงินเพื่อยืนยันที่ของคุณ')->assertSee('บนเครื่องของ '.$owner->displayName());
    }

    #[Test]
    public function a_partner_who_signed_on_the_registrants_phone_can_link_their_own_account_later_without_signing_again(): void
    {
        [, $entry, $partner] = $this->doubles();
        app(RaceConsentService::class)->sign($partner, $this->consentFor('มิ้นท์ ใจดี') + ['accept_rules' => true], $entry->user);
        $mate = $this->makeRacer(['email' => 'mate@example.test']);

        Livewire::actingAs($mate)->test(AthleteJoin::class, ['token' => $partner->claim_token])
            ->assertSee('คุณเซ็นแล้ว ไม่ต้องเซ็นซ้ำ')
            ->assertSee('เซ็นบนเครื่องของ '.$entry->user->displayName())
            ->assertDontSee('ยืนยันข้อมูลและเซ็น')
            ->call('linkAccount')
            ->assertRedirect(route('race.entry', $entry->reference));

        $partner->refresh();
        $this->assertSame($mate->id, $partner->user_id);
        $this->assertTrue($partner->hasValidConsent(), 'ไม่ต้องเซ็นซ้ำ');
        $this->assertSame(1, $partner->consents()->count());
        $this->actingAs($mate)->get(route('race.entry', $entry->reference))->assertOk();
    }

    #[Test]
    public function the_partner_can_sign_on_the_registrants_phone_right_in_the_registration_wizard(): void
    {
        $race = $this->makeRace();
        $owner = $this->makeRacer();

        $page = Livewire::actingAs($owner)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $this->category($race, 'คู่ ผสม')->id)
            ->set('athletes.0', array_merge($this->formFor(), ['email' => $owner->email, 'first_name' => $owner->first_name, 'last_name' => $owner->last_name]))
            ->set('athletes.1', $this->formFor(['first_name' => 'มิ้นท์', 'last_name' => 'ใจดี', 'gender' => 'female', 'email' => 'mate@example.test']))
            ->call('toConfirm')
            ->assertSet('step', 3)
            ->assertSee('ให้ มิ้นท์ เซ็นบนเครื่องนี้เลย')
            ->assertSee('เซ็นและส่งลิงก์ให้คู่เซ็น')
            ->call('signHere', 1)
            ->assertSee('ส่งเครื่องให้ มิ้นท์ อ่านและเซ็นเอง')
            // ไม่มีใครต้องรอลิงก์แล้ว ปุ่มไปชำระเงินเลย
            ->assertSee('เซ็นและไปชำระเงิน')
            ->set('rulesRead', true)->set('acceptRules', true)
            ->set('consents.0', $this->consentFor($owner->first_name.' '.$owner->last_name))
            ->set('consents.1', $this->consentFor('มิ้นท์ ใจดี'))
            ->call('submit')
            ->assertHasErrors(['consents.1.accept_rules'])
            ->set('consents.1.accept_rules', true)
            ->call('submit')
            ->assertHasNoErrors();

        $entry = RaceEntry::latest('id')->firstOrFail();
        $page->assertRedirect(route('race.entry', $entry->reference));
        $this->assertTrue($entry->canPayNow(), 'ทุกคนเซ็นครบ ชำระได้ทันที');
        $this->assertSame(RaceConsent::METHOD_ONLINE, $entry->captain()->currentConsent()->method);
        $mate = $entry->partner();
        $this->assertSame(RaceConsent::METHOD_IN_PERSON, $mate->currentConsent()->method);
        $this->assertNull($mate->user_id);
        $this->assertNotNull($mate->accepted_at);
        $this->assertNotNull($mate->linkUrl());

        // คู่ได้สำเนา ไม่ได้ลิงก์ให้เซ็นซ้ำ
        Notification::assertSentOnDemand(RaceNotice::class, fn (RaceNotice $n, $c, $notifiable) => $notifiable->routes['mail'] === 'mate@example.test' && str_contains($n->title, 'สำเนาแบบยินยอม'));
        Notification::assertSentOnDemandTimes(RaceNotice::class, 1);

        // เปลี่ยนใจกลับไปส่งลิงก์ได้
        Livewire::actingAs($this->makeRacer())->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $this->category($race, 'คู่ ชาย')->id)
            ->set('athletes.1', $this->formFor(['first_name' => 'ต้น', 'last_name' => 'กล้า', 'email' => 'ton@example.test']))
            ->set('athletes.0', $this->formFor())
            ->call('toConfirm')
            ->call('signHere', 1)
            ->assertSet('inPerson', [1])
            ->call('signByLink', 1)
            ->assertSet('inPerson', [])
            ->assertSee('ให้ ต้น เซ็นบนเครื่องนี้เลย');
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

    #[Test]
    public function one_person_may_race_one_singles_and_one_doubles_entry_but_not_two_of_the_same(): void
    {
        $race = $this->makeRace();
        $art = $this->makeRacer(['email' => 'art@example.test']);
        $singles = $this->enter($this->category($race, 'เดี่ยว ชาย'), $art);

        // ลงเดี่ยวไว้แล้ว มาสมัครคู่ของตัวเอง: เริ่มจาก "ฉันเป็นหนึ่งในทีม" ไม่ต้องสร้างบัญชีที่สองแบบที่เคยเกิดขึ้น
        Livewire::actingAs($art)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $this->category($race, 'คู่ ผสม')->id)
            ->assertSet('forMe', true)
            ->assertSet('athletes.0.email', 'art@example.test')
            ->assertDontSee('ไว้แล้วในใบ');

        $doubles = $this->enter($this->category($race, 'คู่ ผสม'), $art, partner: ['email' => 'tuang@example.test']);
        $this->assertTrue($doubles->registrantRaces());
        $this->assertNotSame($singles->id, $doubles->id);

        // แบบเดียวกันซ้ำไม่ได้ ทั้งเดี่ยวและคู่
        try {
            $this->enter($this->category($race, 'เดี่ยว ชาย'), $art);
            $this->fail('ลงเดี่ยวซ้ำไม่ได้');
        } catch (RaceException $e) {
            $this->assertStringContainsString('คุณลงแข่งประเภทเดี่ยวไว้แล้วในใบสมัคร '.$singles->reference, $e->getMessage());
        }

        Livewire::actingAs($art)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $this->category($race, 'คู่ ชาย')->id)
            ->assertSet('forMe', false)
            ->assertSee('คุณลงคู่ไว้แล้วในใบ '.$doubles->reference.' ลงได้อย่างละหนึ่งใบ');
    }

    #[Test]
    public function a_partner_who_already_races_singles_can_still_sign_the_doubles_link(): void
    {
        [$race, $entry, $partner] = $this->doubles();
        $mate = $this->makeRacer(['email' => 'mate@example.test']);
        $this->enter($this->category($race, 'เดี่ยว หญิง'), $mate, partner: []);

        Livewire::actingAs($mate)->test(AthleteJoin::class, ['token' => $partner->claim_token])
            ->assertDontSee('หน้านี้สำหรับ')
            ->assertSee('ยืนยันข้อมูลและเซ็น')
            ->set('form.shirt_size', 'S')
            ->set('rulesRead', true)->set('acceptRules', true)->set('consent', $this->consentFor('มิ้นท์ ใจดี'))
            ->call('confirm')
            ->assertHasNoErrors()
            ->assertSet('error', null)
            ->assertRedirect(route('race.entry', $entry->reference));

        $this->assertSame($mate->id, $partner->fresh()->user_id);
    }

    #[Test]
    public function a_partner_already_in_another_doubles_entry_is_flagged_on_step_two_not_after_signing(): void
    {
        $race = $this->makeRace();
        $this->enter($this->category($race, 'คู่ หญิง'), partner: ['email' => 'busy@example.test']);
        $owner = $this->makeRacer();

        Livewire::actingAs($owner)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $this->category($race, 'คู่ ผสม')->id)
            ->set('athletes.0', array_merge($this->formFor(), ['email' => $owner->email]))
            ->set('athletes.1', $this->formFor(['first_name' => 'ยุ่ง', 'last_name' => 'มาก', 'gender' => 'female', 'email' => 'BUSY@example.test']))
            ->call('toConfirm')
            ->assertSet('step', 2)
            ->assertHasErrors(['athletes.1.email'])
            ->assertSee('อีเมลนี้ลงแข่งประเภทคู่ของงานนี้ไว้แล้ว')
            ->assertSet('error', 'ผู้แข่ง ยุ่ง มาก ลงแข่งประเภทคู่ของงานนี้ไว้แล้ว คนหนึ่งลงได้อย่างละหนึ่งใบ (เดี่ยวหนึ่ง คู่หนึ่ง) เปลี่ยนเป็นคนอื่น หรือเลือกประเภทอีกแบบ')
            // คนที่ลงเดี่ยวไว้ เป็นคู่ได้
            ->set('athletes.1.email', 'free@example.test')
            ->call('toConfirm')
            ->assertHasNoErrors()
            ->assertSet('step', 3);
    }

    #[Test]
    public function deploying_updates_the_live_first_race_rules_to_one_singles_and_one_doubles(): void
    {
        $race = $this->makeRace(['rules' => "## 2. ประเภท\n\n- หนึ่งคนลงแข่งได้หนึ่งใบสมัครต่องาน\n"]);
        $version = $race->fresh()->rules_version;

        (require database_path('migrations/2026_12_16_130000_race_one_singles_and_doubles.php'))->up();

        $race->refresh();
        $this->assertStringContainsString('- หนึ่งคนลงแข่งได้ประเภทเดี่ยวหนึ่งใบและประเภทคู่หนึ่งใบต่องาน', $race->rules);
        $this->assertStringNotContainsString('หนึ่งใบสมัครต่องาน', $race->rules);
        $this->assertSame($version + 1, $race->rules_version);
    }

    #[Test]
    public function phone_photos_turned_sideways_come_out_upright_after_cropping(): void
    {
        Storage::fake('public');
        // ไฟล์แนวนอน 1200x800 ที่กล้องบอกให้หมุนตามเข็ม (EXIF 6) ขอบซ้ายของไฟล์คือด้านบนของรูปที่เห็น
        $im = imagecreatetruecolor(1200, 800);
        imagefill($im, 0, 0, imagecolorallocate($im, 0, 0, 255));
        imagefilledrectangle($im, 0, 0, 329, 799, imagecolorallocate($im, 255, 0, 0));
        ob_start();
        imagejpeg($im, null, 95);
        $jpeg = $this->withOrientation((string) ob_get_clean(), 6);

        $path = RaceAthletePhoto::store(UploadedFile::fake()->createWithContent('me.jpg', $jpeg), 1);
        $out = imagecreatefromstring(Storage::disk('public')->get($path));

        $this->assertSame([720, 720], [imagesx($out), imagesy($out)]);
        // ด้านบนเป็นสีแดง (ขอบซ้ายของไฟล์) ด้านล่างเป็นสีน้ำเงิน: ตัดก่อนแล้วหมุนรูปเล็ก ได้ผลเหมือนหมุนรูปเต็มก่อนตัด
        // ตัดค่อนขึ้นบน 30% แถบแดงจึงสูงราว 189 พิกเซล (ถ้าตัดกลางจะเหลือราว 117)
        $top = imagecolorsforindex($out, imagecolorat($out, 360, 150));
        $bottom = imagecolorsforindex($out, imagecolorat($out, 360, 240));
        $this->assertGreaterThan(200, $top['red']);
        $this->assertLessThan(60, $top['blue']);
        $this->assertGreaterThan(200, $bottom['blue']);
        $this->assertLessThan(60, $bottom['red']);
    }

    #[Test]
    public function big_phone_photos_reserve_enough_memory_and_oversized_ones_get_a_message_not_a_500(): void
    {
        $before = ini_get('memory_limit');

        try {
            // เหลือที่ว่างแค่ 32 MB เหมือนเซิร์ฟเวอร์ที่ตั้ง 128M
            $tight = memory_get_usage(true) + 32 * 1024 * 1024;
            ini_set('memory_limit', (string) $tight);
            // รูป 24 ล้านพิกเซลจาก iPhone ต้องการราว 120 MB: เพิ่มให้ก่อนเปิดรูป
            $this->assertTrue(RaceAthletePhoto::reserveMemory(5712 * 4284));
            $this->assertGreaterThan($tight + 100 * 1024 * 1024, (int) ini_get('memory_limit'));

            // ไฟล์ที่บอกขนาด 10000x10000 (100 ล้านพิกเซล) ไม่เปิดเลย บอกผู้ใช้แทน
            $png = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NNCCCCC', 10000, 10000, 8, 2, 0, 0, 0);
            $png .= pack('N', crc32('IHDR'.substr($png, 16, 13))).pack('N', 0).'IEND'.pack('N', crc32('IEND'));

            try {
                RaceAthletePhoto::store(UploadedFile::fake()->createWithContent('huge.png', $png), 1);
                $this->fail('รูปใหญ่เกินต้องบอกผู้ใช้');
            } catch (\RuntimeException $e) {
                $this->assertSame(RaceAthletePhoto::TOO_LARGE, $e->getMessage());
            }
        } finally {
            ini_set('memory_limit', $before);
        }
    }

    #[Test]
    public function photo_previews_never_put_double_equals_in_the_url_which_the_live_server_blocks(): void
    {
        $race = $this->makeRace();
        $owner = $this->makeRacer();

        // base64 ของ "IMG_1234.jpeg" ลงท้ายด้วย "==" ลิงก์ของ Livewire จึงมี "==" และเซิร์ฟเวอร์จริงตอบ 403
        $page = Livewire::actingAs($owner)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $this->category($race, 'คู่ ผสม')->id)
            ->set('photos.1', UploadedFile::fake()->image('IMG_1234.jpeg', 400, 400));

        $upload = $page->get('photos.1');
        $this->assertStringContainsString('==', $upload->getFilename());

        $url = RaceAthletePhoto::previewUrl($upload);
        $this->assertStringStartsWith('/race/photo-preview?', $url);
        $this->assertStringNotContainsString('=', str_replace(['f=', 'expires=', 'signature='], '', $url));
        $page->assertSee($url);

        $this->actingAs($owner)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // ลิงก์ที่แก้เองใช้ไม่ได้ และออกนอกโฟลเดอร์ไฟล์ชั่วคราวไม่ได้
        $this->actingAs($owner)->get(str_replace('signature=', 'signature=0', $url))->assertStatus(401);
        $sneaky = URL::temporarySignedRoute('race.photo-preview', now()->addHour(), ['f' => bin2hex('../../.env')], absolute: false);
        $this->actingAs($owner)->get($sneaky)->assertNotFound();
        $this->assertNull(RaceAthletePhoto::previewUrl(null));
    }

    /** ใส่ EXIF Orientation ลงใน JPEG (ส่วน APP1 หลัง SOI) แบบที่กล้องมือถือเขียน */
    protected function withOrientation(string $jpeg, int $orientation): string
    {
        $tiff = 'MM'.pack('n', 42).pack('N', 8).pack('n', 1).pack('nnN', 0x0112, 3, 1).pack('n', $orientation)."\0\0".pack('N', 0);
        $app1 = "Exif\0\0".$tiff;

        return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2);
    }
}
