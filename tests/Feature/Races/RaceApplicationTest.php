<?php

namespace Tests\Feature\Races;

use App\Enums\PaymentStatus;
use App\Enums\RaceApplicationKind;
use App\Enums\RaceApplicationStatus;
use App\Exceptions\RaceException;
use App\Filament\Resources\RaceApplications\Pages\ListRaceApplications;
use App\Filament\Resources\RaceApplications\Pages\ViewRaceApplication;
use App\Filament\Resources\Races\Pages\EditRace;
use App\Livewire\Race\ApplicationForm;
use App\Livewire\Race\ApplicationPage;
use App\Livewire\Race\MyEntries;
use App\Livewire\Race\RacerSignup;
use App\Models\Payment;
use App\Models\Race;
use App\Models\RaceApplication;
use App\Notifications\RaceNotice;
use App\Services\Races\RaceApplicationPaymentService;
use App\Services\Races\RaceApplicationService;
use App\Services\Races\RacePaymentService;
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

/** รับสมัครช่างภาพและร้านค้าในงาน: ส่งใบสมัคร พิจารณา ชำระ บัตร และหลังบ้าน */
class RaceApplicationTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00'));
        Notification::fake();
        Storage::fake('public');
    }

    /** งานที่เปิดรับทั้งช่างภาพและร้านค้า */
    protected function openRace(array $vendor = [], array $photographer = []): Race
    {
        return $this->makeRace([
            'photographer_settings' => array_merge(RaceDefaults::photographerSettings(), $photographer, ['open' => true]),
            'vendor_settings' => array_merge(RaceDefaults::vendorSettings(), $vendor, ['open' => true]),
        ]);
    }

    protected function vendorForm(array $overrides = []): array
    {
        return array_merge([
            'business_name' => 'กาแฟริมสนาม', 'category' => 'เครื่องดื่ม', 'products' => 'กาแฟสด ชาไทย',
            'package_key' => 'power', 'units' => 1, 'staff_count' => 2, 'line_id' => 'coffee1',
        ], $overrides);
    }

    protected function photographerForm(array $overrides = []): array
    {
        return array_merge([
            'business_name' => 'วิ่งไปถ่ายไป', 'role' => 'photo', 'portfolio_url' => 'facebook.com/run.photo', 'sale_mode' => 'free',
        ], $overrides);
    }

    protected function apply(Race $race, string $kind, array $form, $user = null, ?UploadedFile $photo = null)
    {
        $user ??= $this->makeRacer();
        $page = Livewire::actingAs($user)->test(ApplicationForm::class, ['slug' => $race->slug, 'kind' => $kind]);

        foreach ($form as $key => $value) {
            $page->set('form.'.$key, $value);
        }

        if ($photo) {
            $page->set('photo', $photo);
        }

        return $page->set('acceptTerms', true)->call('submit');
    }

    #[Test]
    public function intake_is_closed_until_the_organiser_opens_it_and_then_the_race_page_links_to_it(): void
    {
        $race = $this->makeRace();

        $this->get('/race/'.$race->slug.'/vendors')->assertOk()->assertSee('ปิดรับสมัครร้านค้าแล้ว');
        $this->get('/race/'.$race->slug)->assertOk()->assertDontSee('ร่วมงานกับเรา');

        $race->update(['vendor_settings' => array_merge($race->vendor_settings, ['open' => true])]);

        $this->get('/race/'.$race->slug)->assertOk()->assertSee('ร่วมงานกับเรา')->assertSee('ออกร้านในงาน')->assertDontSee('ช่างภาพในงาน');

        // ผู้ที่ยังไม่มีบัญชีอ่านได้ทุกอย่าง แต่ต้องสร้างบัญชีก่อนกรอก แล้วกลับมาหน้านี้
        $this->get('/race/'.$race->slug.'/vendors')->assertOk()
            ->assertSee('สร้างบัญชีแล้วสมัคร')->assertDontSee('สิ่งที่ช่างภาพได้รับ');
        $this->assertStringEndsWith('/race/'.$race->slug.'/vendors', session('url.intended'));

        // หน้าสร้างบัญชีและหน้าเข้าสู่ระบบพูดถึงใบสมัครที่กำลังจะกรอก ไม่ใช่การสมัครแข่ง
        Livewire::test(RacerSignup::class)
            ->assertSee('สร้างบัญชีเพื่อสมัครร้านค้า')
            ->assertSee('สร้างบัญชีและไปกรอกใบสมัครร้านค้า')
            ->assertDontSee('สร้างบัญชีและไปสมัครแข่ง');
        $this->get('/login')->assertOk()->assertSee('แล้วสมัครร้านค้า')->assertSee('สร้างบัญชีเพื่อสมัครร้านค้า')->assertDontSee('สร้างบัญชีนักกีฬา');
    }

    #[Test]
    public function booth_prices_stay_off_the_website_until_the_organiser_shows_them(): void
    {
        $race = $this->openRace();
        $owner = $this->makeRacer();

        $this->get('/race/'.$race->slug)->assertOk()->assertSee('แจ้งพร้อมผลพิจารณา')->assertDontSee('เริ่ม ฿500');
        Livewire::actingAs($owner)->test(ApplicationForm::class, ['slug' => $race->slug, 'kind' => 'vendors'])
            ->assertSee('บูธพร้อมไฟฟ้า')->assertSee('แจ้งพร้อมผลพิจารณา')
            ->assertDontSee('฿500')->assertDontSee('฿800')->assertDontSee('฿1,600');

        // ยอดยังคำนวณจากราคาหลังบ้าน ทีมงานเห็นและแก้ได้ตอนอนุมัติ แต่ผู้สมัครยังไม่เห็น
        $this->apply($race, 'vendors', $this->vendorForm(['units' => 2]), $owner)->assertHasNoErrors();
        $app = RaceApplication::sole();
        $this->assertSame('1600.00', $app->amount);
        $this->assertFalse($app->showsAmount());
        Livewire::actingAs($owner)->test(ApplicationPage::class, ['reference' => $app->reference])
            ->assertSee('ทีมงานแจ้งค่าบูธ')->assertDontSee('฿1,600');
        Notification::assertSentTo($owner, RaceNotice::class, fn (RaceNotice $n) => str_contains($n->title, 'ได้รับใบสมัคร') && ! str_contains(json_encode([$n->body, $n->details, $n->next], JSON_UNESCAPED_UNICODE), '1,600'));

        // อนุมัติแล้วเห็นยอดที่ต้องชำระ
        $app = app(RaceApplicationService::class)->approve($app, $this->makeAdmin($this->makeGym()), ['amount' => 1200]);
        Livewire::actingAs($owner)->test(ApplicationPage::class, ['reference' => $app->reference])->assertSee('฿1,200.00');

        // เปิดแสดงราคาในหลังบ้าน หน้าเว็บกลับมาแสดงราคา
        $race->update(['vendor_settings' => array_merge($race->vendor_settings, ['show_prices' => true])]);
        $this->get('/race/'.$race->slug)->assertSee('เริ่ม ฿500');
        Livewire::actingAs($this->makeRacer())->test(ApplicationForm::class, ['slug' => $race->slug, 'kind' => 'vendors'])
            ->assertSee('฿800');
    }

    #[Test]
    public function a_vendor_applies_is_approved_pays_and_gets_a_pass(): void
    {
        $race = $this->openRace();
        $owner = $this->makeRacer(['first_name' => 'ต้อม']);

        $this->apply($race, 'vendors', $this->vendorForm(['units' => 2]), $owner)
            ->assertHasNoErrors()
            ->assertRedirect();

        $app = RaceApplication::sole();
        $this->assertStringStartsWith('VD1-', $app->reference);
        $this->assertSame(RaceApplicationStatus::Submitted, $app->status);
        $this->assertSame('บูธพร้อมไฟฟ้า', $app->package_name);
        $this->assertSame('1600.00', $app->amount, 'บูธละ 800 × 2');
        $this->assertSame('ต้อม', $app->first_name, 'เติมชื่อจากบัญชี');
        $this->assertSame('เครื่องดื่ม', $app->detail('category'));
        Notification::assertSentTo($owner, RaceNotice::class, fn (RaceNotice $n) => str_contains($n->title, 'ได้รับใบสมัครร้านค้าแล้ว'));

        // สมัครซ้ำไม่ได้ หน้าเดิมพาไปใบที่มีอยู่
        Livewire::actingAs($owner)->test(ApplicationForm::class, ['slug' => $race->slug, 'kind' => 'vendors'])
            ->assertSee('คุณสมัครร้านค้างานนี้แล้ว')->assertSee($app->reference);

        $admin = $this->makeAdmin($this->makeGym());
        $app = app(RaceApplicationService::class)->approve($app, $admin, ['slot_label' => 'B12', 'message' => 'อยู่ใกล้เส้นชัย']);
        $this->assertSame(RaceApplicationStatus::Approved, $app->status);
        $this->assertTrue($app->pay_by->isFuture());
        Notification::assertSentTo($owner, RaceNotice::class, fn (RaceNotice $n) => str_contains($n->title, 'ชำระค่าบูธ'));

        Livewire::actingAs($owner)->test(ApplicationPage::class, ['reference' => $app->reference])
            ->assertSee('ชำระค่าบูธเพื่อยืนยัน')->assertSee('฿1,600.00')->assertSee('อยู่ใกล้เส้นชัย');

        app(RaceApplicationPaymentService::class)->recordSuccess($app, Payment::PROVIDER_MANUAL, '1600', null, $admin, 'สลิป');

        $app->refresh();
        $this->assertSame(RaceApplicationStatus::Confirmed, $app->status);
        Notification::assertSentTo($owner, RaceNotice::class, fn (RaceNotice $n) => str_contains($n->title, 'ชำระเงินสำเร็จ'));

        Livewire::actingAs($owner)->test(ApplicationPage::class, ['reference' => $app->reference])
            ->assertSee('บัตรร้านค้า')->assertSee('B12')->assertSee('<svg', false)->assertDontSee('ยกเลิกใบสมัคร');

        // คนอื่นเปิดหน้าใบสมัครนี้ไม่ได้
        $this->actingAs($this->makeRacer())->get('/race/applications/'.$app->reference)->assertNotFound();

        Livewire::actingAs($owner)->test(MyEntries::class)->assertSee('กาแฟริมสนาม')->assertSee('ยืนยันแล้ว');
    }

    #[Test]
    public function a_free_photographer_is_confirmed_straight_away_on_approval(): void
    {
        $race = $this->openRace();
        $photographer = $this->makeRacer();

        // ช่างภาพต้องมีรูปหน้าตรงและลิงก์ผลงาน
        $this->apply($race, 'photographers', $this->photographerForm(['portfolio_url' => '']), $photographer)
            ->assertHasErrors(['form.portfolio_url', 'photo']);

        $this->apply($race, 'photographers', $this->photographerForm(['sale_mode' => 'sell', 'drone' => true]), $photographer, UploadedFile::fake()->image('me.jpg', 400, 400))
            ->assertHasErrors(['form.sale_platform', 'form.drone_reg']);

        $this->apply($race, 'photographers', $this->photographerForm(), $photographer, UploadedFile::fake()->image('me.jpg', 400, 400))
            ->assertHasNoErrors();

        $app = RaceApplication::sole();
        $this->assertStringStartsWith('PH1-', $app->reference);
        $this->assertSame('https://facebook.com/run.photo', $app->detail('portfolio_url'), 'เติม https:// ให้');
        $this->assertTrue($app->isFree());
        Storage::disk('public')->assertExists($app->photo);

        app(RaceApplicationService::class)->approve($app, $this->makeAdmin($this->makeGym()), ['slot_label' => 'P07']);

        $app->refresh();
        $this->assertSame(RaceApplicationStatus::Confirmed, $app->status);
        $this->assertNull($app->pay_by);
        Notification::assertSentTo($photographer, RaceNotice::class, fn (RaceNotice $n) => str_contains($n->title, 'ผ่านการพิจารณา ยืนยันแล้ว'));

        Livewire::actingAs($photographer)->test(ApplicationPage::class, ['reference' => $app->reference])
            ->assertSee('บัตรช่างภาพ')->assertSee('P07')->assertDontSee('ชำระค่าลงทะเบียนช่างภาพเพื่อยืนยัน');
    }

    #[Test]
    public function booth_limits_are_enforced_when_applying_and_when_approving(): void
    {
        $settings = RaceDefaults::vendorSettings();
        $settings['packages'][1]['capacity'] = 2;
        $race = $this->openRace($settings);
        $admin = $this->makeAdmin($this->makeGym());

        $this->apply($race, 'vendors', $this->vendorForm(['units' => 3]))->assertHasErrors(['form.units']);

        $this->apply($race, 'vendors', $this->vendorForm(['units' => 2]))->assertHasNoErrors();
        $this->apply($race, 'vendors', $this->vendorForm(['business_name' => 'น้ำปั่น']))->assertHasNoErrors();
        [$first, $second] = RaceApplication::orderBy('id')->get()->all();

        app(RaceApplicationService::class)->approve($first, $admin);
        $this->assertSame(0, $race->fresh()->packageRemaining('power'));

        try {
            app(RaceApplicationService::class)->approve($second, $admin);
            $this->fail('บูธเต็มแล้วต้องอนุมัติไม่ได้');
        } catch (RaceException $e) {
            $this->assertStringContainsString('เหลือ 0 บูธ', $e->getMessage());
        }

        // ย้ายไปแบบอื่นได้ตอนอนุมัติ ยอดคิดใหม่ตามแบบนั้น
        $moved = app(RaceApplicationService::class)->approve($second, $admin, ['package_key' => 'standard']);
        $this->assertSame('บูธมาตรฐาน', $moved->package_name);
        $this->assertSame('500.00', $moved->amount);

        // แบบที่เต็มเลือกไม่ได้บนหน้าสมัคร
        Livewire::actingAs($this->makeRacer())->test(ApplicationForm::class, ['slug' => $race->slug, 'kind' => 'vendors'])
            ->assertSee('เต็มแล้ว')->assertSet('form.package_key', 'standard');
    }

    #[Test]
    public function applicants_withdraw_before_paying_and_unpaid_approvals_expire(): void
    {
        $race = $this->openRace();
        $admin = $this->makeAdmin($this->makeGym());
        $owner = $this->makeRacer();

        $this->apply($race, 'vendors', $this->vendorForm(), $owner)->assertHasNoErrors();
        $app = RaceApplication::sole();

        Livewire::actingAs($owner)->test(ApplicationPage::class, ['reference' => $app->reference])
            ->call('withdraw')
            ->assertSee('คุณยกเลิกใบสมัครนี้แล้ว');
        $this->assertSame(RaceApplicationStatus::Withdrawn, $app->fresh()->status);

        // ถอนแล้วสมัครใหม่ได้ อนุมัติแล้วไม่ชำระ เลยกำหนดก็ปิด
        $this->apply($race, 'vendors', $this->vendorForm(), $owner)->assertHasNoErrors();
        $second = RaceApplication::latest('id')->first();
        app(RaceApplicationService::class)->approve($second, $admin, ['pay_days' => 2]);

        $this->travel(3)->days();
        $this->artisan('races:expire-holds')->assertSuccessful();

        $this->assertSame(RaceApplicationStatus::Expired, $second->fresh()->status);
        Notification::assertSentTo($owner, RaceNotice::class, fn (RaceNotice $n) => str_contains($n->title, 'เลยกำหนดชำระ'));
    }

    #[Test]
    public function omise_results_for_booth_fees_reach_the_application_not_the_race_entries(): void
    {
        $race = $this->openRace();
        $owner = $this->makeRacer();
        $this->apply($race, 'vendors', $this->vendorForm(), $owner)->assertHasNoErrors();
        $app = app(RaceApplicationService::class)->approve(RaceApplication::sole(), $this->makeAdmin($this->makeGym()));

        $payment = $app->payments()->create([
            'user_id' => $owner->id, 'provider' => Payment::PROVIDER_OMISE, 'method' => Payment::METHOD_PROMPTPAY,
            'provider_charge_id' => 'chrg_test_booth', 'amount' => $app->amount, 'status' => PaymentStatus::Pending,
        ]);
        $charge = ['id' => 'chrg_test_booth', 'status' => 'successful', 'paid' => true, 'amount' => 80000, 'currency' => 'thb',
            'metadata' => ['race_application' => $app->reference], 'source' => ['type' => 'promptpay']];

        $this->assertTrue(RaceApplicationPaymentService::owns('chrg_test_booth', $charge));
        $this->assertFalse(RacePaymentService::owns('chrg_test_booth', $charge));

        app(RaceApplicationPaymentService::class)->syncCharge('chrg_test_booth', $charge);

        $this->assertSame(PaymentStatus::Succeeded, $payment->fresh()->status);
        $this->assertSame(RaceApplicationStatus::Confirmed, $app->fresh()->status);
    }

    #[Test]
    public function staff_review_from_the_admin_and_export_the_list(): void
    {
        $race = $this->openRace();
        $this->apply($race, 'photographers', $this->photographerForm(), null, UploadedFile::fake()->image('me.jpg', 400, 400))->assertHasNoErrors();
        $this->apply($race, 'vendors', $this->vendorForm())->assertHasNoErrors();
        [$photo, $vendor] = RaceApplication::orderBy('id')->get()->all();

        $admin = $this->makeAdmin($this->makeGym());
        $this->actingAs($admin);

        $this->get('/admin/race-applications')->assertOk()->assertSee('กาแฟริมสนาม')->assertSee($photo->reference);
        $this->get('/admin/race-applications/'.$vendor->id)->assertOk()->assertSee('กาแฟสด ชาไทย');

        Livewire::test(ViewRaceApplication::class, ['record' => $vendor->id])
            ->callAction('approve', ['package_key' => 'power', 'units' => 1, 'amount' => 0, 'pay_days' => 3, 'slot_label' => 'A1', 'message' => 'ร้านผู้สนับสนุน'])
            ->assertHasNoActionErrors()
            ->assertNotified('ยืนยันแล้ว');
        $this->assertSame(RaceApplicationStatus::Confirmed, $vendor->fresh()->status, 'ยอด 0 ยืนยันทันที');
        $this->assertSame('A1', $vendor->fresh()->slot_label);

        Livewire::test(ViewRaceApplication::class, ['record' => $photo->id])
            ->callAction('reject', ['message' => 'ครั้งนี้ช่างภาพครบแล้ว'])
            ->assertNotified('แจ้งผลไม่ผ่านแล้ว');
        $this->assertSame(RaceApplicationStatus::Rejected, $photo->fresh()->status);
        Notification::assertSentTo($photo->user, RaceNotice::class, fn (RaceNotice $n) => str_contains($n->title, 'ผลการพิจารณา'));

        Livewire::test(ViewRaceApplication::class, ['record' => $vendor->id])->callAction('checkIn');
        $this->assertNotNull($vendor->fresh()->checked_in_at);

        $page = Livewire::test(ListRaceApplications::class, ['activeTab' => 'all'])->callAction('export');
        $csv = base64_decode(data_get($page->effects, 'download.content'));
        $this->assertStringContainsString('กาแฟริมสนาม', $csv);
        $this->assertStringContainsString('ร้านผู้สนับสนุน', $csv);
    }

    #[Test]
    public function editing_the_terms_in_the_race_settings_makes_a_new_version(): void
    {
        $race = $this->openRace();
        $this->actingAs($this->makeAdmin($this->makeGym()));

        $this->get('/admin/races/'.$race->id.'/edit?tab=ช่างภาพและร้านค้า')->assertOk();

        Livewire::test(EditRace::class, ['record' => $race->id])
            ->set('data.vendor_settings.terms', "- ข้อใหม่\n")
            ->set('data.vendor_settings.packages', [['key' => 'solo', 'name' => 'บูธเดียว', 'size' => '2×2', 'price' => 300, 'capacity' => 5, 'max_units' => 1, 'includes' => 'โต๊ะ']])
            ->call('save')
            ->assertHasNoFormErrors();

        $race->refresh();
        $this->assertSame(2, $race->vendor_settings['terms_version']);
        $this->assertSame(1, $race->photographer_settings['terms_version']);
        $this->assertSame(['บูธเดียว'], array_column($race->vendorPackages(), 'name'));
        $this->assertTrue($race->acceptsApplications(RaceApplicationKind::Vendor));
    }
}
