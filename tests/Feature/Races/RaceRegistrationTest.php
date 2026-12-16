<?php

namespace Tests\Feature\Races;

use App\Enums\RaceEntryStatus;
use App\Enums\RaceStatus;
use App\Enums\UserRole;
use App\Exceptions\RaceException;
use App\Livewire\Race\AthleteJoin;
use App\Livewire\Race\EntryPage;
use App\Livewire\Race\RacerSignup;
use App\Livewire\Race\Registration;
use App\Models\Payment;
use App\Models\Race;
use App\Models\RaceConsent;
use App\Models\RaceCoupon;
use App\Models\RaceEntry;
use App\Models\User;
use App\Notifications\RaceNotice;
use App\Services\Races\RaceNotifier;
use App\Services\Races\RacePaymentService;
use App\Services\Races\RaceRegistrationService;
use App\Support\RaceDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** หน้างานแข่ง สมัครเดี่ยว/คู่/เด็ก สมัครให้คนอื่น ราคาและที่ว่าง ผู้แข่งยืนยันผ่านลิงก์ และหมดเวลาชำระ */
class RaceRegistrationTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00'));
        Notification::fake();
    }

    protected function service(): RaceRegistrationService
    {
        return app(RaceRegistrationService::class);
    }

    #[Test]
    public function the_promo_page_shows_per_team_doubles_prices_kids_categories_and_station_photos(): void
    {
        $race = $this->makeRace();

        $this->get('/race')->assertRedirect($race->url());

        $this->get($race->url())
            ->assertOk()
            ->assertSee('Srisawan Hybrid Race ครั้งที่ 1')
            ->assertSee('เดี่ยว ชาย')
            ->assertSee('คู่ ผสม')
            // เดี่ยว 490 (เต็ม 800) ต่อคน คู่คนละ 390 (เต็ม 600) ทีมชำระรวม 780 เด็กฟรี แสดงราคาเต็มเดี่ยว 500 คู่คนละ 400 ขีดฆ่า
            ->assertSee('race-pass-baht">฿</span>490', false)
            ->assertSee('race-pass-baht">฿</span>390', false)
            ->assertSee('ต่อคน')
            ->assertSee('line-through decoration-2">฿800', false)
            ->assertSee('line-through decoration-2">฿600', false)
            ->assertSee('<span class="line-through">฿500</span> ต่อคน', false)
            ->assertSee('<span class="line-through">฿400</span> ต่อคน', false)
            ->assertSee('ทีม 2 คน ชำระรวม ฿780')
            ->assertSeeText('ค่าสมัครเริ่ม ฿600 ฿390 · เด็กฟรี')
            ->assertSee('เดี่ยว เด็ก')
            ->assertSee('อายุ 8–14 ปี')
            ->assertSee('ฟรี')
            ->assertSee('line-through', false)
            ->assertSee('วิ่งรวม 4 กม.')
            ->assertSee('images/race/stations/sled_pull.jpg')
            ->assertSee('Sled Push')
            // ไม่มีเสื้อและเหรียญ กำหนดการเป็นช่วงปล่อยตัวแต่ละประเภท คำถามที่พบบ่อยซ่อนไว้
            ->assertDontSee('เสื้อที่ระลึก')
            ->assertDontSee('เหรียญผู้พิชิต')
            ->assertSee('09:00–19:00 น.')
            ->assertSee('ปล่อยตัวช่วง 16:45–19:00 น.')
            ->assertDontSee('มีคำถาม?')
            ->assertDontSee('#faq', false)
            // เงินรางวัล สถานที่พร้อมแผนที่ และผู้สนับสนุน (ยอดรับรวมซ่อนไว้หลังบ้าน)
            ->assertSee('เงินรางวัล Overall')
            ->assertSee('฿800')
            ->assertSee('฿300')
            ->assertDontSee('ทุกประเภท ยกเว้น')
            ->assertDontSee('รับรวม')
            ->assertSee('สนามทดสอบ')
            ->assertSee('maps.google.com/maps?', false)
            ->assertSee('google.com/maps/dir/', false)
            ->assertSee('สนับสนุนโดย')
            ->assertSee('races/sponsors/srisawan-hospital.png', false);

        $this->get(route('race.rules', $race->slug))->assertOk()->assertSee('กติกา');
    }

    #[Test]
    public function a_draft_race_is_hidden_from_the_public_but_staff_can_preview_it(): void
    {
        $race = $this->makeRace(['status' => RaceStatus::Draft]);

        $this->get($race->url())->assertNotFound();
        $this->get('/race')->assertOk()->assertSee('ยังไม่มีงานแข่งที่ประกาศ');

        $this->actingAs($this->makeAdmin($this->makeGym()))->get($race->url())->assertOk()->assertSee('ร่าง');
    }

    #[Test]
    public function registering_needs_an_account_and_the_racer_signup_returns_to_the_form(): void
    {
        $race = $this->makeRace();
        $register = route('race.register', $race->slug);

        $this->get($register)->assertRedirect(route('race.signup'));

        Livewire::test(RacerSignup::class)
            ->set('first_name', 'วิ่ง')->set('last_name', 'เร็ว')->set('email', 'runner@example.test')
            ->set('phone', '0811111111')->set('password', 'secret-pass-1')->set('password_confirmation', 'secret-pass-1')
            ->set('accept', true)
            ->call('register')
            ->assertHasNoErrors()
            ->assertRedirect($register);

        $user = User::where('email', 'runner@example.test')->firstOrFail();
        $this->assertSame(UserRole::Member, $user->role);
        $this->assertNull($user->member, 'บัญชีนักกีฬาไม่ใช่สมาชิกยิม');
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function a_racer_registers_a_single_entry_through_the_wizard_and_gets_a_payment_hold(): void
    {
        // งานที่แจกเสื้อต้องเลือกไซซ์ (ค่าตั้งต้นครั้งนี้ไม่แจก)
        $race = $this->makeRace(['gives_shirt' => true]);
        $category = $this->category($race, 'เดี่ยว ชาย');
        $user = $this->makeRacer(['first_name' => 'สมชาย', 'last_name' => 'ใจดี']);

        $page = Livewire::actingAs($user)->test(Registration::class, ['slug' => $race->slug])
            ->assertSee('เดี่ยว ชาย')
            ->call('chooseCategory', $category->id)
            ->assertSet('step', 2)
            ->assertSet('athletes.0.first_name', 'สมชาย')
            ->assertSet('athletes.0.email', $user->email)
            ->call('toConfirm')
            ->assertHasErrors(['athletes.0.gender', 'athletes.0.bd_year', 'athletes.0.shirt_size', 'athletes.0.emergency_name', 'athletes.0.run_5k_minutes']);

        $page->set('athletes.0.gender', 'male')
            ->set('athletes.0.bd_day', 10)->set('athletes.0.bd_month', 5)->set('athletes.0.bd_year', 2538)
            ->set('athletes.0.shirt_size', 'L')
            // เวลาวิ่ง 5 กม. เป็นนาทีรวม คนที่กรอกเพซต่อกิโล (6) ได้คำเตือนที่บอกวิธีแก้
            ->set('athletes.0.run_5k_minutes', 6)
            ->set('athletes.0.emergency_name', 'แม่')->set('athletes.0.emergency_phone', '0812345678')
            ->call('toConfirm')
            ->assertHasErrors(['athletes.0.emergency_phone', 'athletes.0.run_5k_minutes'])
            ->assertSee('ไม่ใช่เพซต่อกิโลเมตร')
            ->set('athletes.0.run_5k_minutes', 28)
            ->set('athletes.0.emergency_phone', '0899999999')
            ->call('toConfirm')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            ->assertSee('5 กม. 28 นาที')
            ->assertSee('490.00')
            ->call('submit')
            // ต้องเลื่อนอ่านกติกาและแบบยินยอมจนจบ ติ๊กยอมรับ พิมพ์ชื่อให้ตรง และเซ็นก่อน
            ->assertHasErrors(['rulesRead', 'acceptRules', 'consents.0.read', 'consents.0.agree', 'consents.0.signer_name', 'consents.0.signature'])
            ->set('rulesRead', true)->set('acceptRules', true)
            ->set('consents.0', $this->consentFor('สมชาย ใจดีมาก'))
            ->call('submit')
            ->assertHasErrors(['consents.0.signer_name'])
            ->set('consents.0', $this->consentFor('สมชาย  ใจดี', overrides: ['signature' => 'data:image/png;base64,'.base64_encode('nope')]))
            ->call('submit')
            ->assertHasErrors(['consents.0.signature'])
            ->set('consents.0.signature', $this->signature())
            ->call('submit');

        $entry = RaceEntry::firstOrFail();
        $page->assertRedirect(route('race.entry', $entry->reference));
        $consent = $entry->captain()->consents()->sole();
        $this->assertSame('สมชาย ใจดี', $consent->athlete_name);
        $this->assertFalse($consent->guardian_required);
        $this->assertStringStartsWith('CF-', $consent->reference);
        $this->assertSame(64, strlen($consent->document_hash));
        $this->assertTrue($entry->fresh()->canPayNow());

        $this->assertSame(RaceEntryStatus::PendingPayment, $entry->status);
        $this->assertSame('490.00', $entry->amount);
        $this->assertNull($entry->price_tier);
        $this->assertTrue($entry->registrantRaces());
        $this->assertTrue($entry->hold_expires_at->eq(now()->addMinutes(30)));
        $this->assertSame('1995-05-10', $entry->captain()->birth_date->toDateString());
        $this->assertSame(28, $entry->captain()->run_5k_minutes);
        $this->assertSame($race->rules_version, $entry->captain()->rules_version);
        $this->assertStringStartsWith('HR1-', $entry->reference);

        // เปิดหน้าสมัครอีกครั้งไม่ถูกพาไปหน้าชำระ สมัครใบใหม่ต่อได้ เห็นใบที่ยังรอชำระอยู่ด้านบน
        Livewire::actingAs($user)->test(Registration::class, ['slug' => $race->slug])
            ->assertNoRedirect()
            ->assertSee('คุณมีใบสมัครที่ยังไม่เสร็จ 1 ใบ')
            ->assertSee($entry->reference);
    }

    #[Test]
    public function doubles_check_gender_age_and_distinct_emails(): void
    {
        $race = $this->makeRace();
        $mixed = $this->category($race, 'คู่ ผสม');
        $user = $this->makeRacer();
        $me = $this->athlete(['email' => $user->email]);

        $attempt = fn (array $partner) => $this->service()->register($mixed, $user, [$me, $this->athlete($partner + ['first_name' => 'สมหญิง', 'last_name' => 'รักดี'])]);

        $this->assertRaceError('ทั้งผู้ชายและผู้หญิง', fn () => $attempt(['gender' => 'male']));
        $this->assertRaceError('รับอายุ 15 ปีขึ้นไป', fn () => $attempt(['gender' => 'female', 'birth_date' => '2013-01-01']));
        $this->assertRaceError('อีเมลของตัวเอง', fn () => $attempt(['gender' => 'female', 'email' => strtoupper($user->email)]));
        $this->assertRaceError('ต้องมีรายชื่อผู้แข่งครบทั้ง 2 คน', fn () => $this->service()->register($mixed, $user, [$me]));
        $this->assertRaceError('กรอกชื่อและนามสกุลของผู้แข่งคนที่ 2', fn () => $attempt(['gender' => 'female', 'first_name' => ' ']));

        $entry = $attempt(['gender' => 'female', 'email' => 'partner@example.test']);
        $this->assertSame('780.00', $entry->amount, 'ประเภทคู่คนละ 390 ทีมชำระรวมสองเท่า');
        $this->assertSame('สมชาย ใจดี & สมหญิง รักดี', $entry->athleteNames());
        $this->assertNotNull($entry->partner()->claim_token);
        $this->assertNull($entry->partner()->user_id);
        $this->assertNull($entry->partner()->accepted_at, 'คู่ต้องยอมรับกติกาเอง');
        $this->assertNull($entry->captain()->claim_token, 'ผู้สมัครที่ลงแข่งเองไม่ต้องมีลิงก์');

        // คู่ลงคู่กับคนอื่นอีกใบไม่ได้ (ลงได้อย่างละหนึ่งใบ) แต่ลงเดี่ยวได้
        $other = $this->makeRacer();
        $this->assertRaceError('อีเมล partner@example.test ลงแข่งประเภทคู่ของงานนี้ไว้แล้ว', fn () => $this->service()->register(
            $this->category($race, 'คู่ ผสม'), $other, [$this->athlete(), $this->athlete(['email' => 'partner@example.test', 'gender' => 'female'])],
        ));
        $singles = $this->service()->register(
            $this->category($race, 'เดี่ยว หญิง'), $other, [$this->athlete(['email' => 'partner@example.test', 'gender' => 'female'])], registrantRaces: false,
        );
        $this->assertSame('partner@example.test', $singles->captain()->email);
    }

    #[Test]
    public function capacity_counts_live_holds_and_frees_places_when_holds_expire(): void
    {
        $race = $this->makeRace();
        $category = $this->category($race, 'เดี่ยว หญิง');
        $category->update(['capacity' => 1]);

        $first = $this->enter($category);
        $this->assertRaceError('เต็มแล้ว', fn () => $this->enter($category));

        $this->travel(31)->minutes();
        $this->artisan('races:expire-holds')->assertSuccessful();

        $this->assertSame(RaceEntryStatus::Expired, $first->fresh()->status);
        Notification::assertSentTo($first->user, RaceNotice::class);
        $this->assertSame(RaceEntryStatus::PendingPayment, $this->enter($category)->status);
    }

    #[Test]
    public function the_early_bird_tier_ends_when_its_quota_is_used_or_its_date_passes(): void
    {
        $race = $this->makeRace();
        $category = $this->category($race, 'เดี่ยว ชาย');
        $category->update(['price_tiers' => [['label' => 'Early Bird', 'price' => 1000, 'until' => '2026-12-31 23:59', 'quota' => 1]]]);

        $this->assertSame('1000.00', $this->enter($category)->amount);
        $this->assertSame('490.00', $this->enter($category)->amount, 'โควตาครบแล้ว กลับไปราคาปกติ');

        $other = $this->category($race, 'เดี่ยว หญิง');
        $other->update(['price_tiers' => [['label' => 'Early Bird', 'price' => 1000, 'until' => '2026-12-31 23:59', 'quota' => null]]]);
        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:00'));
        $this->assertSame('490.00', $this->enter($other)->amount, 'หมดเวลา Early Bird แล้ว');
    }

    #[Test]
    public function coupons_discount_the_entry_and_a_fully_free_entry_is_confirmed_at_once(): void
    {
        $race = $this->makeRace();
        $category = $this->category($race, 'เดี่ยว ชาย');
        RaceCoupon::create(['code' => 'gym200', 'name' => 'สมาชิกยิม', 'type' => 'fixed', 'value' => 200, 'race_id' => $race->id, 'is_active' => true]);
        RaceCoupon::create(['code' => 'CREW', 'name' => 'ทีมงาน', 'type' => 'percent', 'value' => 100, 'is_active' => true, 'category_ids' => [$category->id]]);

        $entry = $this->enter($category, coupon: 'GYM200');
        $this->assertSame('290.00', $entry->amount, '490 ลดคูปอง 200');
        $this->assertSame('200.00', $entry->discount_amount);

        $this->assertRaceError('ใช้กับประเภท', fn () => $this->enter($this->category($race, 'เดี่ยว หญิง'), coupon: 'crew'));

        $free = $this->enter($category, coupon: 'crew');
        $this->assertSame(RaceEntryStatus::Confirmed, $free->status);
        $this->assertSame('0.00', $free->amount);
        Notification::assertSentTo($free->user, RaceNotice::class);
    }

    #[Test]
    public function the_partner_claims_their_place_through_their_own_link_and_accepts_the_rules(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'คู่ ผสม'), partner: ['email' => 'mate@example.test', 'first_name' => 'มิ้นท์'], sign: false);
        $seat = $entry->partner();
        $link = $seat->claimUrl();

        // คู่ยังไม่เซ็น ใบจึงยังชำระไม่ได้ กันที่ไว้นานกว่าเวลาชำระปกติระหว่างรอ
        $this->assertTrue($entry->awaitingConsent());
        $this->assertFalse($entry->canPayNow());
        $this->assertTrue($entry->hold_expires_at->eq(now()->addHours(24)));

        $this->assertSame(route('race.athlete', $seat->claim_token), $link);
        // คู่ยังไม่มีบัญชี ไปหน้าสร้างบัญชีนักกีฬา (ไม่ใช่หน้าเข้าสู่ระบบของยิม)
        $this->get($link)->assertRedirect(route('race.signup'));

        // ผู้สมัครเปิดลิงก์ของคู่: ไม่มีฟอร์มให้เซ็นด้วยบัญชีของผู้สมัคร แต่ให้คู่เซ็นบนเครื่องนี้ได้เลย
        Livewire::actingAs($entry->user)->test(AthleteJoin::class, ['token' => $seat->claim_token])
            ->assertSee('ให้ มิ้นท์ เซ็นบนเครื่องนี้')
            ->assertDontSee('ยืนยันข้อมูลและเซ็น')
            ->set('rulesRead', true)->set('acceptRules', true)->set('consent', $this->consentFor('มิ้นท์ ใจดี'))
            ->call('confirm')
            ->assertSet('error', null);
        $this->assertNull($seat->fresh()->user_id);

        $mate = $this->makeRacer(['email' => 'mate@example.test']);
        Livewire::actingAs($mate)->test(AthleteJoin::class, ['token' => $seat->claim_token])
            ->assertSee('สมชาย ใจดี')
            ->assertSet('form.first_name', 'มิ้นท์')
            ->assertSet('form.bd_year', 2538)
            ->set('form.shirt_size', 'S')
            ->set('acceptRules', true)
            ->call('confirm')
            ->assertHasErrors(['rulesRead', 'consent.read', 'consent.agree', 'consent.signature'])
            ->set('rulesRead', true)->set('consent', $this->consentFor('มิ้นท์ ใจดี'))
            ->call('confirm')
            ->assertHasNoErrors()
            ->assertRedirect(route('race.entry', $entry->reference));

        // คู่เซ็นแล้ว ทั้งใบเซ็นครบ ผู้สมัครชำระได้ เวลาชำระอย่างน้อยเท่าเวลาปกติ
        $entry->refresh()->load('athletes.consents');
        $this->assertTrue($entry->consentsComplete());
        $this->assertTrue($entry->canPayNow());
        $this->assertSame($mate->id, $seat->fresh()->currentConsent()->signed_by_user_id);

        $seat->refresh();
        $this->assertSame($mate->id, $seat->user_id);
        $this->assertSame($mate->id, $seat->accepted_by_user_id);
        $this->assertSame('S', $seat->shirt_size);
        $this->assertTrue($seat->hasConfirmed());
        $this->assertNull($seat->claimUrl(), 'ยืนยันแล้วลิงก์ใช้ไม่ได้อีก');

        // คู่เห็นใบสมัครได้ คนอื่นไม่เห็น และลิงก์ใช้ซ้ำโดยบัญชีอื่นไม่ได้
        $this->actingAs($mate)->get($entry->url())->assertOk();
        $stranger = $this->makeRacer();
        $this->actingAs($stranger)->get($entry->url())->assertNotFound();
        $this->assertRaceError('ยืนยันด้วยบัญชีอื่นแล้ว', fn () => $this->service()->claim($seat, $stranger, $this->athlete(['gender' => 'female'])));
    }

    #[Test]
    public function a_registrant_can_enter_a_friend_but_races_in_only_one_entry_and_pays_one_at_a_time(): void
    {
        $race = $this->makeRace();
        $men = $this->category($race, 'เดี่ยว ชาย');
        $user = $this->makeRacer(['first_name' => 'โค้ช', 'last_name' => 'ใหญ่']);

        $page = Livewire::actingAs($user)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $men->id)
            ->assertSet('forMe', true)
            ->assertSet('athletes.0.email', $user->email)
            ->call('setForMe', false)
            ->assertSet('athletes.0.email', '')
            ->set('athletes.0', array_merge($this->formFor(['first_name' => 'ต้น', 'last_name' => 'กล้า']), ['email' => $user->email]))
            ->call('toConfirm')
            ->assertSet('step', 3)
            ->set('rulesRead', true)->set('acceptRules', true)
            ->call('submit')
            ->assertSet('error', 'อีเมลของผู้แข่งคนที่ 1 เป็นอีเมลบัญชีของคุณ ถ้าคุณลงแข่งเองให้เลือก "ฉันลงแข่งด้วย"');

        // สมัครให้คนอื่นไม่ต้องรับรองสุขภาพแทน ผู้แข่งรับรองเองผ่านลิงก์
        $page->set('athletes.0.email', 'ton@example.test')->call('submit')->assertHasNoErrors();

        $friend = RaceEntry::firstOrFail();
        $this->assertFalse($friend->registrantRaces());
        $this->assertSame('ต้น กล้า', $friend->displayName());
        $seat = $friend->captain();
        $this->assertNull($seat->user_id);
        $this->assertNull($seat->accepted_at);
        $this->assertNotNull($seat->claim_token);

        // ผู้แข่งได้ลิงก์มาเซ็นแบบยินยอมทางอีเมลทันที ไม่ต้องรอชำระ
        Notification::assertSentOnDemand(RaceNotice::class, fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === 'ton@example.test');

        // ใบเพื่อนยังไม่เสร็จ ก็สมัครให้ตัวเองต่อได้เลย
        $mine = $this->enter($men, $user);
        $this->assertTrue($mine->registrantRaces());
        $mine->update(['status' => RaceEntryStatus::Confirmed, 'confirmed_at' => now()]);

        // ลงเดี่ยวซ้ำไม่ได้ (ลงได้อย่างละหนึ่งใบ: เดี่ยวหนึ่ง คู่หนึ่ง) แต่ยังสมัครให้คนอื่นได้อีก
        $this->assertRaceError('ลงแข่งประเภทเดี่ยวไว้แล้วในใบสมัคร', fn () => $this->enter($men, $user));
        Livewire::actingAs($user)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $men->id)
            ->assertSet('forMe', false)
            ->assertSee('คุณลงเดี่ยวไว้แล้วในใบ '.$mine->reference.' ลงได้อย่างละหนึ่งใบ');

        $this->actingAs($user)->get(route('race.my'))->assertOk()->assertSee('ต้น กล้า')->assertSee('คุณเป็นผู้สมัคร');
    }

    #[Test]
    public function doubles_list_both_racers_and_the_wizard_requires_the_second_name(): void
    {
        $race = $this->makeRace();
        $mixed = $this->category($race, 'คู่ ผสม');
        $user = $this->makeRacer(['first_name' => 'สมชาย', 'last_name' => 'ใจดี']);

        Livewire::actingAs($user)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $mixed->id)
            ->set('athletes.0', array_merge($this->formFor(), ['email' => $user->email]))
            ->call('toConfirm')
            ->assertHasErrors(['athletes.1.first_name', 'athletes.1.last_name', 'athletes.1.email'])
            ->set('athletes.1', $this->formFor(['first_name' => 'สมหญิง', 'last_name' => 'รักดี', 'gender' => 'female', 'email' => 'ying@example.test', 'phone' => '0855555555']))
            ->call('toConfirm')
            ->assertSet('step', 3)
            ->assertSee('สมหญิง รักดี')
            ->assertSee('ทีม 2 คน (คนละ ฿390)')
            ->assertSee('780.00')
            ->assertSee('เซ็นและส่งลิงก์ให้คู่เซ็น')
            ->set('rulesRead', true)->set('acceptRules', true)
            ->set('consents.0', $this->consentFor('สมชาย ใจดี'))
            ->call('submit');

        $entry = RaceEntry::firstOrFail();
        $this->assertSame('สมชาย ใจดี & สมหญิง รักดี', $entry->athleteNames());
        $this->assertSame('780.00', $entry->amount);

        Livewire::actingAs($user)->test(EntryPage::class, ['reference' => $entry->reference])
            ->assertSee('รายชื่อผู้แข่ง (2 คน)')
            ->assertSee('สมหญิง รักดี')
            ->assertSee($entry->partner()->claimUrl());
    }

    #[Test]
    public function a_guardian_enters_kids_who_need_no_account_and_the_age_range_is_checked(): void
    {
        $race = $this->makeRace();
        $kids = $this->category($race, 'เดี่ยว เด็ก');
        $parent = $this->makeRacer(['first_name' => 'แม่', 'last_name' => 'น้องฟ้า', 'phone' => '0861112222']);
        $kid = ['first_name' => 'ฟ้า', 'last_name' => 'ใส', 'gender' => 'female', 'email' => null, 'phone' => null, 'emergency_name' => 'แม่', 'emergency_phone' => '0861112222'];

        $this->assertRaceError('รับอายุ 8–14 ปี', fn () => $this->service()->register($kids, $parent, [$this->athlete($kid + ['birth_date' => '1990-01-01'])]));
        $this->assertRaceError('รับอายุ 8–14 ปี', fn () => $this->service()->register($kids, $parent, [$this->athlete($kid + ['birth_date' => '2020-01-01'])]));

        // เปิดจากปุ่ม "สมัครประเภทนี้" (?category=) ก็ต้องไม่เติมข้อมูลผู้ปกครองลงช่องเด็ก
        Livewire::withQueryParams(['category' => $kids->id])->actingAs($parent)->test(Registration::class, ['slug' => $race->slug])
            ->assertSet('step', 2)
            ->assertSet('athletes.0.first_name', '')
            ->assertSet('athletes.0.emergency_phone', '0861112222');

        $page = Livewire::actingAs($parent)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $kids->id)
            ->assertSee('ผู้ปกครองสมัครให้เด็ก')
            ->assertSet('athletes.0.email', '')
            ->assertSet('athletes.0.emergency_name', 'แม่ น้องฟ้า')
            ->set('athletes.0.first_name', 'ฟ้า')->set('athletes.0.last_name', 'ใส')->set('athletes.0.gender', 'female')
            ->set('athletes.0.bd_day', 1)->set('athletes.0.bd_month', 3)->set('athletes.0.bd_year', 2558)
            ->set('athletes.0.shirt_size', 'S')
            ->call('toConfirm')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            // ผู้ปกครองเซ็นแทนเด็ก ชื่อและเบอร์ผู้ปกครองเติมจากบัญชี
            ->assertSet('consents.0.guardian_name', 'แม่ น้องฟ้า')
            ->assertSee('ยืนยันสิทธิ์เข้าร่วมฟรี')
            ->set('rulesRead', true)->set('acceptRules', true)
            ->call('submit')
            ->assertHasErrors(['consents.0.read', 'consents.0.guardian_relationship', 'consents.0.guardian_agree', 'consents.0.guardian_signature'])
            ->assertHasNoErrors(['consents.0.signature', 'consents.0.agree'])
            ->set('consents.0', $this->consentFor('ฟ้า ใส', RaceConsent::GUARDIAN, ['guardian_name' => 'แม่ น้องฟ้า']))
            ->call('submit')
            ->assertHasNoErrors();

        $entry = RaceEntry::firstOrFail();
        $consent = $entry->captain()->consents()->sole();
        $this->assertFalse($consent->athlete_signs);
        $this->assertNull($consent->signature);
        $this->assertSame('แม่ น้องฟ้า', $consent->guardian_name);
        $this->assertStringContainsString('ข้าพเจ้า แม่ น้องฟ้า', $consent->document);
        // เด็กสมัครฟรี ยืนยันทันทีไม่ต้องชำระ
        $this->assertSame('0.00', $entry->amount);
        $this->assertSame(RaceEntryStatus::Confirmed, $entry->status);
        $seat = $entry->captain();
        $this->assertNull($seat->user_id);
        $this->assertNull($seat->email);
        $this->assertNull($seat->claim_token, 'เด็กไม่ต้องมีลิงก์ยืนยัน');
        $this->assertSame($parent->id, $seat->accepted_by_user_id);
        $this->assertTrue($seat->acceptedByGuardian());
        $this->assertSame(0, app(RaceNotifier::class)->inviteAthletes($entry->fresh()));

        // คู่เด็กไม่จำกัดเพศ ฟรีเช่นกัน ยืนยันเมื่อผู้ปกครองเซ็นครบทั้งสองใบ
        $twins = [
            $this->athlete($kid + ['birth_date' => '2014-06-01']),
            $this->athlete(array_merge($kid, ['first_name' => 'ฝน', 'gender' => 'male', 'birth_date' => '2013-06-01'])),
        ];
        $unsigned = $this->service()->register($this->category($race, 'คู่ เด็ก'), $this->makeRacer(), $twins);
        $this->assertSame(RaceEntryStatus::PendingPayment, $unsigned->status, 'ยังไม่เซ็นยังไม่ยืนยันสิทธิ์');
        $this->assertTrue($unsigned->awaitingConsent());

        $pair = $this->service()->register($this->category($race, 'คู่ เด็ก'), $this->makeRacer(), array_map(fn ($a) => $a + ['email' => null], $twins), consents: [
            0 => $this->consentFor('ฟ้า ใส', RaceConsent::GUARDIAN),
            1 => $this->consentFor('ฝน ใส', RaceConsent::GUARDIAN),
        ]);
        $this->assertSame('0.00', $pair->amount);
        $this->assertSame(RaceEntryStatus::Confirmed, $pair->status);
        $this->assertTrue($pair->athletes->every->hasConfirmed());
        $this->assertSame(2, $pair->athletes->filter->hasValidConsent($pair)->count());
    }

    #[Test]
    public function a_race_without_shirts_does_not_ask_for_a_size(): void
    {
        $race = $this->makeRace(['gives_shirt' => false]);
        $user = $this->makeRacer();

        $this->get($race->url())->assertOk()->assertDontSee('เสื้อที่ระลึก');

        Livewire::actingAs($user)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $this->category($race, 'เดี่ยว หญิง')->id)
            ->assertDontSee('ไซซ์เสื้อ')
            ->set('athletes.0', array_merge($this->formFor(['gender' => 'female', 'shirt_size' => '']), ['email' => $user->email]))
            ->call('toConfirm')
            ->assertHasNoErrors()
            ->set('rulesRead', true)->set('acceptRules', true)
            ->set('consents.0', $this->consentFor('สมชาย ใจดี'))
            ->call('submit');

        $this->assertNull(RaceEntry::firstOrFail()->captain()->shirt_size);
    }

    /** งานครั้งที่ 1 ไม่แยกกลุ่มอายุแล้ว (รางวัลตามรุ่น) แต่หลังบ้านยังเปิดได้ เทสต์ส่วนนี้จึงเปิดเอง */
    protected function raceWithAgeGroups(): Race
    {
        $race = $this->makeRace(['age_groups' => RaceDefaults::ageGroups()]);
        $race->categories()->whereNull('max_age')->update(['age_grouped' => true]);

        return $race->fresh();
    }

    #[Test]
    public function entries_get_an_age_group_from_birth_dates_on_race_day_and_regroup_when_settings_change(): void
    {
        $race = $this->raceWithAgeGroups();
        $user = $this->makeRacer();

        // เกิด 10 พ.ค. 1995 ณ วันแข่ง 20 ก.พ. 2027 อายุ 31
        $single = $this->enter($this->category($race, 'เดี่ยว ชาย'), $user);
        $this->assertSame('30–34', $single->age_group);
        $this->assertSame('30–34 ปี', $single->ageGroupText());

        // คู่ใช้อายุของคนที่อายุน้อยกว่าเป็นค่าตั้งต้น: 31 กับ 45 → 30–34
        $pair = $this->enter($this->category($race, 'คู่ ผสม'), partner: ['gender' => 'female', 'birth_date' => '1981-03-01']);
        $this->assertSame('30–34', $pair->age_group);

        // ประเภทเด็กไม่แยกกลุ่มอายุ
        $kid = ['gender' => 'female', 'birth_date' => '2014-06-01', 'email' => null, 'phone' => null, 'emergency_phone' => '0861112222'];
        $kids = $this->service()->register($this->category($race, 'เดี่ยว เด็ก'), $this->makeRacer(), [$this->athlete($kid)]);
        $this->assertNull($kids->age_group);

        // เปลี่ยนกติกาอายุทีมและช่วงอายุ: ใบเดิมถูกจัดกลุ่มใหม่ทันที
        $race->update(['team_age_rule' => 'oldest']);
        $this->assertSame('45–49', $pair->fresh()->age_group);

        $race->update(['age_groups' => [['min' => 16, 'max' => 34], ['min' => 35, 'max' => null]]]);
        $this->assertSame('16–34', $single->fresh()->age_group);
        $this->assertSame('35+', $pair->fresh()->age_group);
        $this->assertSame('35 ปีขึ้นไป', $pair->fresh()->ageGroupText());

        // ปิดการแยกกลุ่มของประเภท: ใบในประเภทนั้นไม่มีกลุ่มอายุ
        $this->category($race, 'เดี่ยว ชาย')->update(['age_grouped' => false]);
        $this->assertNull($single->fresh()->age_group);

        // ผู้แข่งแก้วันเกิด: จัดกลุ่มใหม่
        $this->category($race, 'เดี่ยว ชาย')->update(['age_grouped' => true]);
        $this->service()->updateAthlete($single->fresh()->captain(), $this->athlete(['email' => $user->email, 'birth_date' => '1970-01-01']), $user);
        $this->assertSame('35+', $single->fresh()->age_group);

        // หลังบ้านตรวจช่วงอายุที่ทับกัน
        $this->assertNull(Race::ageGroupProblem(RaceDefaults::ageGroups()));
        $this->assertStringContainsString('ทับกัน', Race::ageGroupProblem([['min' => 16, 'max' => 30], ['min' => 30, 'max' => 39]]));
        $this->assertStringContainsString('ทับกัน', Race::ageGroupProblem([['min' => 16, 'max' => null], ['min' => 30, 'max' => 39]]));
        $this->assertStringContainsString('ไม่น้อยกว่า', Race::ageGroupProblem([['min' => 40, 'max' => 30]]));
    }

    #[Test]
    public function the_wizard_summary_and_the_promo_page_show_the_age_groups(): void
    {
        $race = $this->raceWithAgeGroups();
        $user = $this->makeRacer();

        $this->get($race->url())->assertOk()
            ->assertSee('จัดอันดับแยกตามกลุ่มอายุ')
            ->assertSee('ยกเว้น เดี่ยว เด็ก, คู่ เด็ก')
            ->assertSee('15–24 ปี')
            ->assertSee('55–59 ปี')
            ->assertSee('60 ปีขึ้นไป')
            ->assertDontSee('ไม่ต้องเลือกเอง ·');

        Livewire::actingAs($user)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $this->category($race, 'เดี่ยว ชาย')->id)
            ->set('athletes.0', array_merge($this->formFor(['bd_year' => 2520]), ['email' => $user->email]))
            ->call('toConfirm')
            ->assertSet('step', 3)
            ->assertSee('กลุ่มอายุ (จัดอันดับ)')
            ->assertSee('45–49 ปี');
    }

    #[Test]
    public function the_promo_page_uses_the_bundled_photos_until_the_team_uploads_its_own(): void
    {
        $race = $this->makeRace();

        $this->get($race->url())->assertOk()
            ->assertSee('images/race/scenes/burpee-1448.webp')
            ->assertSee('images/race/scenes/farmers-820.webp')
            ->assertSee('images/race/scenes/lunge-1448.webp')
            ->assertSee('images/race/scenes/og.jpg')
            ->assertDontSee('ภาพประกอบ');

        foreach (RaceDefaults::SCENES as $key => $meta) {
            $this->assertFileExists(public_path("images/race/scenes/{$key}-1448.webp"));
            $this->assertFileExists(public_path("images/race/scenes/{$key}-820.webp"));
        }

        $race->update(['hero_image' => 'races/hero.jpg', 'gallery' => ['races/g1.jpg']]);
        $this->assertCount(1, $race->heroSlides());
        $this->assertSame('/media/races/g1.jpg', $race->featurePhoto(0, 'farmers')['src']);
        $this->assertStringContainsString('lunge-1448.webp', $race->featurePhoto(1, 'lunge')['src']);
        $this->assertFalse($race->usesIllustrations());
    }

    #[Test]
    public function after_paying_each_racer_name_changes_once_and_a_new_person_gets_their_own_link(): void
    {
        Notification::fake();
        $race = $this->makeRace();
        $user = $this->makeRacer();
        $entry = $this->enter($this->category($race, 'คู่ ผสม'), $user, ['gender' => 'female', 'email' => 'mate@example.test']);
        $mate = $entry->athletes->firstWhere('position', 2);
        $mateData = fn (array $o = []) => $this->athlete(array_merge(['gender' => 'female', 'email' => 'mate@example.test'], $o));

        // ก่อนชำระแก้ชื่อได้ไม่นับ
        $this->service()->updateAthlete($mate, $mateData(['first_name' => 'สมศรี']), $user);
        $this->assertSame(0, $mate->fresh()->name_changes);

        app(RacePaymentService::class)->recordSuccess($entry, Payment::PROVIDER_MANUAL, '780', null, $this->makeAdmin($this->makeGym()));

        // หลังชำระ: เปลี่ยนชื่อได้ 1 ครั้ง แก้ข้อมูลอื่นได้ตามปกติ
        $this->service()->updateAthlete($mate->fresh(), $mateData(['first_name' => 'สมใจ']), $user);
        $this->assertSame(1, $mate->fresh()->name_changes);
        $this->service()->updateAthlete($mate->fresh(), $mateData(['first_name' => 'สมใจ', 'phone' => '0861234567']), $user);
        $this->assertSame('0861234567', $mate->fresh()->phone);
        $this->assertRaceError('ครบ 1 ครั้ง', fn () => $this->service()->updateAthlete($mate->fresh(), $mateData(['first_name' => 'สมปอง']), $user));

        // ผู้แข่งที่ผูกบัญชีแล้วให้คนอื่นแข่งแทน: ปลดบัญชีเดิม คนใหม่ได้ลิงก์ยืนยันของตัวเอง รูปเดิมถูกเอาออก
        $captain = $entry->captain();
        $captain->update(['photo' => 'race-athletes/old.jpg']);
        $this->service()->updateAthlete($captain->fresh(), $this->athlete(['first_name' => 'ต้น', 'last_name' => 'แทนที่', 'email' => 'new@example.test']), $user);
        $captain->refresh();
        $this->assertNull($captain->user_id);
        $this->assertNull($captain->accepted_at);
        $this->assertNotNull($captain->claimUrl());
        $this->assertNull($captain->photo);
        $this->assertSame(1, $captain->name_changes);
        Notification::assertSentOnDemand(RaceNotice::class, fn ($n, $channels, $notifiable) => ($notifiable->routes['mail'] ?? null) === 'new@example.test');

        // งานที่ตั้งเป็น 0 เปลี่ยนชื่อไม่ได้เลย
        $race->update(['name_change_limit' => 0]);
        $this->assertRaceError('เปลี่ยนชื่อผู้แข่งไม่ได้', fn () => $this->service()->updateAthlete($captain->fresh(), $this->athlete(['first_name' => 'ใหม่', 'email' => 'new@example.test']), $user));
    }

    #[Test]
    public function the_whole_race_shares_one_number_of_places_and_a_team_counts_as_one(): void
    {
        $race = $this->makeRace(['capacity' => 2]);
        $this->enter($this->category($race, 'คู่ ผสม'), partner: ['gender' => 'female']);
        $this->enter($this->category($race, 'เดี่ยว หญิง'));

        $this->assertSame(0, $race->fresh()->remaining());
        $this->assertTrue($this->category($race, 'เดี่ยว ชาย')->isFull());
        $this->assertRaceError('รับสมัครครบ 2 ที่แล้ว', fn () => $this->enter($this->category($race, 'เดี่ยว ชาย')));
        // หน้าเว็บไม่บอกจำนวนรับ บอกแค่ว่าเต็มแล้ว
        $this->get($race->url())->assertSee('เต็มแล้ว')->assertDontSee('รับรวม 2');

        // ปิดรับสมัครทันทีจากหลังบ้าน
        $open = $this->makeRace(['slug' => 'race-paused', 'edition' => 2]);
        $open->update(['registration_paused' => true]);
        $this->assertFalse($open->fresh()->isOpen());
        $this->assertRaceError('ปิดรับสมัครแล้ว', fn () => $this->enter($this->category($open, 'เดี่ยว ชาย')));
    }

    #[Test]
    public function racers_can_add_a_profile_photo_for_the_race_day_screen(): void
    {
        Storage::fake('public');
        $race = $this->makeRace();
        $user = $this->makeRacer();

        Livewire::actingAs($user)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $this->category($race, 'เดี่ยว ชาย')->id)
            ->assertSee('รูปนี้จะขึ้นบนจอในสนามวันแข่ง')
            ->set('athletes.0', array_merge($this->formFor(), ['email' => $user->email]))
            ->set('photos.0', UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))
            ->assertHasErrors(['photos.0'])
            ->set('photos.0', UploadedFile::fake()->image('me.jpg', 600, 900))
            ->assertHasNoErrors()
            ->call('toConfirm')
            ->assertSet('step', 3)
            ->set('rulesRead', true)->set('acceptRules', true)
            ->set('consents.0', $this->consentFor('สมชาย ใจดี'))
            ->call('submit');

        $athlete = RaceEntry::firstOrFail()->captain();
        $path = $athlete->photo;
        $this->assertNotNull($path);
        Storage::disk('public')->assertExists($path);
        $this->assertSame([720, 720], array_slice(getimagesizefromstring(Storage::disk('public')->get($path)), 0, 2), 'ตัดเป็นสี่เหลี่ยมจัตุรัส');

        // เอารูปออกจากหน้าใบสมัคร ไฟล์เดิมถูกลบ
        Livewire::actingAs($user)->test(EntryPage::class, ['reference' => $athlete->entry->reference])
            ->call('edit', $athlete->id)
            ->call('removePhoto')
            ->call('saveAthlete')
            ->assertHasNoErrors();

        $this->assertNull($athlete->fresh()->photo);
        Storage::disk('public')->assertMissing($path);
    }

    #[Test]
    public function every_registration_step_emails_the_people_involved_with_a_copy_to_the_admin_inbox(): void
    {
        Notification::fake();
        config(['gym.notifications.admin_email' => 'admin@example.test']);
        $race = $this->makeRace();
        $sentTo = fn (User $u, string $title) => Notification::assertSentTo($u, RaceNotice::class, fn (RaceNotice $n) => $n->title === $title);
        $adminGot = fn (string $title) => Notification::assertSentOnDemand(RaceNotice::class,
            fn (RaceNotice $n, $c, $notifiable) => $notifiable->routes['mail'] === 'admin@example.test' && $n->adminCopy && $n->title === $title);

        // 1. สร้างบัญชี
        Livewire::test(RacerSignup::class)
            ->set('first_name', 'วิ่ง')->set('last_name', 'เร็ว')->set('email', 'runner@example.test')
            ->set('phone', '0811111111')->set('password', 'secret-pass-1')->set('password_confirmation', 'secret-pass-1')
            ->set('accept', true)->call('register');
        $user = User::where('email', 'runner@example.test')->firstOrFail();
        $sentTo($user, 'สร้างบัญชีเรียบร้อย');
        $adminGot('สร้างบัญชีเรียบร้อย');

        // 2. ส่งใบสมัครคู่ คู่ยังไม่เซ็น: บอกว่ารอใครเซ็น ภายในเมื่อไร และขั้นตอนอยู่ที่ "เซ็นแบบยินยอม" ยังไม่ให้ชำระ
        $entry = $this->enter($this->category($race, 'คู่ ผสม'), $user, ['gender' => 'female', 'email' => 'mate@example.test'], sign: false);
        $seat = $entry->partner();
        Notification::assertSentTo($user, RaceNotice::class, fn (RaceNotice $n) => $n->title === 'ได้รับใบสมัครแล้ว รอ สมหญิง ใจดี เซ็นแบบยินยอม'
            && $n->actionLabel === 'ดูสถานะการเซ็น'
            && isset($n->details['รอเซ็นภายใน'])
            && $n->progress[1]['label'] === 'เซ็นแบบยินยอม' && $n->progress[1]['state'] === 'now');
        $adminGot('ได้รับใบสมัครแล้ว รอ สมหญิง ใจดี เซ็นแบบยินยอม');
        Notification::assertNotSentTo($user, RaceNotice::class, fn (RaceNotice $n) => $n->title === 'ได้รับใบสมัครแล้ว รอชำระเงิน');

        // ลิงก์ให้คู่เซ็นส่งทันทีตอนสมัคร สำเนาผู้ดูแลชี้ไปหลังบ้าน ไม่มีลิงก์ส่วนตัวของคู่
        Notification::assertSentOnDemand(RaceNotice::class, fn (RaceNotice $n, $c, $notifiable) => $notifiable->routes['mail'] === 'mate@example.test'
            && ! $n->adminCopy && $n->url === $seat->claimUrl() && str_starts_with($n->title, 'เซ็นแบบยินยอมเพื่อลงแข่ง'));
        Notification::assertSentOnDemand(RaceNotice::class, function (RaceNotice $n, $c, $notifiable) use ($seat) {
            if ($notifiable->routes['mail'] !== 'admin@example.test' || ! str_starts_with($n->title, 'เซ็นแบบยินยอมเพื่อลงแข่ง')) {
                return false;
            }
            $html = (string) $n->toMail($notifiable)->render();

            return str_contains($html, '/admin/race-entries/') && ! str_contains($html, $seat->claim_token) && str_contains($html, 'mate@example.test');
        });

        // อีเมลแสดงผลได้ครบ: แถบขั้นตอน ตารางสรุป และขั้นตอนถัดไป
        $html = (string) (new RaceNotice('t', 'b', $entry->url(), $entry->reference))
            ->progress([['label' => 'ส่งใบสมัคร', 'state' => 'done']])->details(['เลขที่ใบสมัคร' => $entry->reference])->next(['ทำต่อ'])
            ->toMail($user)->render();
        $this->assertStringContainsString('race-progress', $html);
        $this->assertStringContainsString($entry->reference, $html);
        $this->assertStringContainsString('ขั้นตอนถัดไป', $html);

        // 3. คู่เซ็นเอง: ถึงคู่ และถึงผู้สมัครว่าชำระได้แล้ว พร้อมปุ่มชำระ
        $mate = $this->makeRacer(['email' => 'mate@example.test']);
        $this->service()->claim($seat, $mate, $this->athlete(['gender' => 'female', 'email' => 'mate@example.test', 'first_name' => 'สมหญิง']), $this->consentFor('สมหญิง ใจดี'));
        $sentTo($mate, 'เซ็นแบบยินยอมเรียบร้อย');
        Notification::assertSentTo($user, RaceNotice::class, fn (RaceNotice $n) => $n->title === 'สมหญิง ใจดี เซ็นแล้ว ชำระเงินได้เลย'
            && $n->actionLabel === 'ชำระเงิน ฿780.00');
        $adminGot('สมหญิง ใจดี เซ็นแล้ว ชำระเงินได้เลย');
        Notification::assertNotSentTo($user, RaceNotice::class, fn (RaceNotice $n) => $n->title === 'ชำระเงินสำเร็จ ยืนยันการสมัครแล้ว');

        // 4. ชำระแล้ว: ยืนยันถึงผู้สมัครและคู่ ไม่ส่งลิงก์ซ้ำเพราะคู่เซ็นแล้ว
        Notification::fake();
        app(RacePaymentService::class)->recordSuccess($entry->fresh(), Payment::PROVIDER_MANUAL, '780', null, $this->makeAdmin($this->makeGym()));
        $sentTo($user, 'ชำระเงินสำเร็จ ยืนยันการสมัครแล้ว');
        $sentTo($mate, 'ชำระเงินสำเร็จ ยืนยันการสมัครแล้ว');
        $adminGot('ชำระเงินสำเร็จ ยืนยันการสมัครแล้ว');
        Notification::assertNotSentTo($user, RaceNotice::class, fn (RaceNotice $n) => str_starts_with($n->title, 'เซ็นแบบยินยอมเพื่อลงแข่ง'));

        // 5. เปลี่ยนชื่อหลังชำระ: ถึงผู้สมัครและผู้แข่ง สำเนาผู้ดูแล
        $this->service()->updateAthlete($seat->fresh(), $this->athlete(['gender' => 'female', 'email' => 'mate@example.test', 'first_name' => 'สมใจ']), $mate);
        $sentTo($user, 'เปลี่ยนชื่อผู้แข่งแล้ว');
        $sentTo($mate, 'เปลี่ยนชื่อผู้แข่งแล้ว');
        $adminGot('เปลี่ยนชื่อผู้แข่งแล้ว');

        // 6. หมดเวลาชำระ
        $late = $this->enter($this->category($race, 'เดี่ยว หญิง'));
        $this->travel(2)->hours();
        $this->service()->expireDue();
        $sentTo($late->user, 'ใบสมัครหมดเวลาชำระ');
        $adminGot('ใบสมัครหมดเวลาชำระ');
    }

    /** ข้อมูลฟอร์มผู้แข่งหนึ่งคนแบบที่หน้าเว็บส่งมา (วันเกิดแยกช่อง ปี พ.ศ.) */
    protected function formFor(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'สมชาย', 'last_name' => 'ใจดี', 'nickname' => '', 'gender' => 'male',
            'bd_day' => 10, 'bd_month' => 5, 'bd_year' => 2538, 'email' => 'racer'.uniqid().'@example.test', 'phone' => '0812345678',
            'shirt_size' => 'M', 'run_5k_minutes' => 28, 'emergency_name' => 'แม่', 'emergency_phone' => '0898765432', 'medical_note' => '',
        ], $overrides);
    }

    #[Test]
    public function athletes_edit_their_own_details_until_the_edit_deadline(): void
    {
        $race = $this->makeRace(['edit_deadline_at' => '2027-02-10 23:59']);
        $entry = $this->enter($this->category($race, 'เดี่ยว ชาย'));
        $captain = $entry->captain();

        Livewire::actingAs($entry->user)->test(EntryPage::class, ['reference' => $entry->reference])
            ->call('edit', $captain->id)
            ->set('form.shirt_size', 'XL')
            ->call('saveAthlete')
            ->assertHasNoErrors()
            ->assertSet('editing', null);

        $this->assertSame('XL', $captain->fresh()->shirt_size);

        $this->travelTo(CarbonImmutable::parse('2027-02-11 08:00'));
        $this->assertRaceError('เลยวันปิดแก้ไข', fn () => $this->service()->updateAthlete($captain->fresh(), $this->athlete(['email' => $entry->user->email]), $entry->user));
    }

    #[Test]
    public function registration_is_refused_outside_the_registration_window(): void
    {
        $race = $this->makeRace(['registration_opens_at' => now()->addWeek()]);

        $this->assertSame('soon', $race->registrationState());
        $this->assertRaceError('ยังไม่เปิด', fn () => $this->enter($this->category($race, 'เดี่ยว ชาย')));
        Livewire::actingAs($this->makeRacer())->test(Registration::class, ['slug' => $race->slug])->assertSee('ยังสมัครงานนี้ไม่ได้');
    }

    protected function assertRaceError(string $contains, \Closure $action): void
    {
        try {
            $action();
        } catch (RaceException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());

            return;
        }

        $this->fail('คาดว่าจะได้ RaceException ที่มีข้อความ: '.$contains);
    }
}
