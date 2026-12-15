<?php

namespace Tests\Feature\Races;

use App\Enums\RaceEntryStatus;
use App\Exceptions\RaceException;
use App\Models\Race;
use App\Services\Races\RaceRegistrationService;
use App\Support\RaceDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/**
 * รุ่นและจำนวนรับต่อรุ่น (เจ้าของงาน 15 ธ.ค. 2569): ผู้ใหญ่เดี่ยว 130 ผู้ใหญ่คู่ 130 ทีม เด็ก 20 (เดี่ยวหรือคู่ใช้ที่ร่วมกัน)
 * รางวัลตามรุ่นเท่านั้น ไม่แยกกลุ่มอายุ และกติกาไม่ประกาศเรื่องประเภทเด็ก
 */
class RaceDivisionsTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00'));
        Notification::fake();
    }

    protected function kid(array $overrides = []): array
    {
        return $this->athlete(array_merge(['gender' => 'female', 'birth_date' => '2015-06-01', 'email' => null, 'phone' => null, 'run_5k_minutes' => null], $overrides));
    }

    #[Test]
    public function each_division_has_its_own_limit_shared_by_its_categories_and_kids_share_one_pool(): void
    {
        $race = $this->makeRace(['division_capacities' => ['adult-1' => 1, 'adult-2' => 1, 'youth' => 2]]);
        $service = app(RaceRegistrationService::class);

        $this->enter($this->category($race, 'เดี่ยว ชาย'));

        // เดี่ยวหญิงอยู่รุ่นเดียวกับเดี่ยวชาย ที่หมดแล้ว แต่รุ่นคู่ยังว่าง
        $this->assertSame(0, $this->category($race, 'เดี่ยว หญิง')->spotsLeft());
        $this->assertTrue($this->category($race, 'เดี่ยว หญิง')->isFull());
        $this->assertSame(1, $this->category($race, 'คู่ ชาย')->spotsLeft());
        $this->assertRaceError('รุ่นผู้ใหญ่เดี่ยวรับครบ 1 ที่แล้ว', fn () => $this->enter($this->category($race, 'เดี่ยว หญิง')));

        // เด็กลงเดี่ยวหรือคู่ก็ใช้ที่ของรุ่นเด็กร่วมกัน
        $parent = $this->makeRacer();
        $service->register($this->category($race, 'เดี่ยว เด็ก'), $parent, [$this->kid()]);
        $service->register($this->category($race, 'คู่ เด็ก'), $this->makeRacer(), [$this->kid(), $this->kid(['first_name' => 'ฝน', 'gender' => 'male'])]);
        $this->assertSame(0, $this->category($race, 'เดี่ยว เด็ก')->spotsLeft());
        $this->assertRaceError('รุ่นเด็กรับครบ 2 ที่แล้ว', fn () => $service->register($this->category($race, 'เดี่ยว เด็ก'), $this->makeRacer(), [$this->kid()]));

        // ใบที่หมดเวลาชำระคืนที่ให้รุ่น
        $race->entries()->where('race_category_id', $this->category($race, 'เดี่ยว ชาย')->id)->update(['hold_expires_at' => now()->subMinute()]);
        $this->assertSame(1, $this->category($race, 'เดี่ยว หญิง')->spotsLeft());
        $this->assertSame(RaceEntryStatus::PendingPayment, $this->enter($this->category($race, 'เดี่ยว หญิง'))->status);
    }

    #[Test]
    public function the_promo_page_hides_division_limits_and_shows_prizes_without_age_groups(): void
    {
        $race = $this->makeRace();

        $this->get($race->url())->assertOk()
            // จำนวนรับทั้งต่อรุ่น ต่อประเภท และยอดรวมของงาน ซ่อนไว้หลังบ้านทั้งหมด
            ->assertDontSee('รับ 130')
            ->assertDontSee('รับ 20 ที่')
            ->assertSee('ลงเดี่ยวหรือคู่ก็ได้')
            ->assertDontSee('รับรวม')
            ->assertDontSee('280 ที่')
            ->assertSee('฿800')
            ->assertSee('฿500')
            ->assertSee('฿300')
            ->assertSee('ชิงเงินรางวัล Overall สูงสุด ฿800')
            ->assertDontSee('ทุกประเภท ยกเว้น')
            ->assertDontSee('จัดอันดับแยกตามกลุ่มอายุ');
    }

    #[Test]
    public function the_rules_page_does_not_announce_kids_rules_or_kids_weights(): void
    {
        $race = $this->makeRace();

        $this->get(route('race.rules', $race->slug))->assertOk()
            ->assertSee('ประเภทและคุณสมบัติผู้สมัคร')
            ->assertSee('อายุอย่างน้อย 15 ปีบริบูรณ์')
            ->assertDontSee('ผู้ปกครองตามกฎหมายเป็นผู้สมัคร')
            ->assertDontSee('เดี่ยว เด็ก · คู่ เด็ก')
            ->assertSee('น้ำหนักอุปกรณ์ตามประเภท');
    }

    #[Test]
    public function deploying_moves_the_live_first_race_to_divisions_new_prices_prizes_and_ages(): void
    {
        // งานบนเซิร์ฟเวอร์จริงก่อน deploy: ราคา 590 / 980 เด็ก 10–15 กลุ่มอายุเปิด รางวัล 2,000 รับรวม 300
        $race = $this->makeRace();
        $rules = str_replace(
            '- ประเภทผู้ใหญ่ ผู้แข่งต้องมีอายุอย่างน้อย',
            "- **เด็ก** เดี่ยวและคู่ ไม่จำกัดเพศ อายุตามที่ระบุในประเภท ใช้น้ำหนักเบาตามตาราง บิดา มารดา หรือผู้ปกครองตามกฎหมายเป็นผู้สมัคร ยอมรับกติกาและรับรองสุขภาพแทน และต้องอยู่ในงานตลอดการแข่ง\n- ประเภทผู้ใหญ่ ผู้แข่งต้องมีอายุอย่างน้อย",
            $race->rules,
        );
        DB::table('races')->where('id', $race->id)->update([
            'capacity' => 300, 'division_capacities' => null, 'min_age' => 16, 'rules' => $rules, 'rules_version' => 2,
            'overall_prizes' => json_encode([['amount' => 2000], ['amount' => 1500], ['amount' => 1000]]),
            'age_groups' => json_encode([['min' => 16, 'max' => 24], ['min' => 25, 'max' => null]]),
            'faqs' => json_encode([
                ['q' => 'แบ่งกลุ่มอายุอย่างไร', 'a' => 'ทุกประเภทผู้ใหญ่จัดอันดับแยกตามกลุ่มอายุ'],
                ['q' => 'ประเภทคู่ต้องสมัครทั้งสองคนไหม', 'a' => 'ราคาคู่คิดคนละ 490 บาท ชำระรวมทั้งทีมครั้งเดียว'],
            ], JSON_UNESCAPED_UNICODE),
            'highlights' => json_encode([['icon' => 'trophy', 'title' => 'เงินรางวัล Overall', 'text' => 'อันดับ 1–3 ของแต่ละประเภทผู้ใหญ่ ฿2,000 · ฿1,500 · ฿1,000 และจัดอันดับแยกตามกลุ่มอายุ']], JSON_UNESCAPED_UNICODE),
        ]);
        $old = ['เดี่ยว ชาย' => [590, null], 'เดี่ยว หญิง' => [590, null], 'คู่ ชาย' => [980, null], 'คู่ หญิง' => [450, null], 'คู่ ผสม' => [980, null], 'เดี่ยว เด็ก' => [0, 590], 'คู่ เด็ก' => [0, 980]];
        foreach ($old as $name => [$price, $list]) {
            $this->category($race, $name)->updateQuietly(['price' => $price, 'list_price' => $list]);
        }
        $race->categories()->whereNull('max_age')->update(['age_grouped' => true]);
        $race->categories()->whereNotNull('max_age')->update(['min_age' => 10, 'max_age' => 15, 'awards_prizes' => false, 'description' => 'อายุ 10–15 ปี น้ำหนักเบา ผู้ปกครองเป็นผู้สมัคร']);
        $entry = $this->enter($this->category($race, 'เดี่ยว ชาย'));
        $entry->updateQuietly(['age_group' => '25+']);
        $nextYear = $this->makeRace(['edition' => 2, 'slug' => 'hybrid-race-2', 'min_age' => 16]);

        (require database_path('migrations/2026_12_15_145000_race_one_divisions_prices_prizes.php'))->updateRaceOne();

        $race = Race::with('categories')->find($race->id);
        $this->assertSame(['490.00', '490.00', '780.00', '450.00', '780.00', '0.00', '0.00'], $race->categories->pluck('price')->all(), 'คู่ หญิง ที่แอดมินแก้เป็น 450 ไว้ไม่ถูกทับ');
        $this->assertSame([null, null, null, null, null, '490.00', '780.00'], $race->categories->pluck('list_price')->all());
        $this->assertSame([[8, 14], [8, 14]], $race->categories->whereNotNull('max_age')->map(fn ($c) => [$c->min_age, $c->max_age])->values()->all());
        $this->assertSame('อายุ 8–14 ปี น้ำหนักเบา ผู้ปกครองเป็นผู้สมัคร', $this->category($race, 'เดี่ยว เด็ก')->description);
        $this->assertTrue($race->categories->every(fn ($c) => $c->awards_prizes && ! $c->age_grouped));
        $this->assertSame([], $race->ageGroupList());
        $this->assertNull($entry->fresh()->age_group);
        $this->assertSame([1 => 800.0, 2 => 500.0, 3 => 300.0], $race->prizeList());
        $this->assertSame([280, 15], [$race->capacity, $race->min_age]);
        $this->assertSame([130, 130, 20], [$race->divisionCapacity('adult-1'), $race->divisionCapacity('adult-2'), $race->divisionCapacity('youth')]);
        $this->assertStringNotContainsString('**เด็ก**', $race->rules);
        $this->assertSame(3, $race->rules_version, 'กติกาเปลี่ยน ขึ้นฉบับใหม่');
        $this->assertSame(['ประเภทคู่ต้องสมัครทั้งสองคนไหม'], collect($race->faqs)->pluck('q')->all());
        $this->assertSame('ราคาคู่คิดคนละ 390 บาท ชำระรวมทั้งทีมครั้งเดียว', $race->faqs[0]['a']);
        $this->assertSame('อันดับ 1–3 ของทุกรุ่น รวมรุ่นเด็ก ฿800 · ฿500 · ฿300', $race->highlights[0]['text']);
        $this->assertSame(16, $nextYear->fresh()->min_age, 'แตะเฉพาะครั้งที่ 1');
        $this->assertEquals(RaceDefaults::DIVISION_CAPACITIES, $nextYear->fresh()->division_capacities);
    }

    protected function assertRaceError(string $needle, callable $fn): void
    {
        try {
            $fn();
            $this->fail('ควรสมัครไม่ได้: '.$needle);
        } catch (RaceException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }
}
