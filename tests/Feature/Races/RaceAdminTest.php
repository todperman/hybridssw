<?php

namespace Tests\Feature\Races;

use App\Enums\RaceEntryStatus;
use App\Enums\RaceStatus;
use App\Enums\UserRole;
use App\Filament\Resources\RaceEntries\Pages\ListRaceEntries;
use App\Filament\Resources\RaceEntries\Pages\ViewRaceEntry;
use App\Filament\Resources\Races\Pages\CreateRace;
use App\Filament\Resources\Races\Pages\EditRace;
use App\Filament\Resources\Races\Pages\ListRaces;
use App\Filament\Resources\Races\RelationManagers\CategoriesRelationManager;
use App\Models\Race;
use App\Notifications\RaceNotice;
use App\Support\RaceDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** หลังบ้านงานแข่ง: ตั้งค่างาน สร้างครั้งถัดไป จัดการใบสมัคร และส่งออก */
class RaceAdminTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00'));
        Notification::fake();
    }

    #[Test]
    public function only_admins_configure_races_but_all_staff_can_work_the_entry_list(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'เดี่ยว ชาย'));
        $gym = $this->makeGym();
        $admin = $this->makeAdmin($gym);

        $this->actingAs($admin);
        $this->get('/admin/races')->assertOk()->assertSee('Srisawan Hybrid Race');
        $this->get('/admin/races/'.$race->id.'/edit')->assertOk()->assertSee('กติกาและเอกสาร');
        $this->get('/admin/race-entries')->assertOk()->assertSee($entry->reference);
        $this->get('/admin/race-entries/'.$entry->id)->assertOk()->assertSee('สมชาย');
        $this->get('/admin/race-coupons')->assertOk();

        $staff = $this->makeAdmin($gym);
        $staff->update(['role' => UserRole::Staff]);
        $this->flushSession();
        $this->actingAs($staff->fresh());
        $this->get('/admin/races')->assertForbidden();
        $this->get('/admin/race-coupons')->assertForbidden();
        $this->get('/admin/race-entries')->assertOk();

        // นักกีฬาเข้าหลังบ้านไม่ได้
        $this->flushSession();
        $this->actingAs($entry->user)->get('/admin/race-entries')->assertForbidden();
    }

    #[Test]
    public function a_new_race_starts_from_the_default_rules_and_single_and_double_categories(): void
    {
        $this->actingAs($this->makeAdmin($this->makeGym()));

        Livewire::test(CreateRace::class)
            ->assertSchemaStateSet(['edition' => 1, 'slug' => 'hybrid-race-1', 'min_age' => 15])
            ->fillForm(['event_starts_at' => '2027-02-20 07:30'])
            ->call('create')
            ->assertHasNoFormErrors();

        $race = Race::firstOrFail();
        $this->assertSame(RaceStatus::Draft, $race->status);
        $this->assertStringContainsString('{min_age}', $race->rules);
        $this->assertSame(['เดี่ยว ชาย', 'เดี่ยว หญิง', 'คู่ ชาย', 'คู่ หญิง', 'คู่ ผสม', 'เดี่ยว เด็ก', 'คู่ เด็ก'], $race->categories->pluck('name')->all());
        $this->assertSame([1, 1, 2, 2, 2, 1, 2], $race->categories->pluck('team_size')->all());
        // ยอดต่อใบ: เดี่ยว 490 คู่คนละ 390 (ทีม 780) เด็กฟรี
        // ราคาเต็มขีดฆ่า: เดี่ยว 800 คู่คนละ 600 (ทีม 1,200) เด็กเดี่ยว 500 เด็กคู่คนละ 400 (ทีม 800)
        $this->assertSame(['490.00', '490.00', '780.00', '780.00', '780.00', '0.00', '0.00'], $race->categories->pluck('price')->all());
        $this->assertSame(['800.00', '800.00', '1200.00', '1200.00', '1200.00', '500.00', '800.00'], $race->categories->pluck('list_price')->all());
        // รางวัลตามรุ่นทุกประเภท รวมเด็ก ไม่แยกกลุ่มอายุ
        $this->assertSame([true, true, true, true, true, true, true], $race->categories->pluck('awards_prizes')->all());
        $this->assertSame([false, false, false, false, false, false, false], $race->categories->pluck('age_grouped')->all());
        $this->assertSame([], $race->ageGroupList());
        $this->assertSame([1 => 800.0, 2 => 500.0, 3 => 300.0], $race->prizeList());
        // ผู้ใหญ่เดี่ยว 130 ผู้ใหญ่คู่ 130 ทีม เด็ก 20 รวม 280
        $this->assertSame(280, $race->capacity);
        $this->assertSame([130, 130, 20], [$race->divisionCapacity('adult-1'), $race->divisionCapacity('adult-2'), $race->divisionCapacity('youth')]);
        $this->assertSame(1, $race->name_change_limit);
        $this->assertFalse($race->show_faqs);
        $this->assertSame('สนามกีฬากลางจังหวัดนครสวรรค์', $race->venue_name);
        // ช่วงปล่อยตัวตามที่เจ้าของงานให้มา 16 ธ.ค. 2569 ผูกกับประเภทที่เพิ่งสร้าง
        $this->assertSame(['09:00', '10:00', '11:30', '13:00', '14:30', '16:45'], array_column($race->schedule, 'time'));
        $this->assertSame('09:00–10:00 น.', $race->startWindowLabel($this->category($race, 'คู่ เด็ก')));
        $this->assertSame(RaceDefaults::scheduleNote(), $race->schedule_note);
        $this->assertSame('โรงพยาบาลศรีสวรรค์ นครสวรรค์', $race->sponsors[0]['name']);
        $this->assertTrue($this->category($race, 'คู่ เด็ก')->requiresGuardian());
        $this->assertSame('อายุ 8–14 ปี', $this->category($race, 'เดี่ยว เด็ก')->ageLabel());
        $this->assertCount(8, $race->stationList());
        $this->assertSame('4', $race->totalRunKm(), 'วิ่งช่วงละ 500 ม. × 8 สถานี');
        $this->assertFalse($race->givesShirt(), 'ครั้งนี้ไม่มีเสื้อที่ระลึก');
    }

    #[Test]
    public function station_distances_follow_the_owners_station_board_and_deploying_fixes_farmers_carry_on_live_races(): void
    {
        // ภาพสถานีที่เจ้าของงานส่งมา 19 ธ.ค. 2569
        $poster = ['SkiErg' => '500 ม.', 'Sled Push' => '25 ม.', 'Sled Pull' => '25 ม.', 'Burpee Broad Jump' => '40 ม.',
            'Row' => '500 ม.', 'Farmers Carry' => '100 ม.', 'Sandbag Lunge' => '50 ม.', 'Wall Ball' => '50 ครั้ง'];
        $this->assertSame($poster, array_column(RaceDefaults::stations(), 'spec', 'name'));
        $this->assertStringContainsString('Farmers Carry 100 ม.', RaceDefaults::rules());

        // งานที่สร้างไว้ก่อนแก้ยังเก็บ 500 ม. ทั้งในรายการสถานีและในกติกา
        $live = $this->makeRace();
        $old = array_map(fn ($s) => $s['key'] === 'farmers' ? ['spec' => '500 ม.'] + $s : $s, $live->stations);
        $live->update(['stations' => $old, 'rules' => str_replace('Farmers Carry 100 ม.', 'Farmers Carry 500 ม.', $live->rules)]);
        $version = $live->fresh()->rules_version;

        // งานที่ทีมงานตั้งระยะเองแล้ว ไม่แตะ
        $custom = $this->makeRace(['slug' => 'custom-race']);
        $custom->update(['stations' => array_map(fn ($s) => $s['key'] === 'farmers' ? ['spec' => '200 ม.'] + $s : $s, $custom->stations)]);
        $customBefore = $custom->fresh()->only(['stations', 'rules', 'rules_version']);

        (require database_path('migrations/2026_12_19_100000_race_farmers_carry_100m.php'))->up();

        $live->refresh();
        $this->assertSame($poster, array_column($live->stationList(), 'spec', 'name'));
        $this->assertStringContainsString('Farmers Carry 100 ม.', $live->rules);
        $this->assertStringNotContainsString('Farmers Carry 500 ม.', $live->rules);
        $this->assertSame($version + 1, $live->rules_version);
        $this->assertSame($customBefore, $custom->fresh()->only(['stations', 'rules', 'rules_version']));

        $this->get('/race/'.$live->slug)->assertOk()->assertSee('100 ม.');
    }

    #[Test]
    public function editing_the_rules_starts_a_new_version(): void
    {
        $race = $this->makeRace();
        $this->actingAs($this->makeAdmin($this->makeGym()));

        Livewire::test(EditRace::class, ['record' => $race->id])
            ->fillForm(['rules' => $race->rules."\n\n## เพิ่มเติม\n\nห้ามใช้หูฟัง"])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(2, $race->fresh()->rules_version);
    }

    #[Test]
    public function the_category_table_on_the_race_page_shows_current_prices(): void
    {
        // ตารางประเภทโหลดแยกหลังหน้าแก้งานแข่ง ถ้าล้ม หน้าขึ้น "บันทึกไม่สำเร็จ" ทั้งที่ยังไม่ได้กดบันทึก (เจอบนเซิร์ฟเวอร์จริง 16 ธ.ค. 2569)
        $race = $this->makeRace();
        $this->category($race, 'คู่ ผสม')->update(['price_tiers' => [['label' => 'Early bird', 'price' => 690, 'until' => '2027-01-01 00:00', 'quota' => 20]]]);
        $this->category($race, 'เดี่ยว เด็ก')->update(['price' => 0, 'list_price' => 290]);
        $this->actingAs($this->makeAdmin($this->makeGym()));

        Livewire::test(CategoriesRelationManager::class, ['ownerRecord' => $race, 'pageClass' => EditRace::class])
            ->assertOk()
            ->assertSee('Early bird')
            ->assertSee('เหลือ 20')
            ->assertSee('ฟรี (เต็ม ฿290)');
    }

    #[Test]
    public function the_next_edition_copies_categories_prices_and_images_as_a_new_draft(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('races/hero.jpg', 'img');
        $race = $this->makeRace(['hero_image' => 'races/hero.jpg', 'registration_closes_at' => '2027-02-10 23:59']);
        $single = $this->category($race, 'เดี่ยว ชาย');
        $single->update(['price' => 1700, 'price_tiers' => [['label' => 'Early Bird', 'price' => 1400, 'until' => '2027-01-20 23:59', 'quota' => 5]]]);
        $this->enter($single);
        $this->actingAs($this->makeAdmin($this->makeGym()));

        Livewire::test(ListRaces::class)
            ->callTableAction('nextEdition', $race, ['event_starts_at' => '2027-08-21 07:30', 'slug' => 'hybrid-race-2'])
            ->assertHasNoTableActionErrors();

        $next = Race::where('edition', 2)->firstOrFail();
        $this->assertSame('hybrid-race-2', $next->slug);
        $this->assertSame(RaceStatus::Draft, $next->status);
        $this->assertNull($next->registration_opens_at, 'วันรับสมัครต้องตั้งใหม่');
        $this->assertSame(1, $next->rules_version);
        $this->assertSame(0, $next->entries()->count());
        $this->assertNotSame('races/hero.jpg', $next->hero_image);
        Storage::disk('public')->assertExists($next->hero_image);

        $copy = $this->category($next, 'เดี่ยว ชาย');
        $this->assertSame('1700.00', $copy->price);
        // วันแข่งเลื่อนไป 182 วัน ขั้นราคาเลื่อนตาม
        $this->assertSame('2027-07-21 23:59:00', $copy->price_tiers[0]['until']);
        $this->assertSame(7, $next->categories()->count());
    }

    #[Test]
    public function admins_record_a_transfer_check_in_and_cancel_from_the_entry_page(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'เดี่ยว ชาย'));
        $admin = $this->makeAdmin($this->makeGym());
        $this->actingAs($admin);

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->callAction('recordPayment', ['amount' => '490', 'note' => 'สลิป'])
            ->assertHasNoActionErrors()
            ->assertNotified('ยืนยันใบสมัครแล้ว');

        $this->assertSame(RaceEntryStatus::Confirmed, $entry->fresh()->status);
        Notification::assertSentTo($entry->user, RaceNotice::class);

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->callAction('setBib', ['bib' => '101'])
            ->callAction('checkIn');

        $this->assertSame('101', $entry->fresh()->bib);
        $this->assertNotNull($entry->fresh()->checked_in_at);

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->callAction('refund', ['reason' => 'ผู้แข่งบาดเจ็บ', 'cancel' => true])
            ->assertNotified('คืนเงินแล้ว');

        $entry->refresh();
        $this->assertSame(RaceEntryStatus::Cancelled, $entry->status);
        $this->assertTrue($entry->paidPayment()->isRefunded());
    }

    #[Test]
    public function the_export_lists_every_athlete_with_emergency_contacts(): void
    {
        $race = $this->makeRace();
        $this->enter($this->category($race, 'คู่ ผสม'), partner: ['first_name' => 'มิ้นท์', 'email' => 'mint@example.test']);
        $this->actingAs($this->makeAdmin($this->makeGym()));

        $page = Livewire::test(ListRaceEntries::class)->callAction('export');
        $page->assertFileDownloaded('race-entries-20261214-100000.csv');

        $csv = base64_decode(data_get($page->effects, 'download.content'));
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, 'มี BOM ให้ Excel อ่านภาษาไทยได้');
        $this->assertStringContainsString('มิ้นท์', $csv);
        $this->assertStringContainsString('mint@example.test', $csv);
        $this->assertStringContainsString('089-876-5432', $csv);
        $this->assertSame(3, substr_count(trim($csv), "\n") + 1, 'หัวตาราง + ผู้แข่ง 2 คน');
    }

    #[Test]
    public function one_command_creates_the_first_race_on_the_server_and_never_a_second_one(): void
    {
        Storage::fake('public');
        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00'));

        $this->artisan('races:create-first --draft')->expectsOutputToContain('เป็นร่าง')->assertSuccessful();

        $race = Race::sole();
        $this->assertSame(1, $race->edition);
        $this->assertSame('hybrid-race-1', $race->slug);
        $this->assertSame(RaceStatus::Draft, $race->status);
        $this->assertSame('2027-01-09 07:30', $race->event_starts_at->format('Y-m-d H:i'));
        $this->assertSame('2027-01-05 23:59', $race->registration_closes_at->format('Y-m-d H:i'));
        $this->assertSame(280, $race->capacity);
        $this->assertSame(['490.00', '490.00', '780.00', '780.00', '780.00', '0.00', '0.00'], $race->categories->pluck('price')->all());
        Storage::disk('public')->assertExists('races/sponsors/srisawan-hospital.png');
        $this->get('/race')->assertOk()->assertDontSee($race->url(), false);

        // รันซ้ำไม่สร้างงานที่สองและไม่แก้งานเดิม
        $this->artisan('races:create-first --publish')->expectsOutputToContain('มีงานแข่งอยู่แล้ว')->assertSuccessful();
        $this->assertSame(1, Race::withTrashed()->count());
        $this->assertSame(RaceStatus::Draft, $race->fresh()->status);
    }

    #[Test]
    public function publishing_from_the_command_opens_the_promo_page_and_registration_at_once(): void
    {
        Storage::fake('public');
        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00'));

        $this->artisan('races:create-first --publish')->expectsOutputToContain('เผยแพร่แล้ว')->assertSuccessful();

        $race = Race::sole();
        $this->assertTrue($race->isOpen());
        $this->get('/race')->assertRedirect($race->url());
        $this->get($race->url())->assertOk()->assertSee('สนับสนุนโดย')->assertSee('สนามกีฬากลางจังหวัดนครสวรรค์')
            ->assertSee('src="/media/races/sponsors/srisawan-hospital.png"', false);

        // โลโก้เปิดได้จริงแม้เซิร์ฟเวอร์ยังไม่มีลิงก์ public/media (เซิร์ฟเวอร์จริงบล็อก /storage ทั้งหมด)
        $this->get('/media/races/sponsors/srisawan-hospital.png')->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    #[Test]
    public function deploying_moves_the_live_first_race_to_the_new_prices_without_touching_admin_edits_or_entries(): void
    {
        // งานบนเซิร์ฟเวอร์จริงถูกสร้างด้วยราคาเดิม: เดี่ยว 490 คู่ 780 (คนละ 390) เด็กราคาเต็ม 390 / 780
        $race = $this->makeRace(['faqs' => [['q' => 'ประเภทคู่', 'a' => 'ราคาคู่คิดคนละ 390 บาท ชำระรวมทั้งทีม']]]);
        $old = ['เดี่ยว ชาย' => [490, null], 'เดี่ยว หญิง' => [490, null], 'คู่ ชาย' => [780, null], 'คู่ หญิง' => [450, null], 'คู่ ผสม' => [780, null], 'เดี่ยว เด็ก' => [0, 390], 'คู่ เด็ก' => [0, 780]];
        foreach ($old as $name => [$price, $list]) {
            $this->category($race, $name)->update(['price' => $price, 'list_price' => $list]);
        }
        $nextYear = $this->makeRace(['edition' => 2, 'slug' => 'hybrid-race-2']);
        $this->category($nextYear, 'เดี่ยว ชาย')->update(['price' => 490]);

        (require database_path('migrations/2026_12_15_140000_race_one_new_prices.php'))->up();

        $race->refresh()->load('categories');
        $this->assertSame(['590.00', '590.00', '980.00', '450.00', '980.00', '0.00', '0.00'], $race->categories->pluck('price')->all(), 'คู่ หญิง ที่แอดมินแก้เป็น 450 ไว้ไม่ถูกทับ');
        $this->assertSame([null, null, null, null, null, '590.00', '980.00'], $race->categories->pluck('list_price')->all());
        $this->assertSame('ราคาคู่คิดคนละ 490 บาท ชำระรวมทั้งทีม', $race->faqs[0]['a']);
        $this->assertSame('490.00', $this->category($nextYear, 'เดี่ยว ชาย')->price, 'แตะเฉพาะครั้งที่ 1');
    }

    #[Test]
    public function deploying_adds_the_struck_through_full_prices_to_the_live_first_race_without_touching_admin_edits(): void
    {
        // งานบนเซิร์ฟเวอร์จริง: ผู้ใหญ่ยังไม่มีราคาเต็ม เด็กราคาเต็มตามผู้ใหญ่เดิม 490 / 780
        $race = $this->makeRace();
        $old = ['เดี่ยว ชาย' => null, 'เดี่ยว หญิง' => null, 'คู่ ชาย' => null, 'คู่ หญิง' => 999, 'คู่ ผสม' => null, 'เดี่ยว เด็ก' => 490, 'คู่ เด็ก' => 780];
        foreach ($old as $name => $list) {
            $this->category($race, $name)->update(['list_price' => $list]);
        }
        $nextYear = $this->makeRace(['edition' => 2, 'slug' => 'hybrid-race-2']);
        $this->category($nextYear, 'เดี่ยว ชาย')->update(['list_price' => null]);

        (require database_path('migrations/2026_12_16_120000_race_one_full_prices.php'))->up();

        $race->refresh()->load('categories');
        $this->assertSame(['800.00', '800.00', '1200.00', '999.00', '1200.00', '500.00', '800.00'], $race->categories->pluck('list_price')->all(), 'คู่ หญิง ที่แอดมินแก้ไว้ไม่ถูกทับ');
        $this->assertSame(['490.00', '490.00', '780.00', '780.00', '780.00', '0.00', '0.00'], $race->categories->pluck('price')->all(), 'ราคาที่ชำระจริงไม่เปลี่ยน');
        $this->assertNull($this->category($nextYear, 'เดี่ยว ชาย')->list_price, 'แตะเฉพาะครั้งที่ 1');
    }
}
