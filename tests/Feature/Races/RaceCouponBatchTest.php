<?php

namespace Tests\Feature\Races;

use App\Enums\RaceEntryStatus;
use App\Enums\UserRole;
use App\Exceptions\RaceException;
use App\Filament\Resources\RaceCouponBatches\Pages\CreateRaceCouponBatch;
use App\Filament\Resources\RaceCouponBatches\Pages\ViewRaceCouponBatch;
use App\Filament\Resources\RaceCouponBatches\RaceCouponBatchResource;
use App\Filament\Resources\RaceCoupons\Pages\ListRaceCoupons;
use App\Livewire\Race\Registration;
use App\Models\Race;
use App\Models\RaceCoupon;
use App\Models\RaceCouponBatch;
use App\Services\Races\RaceRegistrationService;
use App\Support\RaceCouponBatchExport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** ชุดโค้ดสำหรับแจก: สร้างทีละหลายโค้ด โค้ดละหนึ่งใบสมัคร ไฟล์รายการ บัตรพร้อม QR และลิงก์ที่ใส่โค้ดให้ */
class RaceCouponBatchTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected const CODE = '/^HR1-[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{4}-[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{4}$/';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-21 10:00'));
        Notification::fake();
    }

    #[Test]
    public function a_batch_issues_unique_single_use_codes_that_are_easy_to_read(): void
    {
        $batch = $this->batch($race = $this->makeRace(), 141);
        $codes = $batch->codes()->get();

        $this->assertCount(141, $codes);
        $this->assertCount(141, $codes->pluck('code')->unique());
        $this->assertSame(range(1, 141), $codes->pluck('serial')->all());
        $codes->each(fn (RaceCoupon $c) => $this->assertMatchesRegularExpression(self::CODE, $c->code));
        $this->assertSame([1], $codes->pluck('max_uses')->unique()->values()->all());
        $this->assertSame([$race->id], $codes->pluck('race_id')->unique()->values()->all());
        $this->assertSame('ลด 100%', $codes->first()->discountLabel());

        // เพิ่มทีหลัง เลขลำดับต่อจากเดิม
        $more = $batch->issue(9);
        $this->assertSame([142, 150], [$more->first()->serial, $more->last()->serial]);

        $this->expectException(\InvalidArgumentException::class);
        $batch->issue(RaceCouponBatch::MAX_CODES);
    }

    #[Test]
    public function deploying_creates_141_free_codes_for_the_first_race_once(): void
    {
        $race = $this->makeRace();
        $migration = require database_path('migrations/2026_12_21_100100_race_one_free_codes.php');

        $migration->up();
        $migration->up();

        $batch = RaceCouponBatch::sole();
        $this->assertSame($race->id, $batch->race_id);
        $this->assertSame(141, $batch->codes()->count());
        $this->assertSame('ลด 100%', $batch->discountLabel());
        $this->assertNull($batch->category_ids, 'ใช้ได้ทั้งเดี่ยวและคู่');
        $this->assertNull($batch->expires_at, 'ใช้ได้จนปิดรับสมัคร');
    }

    #[Test]
    public function one_code_registers_one_entry_for_free_singles_or_a_whole_doubles_team(): void
    {
        $race = $this->makeRace();
        [$a, $b] = $this->batch($race, 2)->codes()->get()->all();

        // พิมพ์เล็ก ไม่ใส่ขีด ก็ใช้ได้
        $single = $this->enter($this->category($race, 'เดี่ยว ชาย'), coupon: strtolower(str_replace('-', '', $a->code)));
        $this->assertSame(RaceEntryStatus::Confirmed, $single->status);
        $this->assertSame('0.00', $single->amount);
        $this->assertSame($a->id, $single->race_coupon_id);

        $this->assertRaceError('ถูกใช้ครบจำนวนแล้ว', fn () => $this->enter($this->category($race, 'เดี่ยว หญิง'), coupon: $a->code));

        $team = $this->enter($this->category($race, 'คู่ ผสม'), coupon: $b->code);
        $this->assertSame(RaceEntryStatus::Confirmed, $team->status);
        $this->assertSame('0.00', $team->amount);
        $this->assertSame('780.00', $team->discount_amount, 'คู่ฟรีทั้งทีม');

        $this->assertSame(2, $a->batch->usedCount());
        $this->assertSame('ใช้แล้ว', $a->fresh()->useState()['label']);

        // ประเภทเด็กฟรีอยู่แล้ว ใช้โค้ดไม่ได้
        $c = $a->batch->issue(1)->first();
        $this->assertRaceError('ไม่มีค่าสมัครให้ลด', fn () => app(RaceRegistrationService::class)->quote($this->category($race, 'เดี่ยว เด็ก'), $c->code));
    }

    #[Test]
    public function a_code_held_by_an_entry_that_runs_out_of_time_can_be_used_again(): void
    {
        $race = $this->makeRace();
        $code = $this->batch($race, 1)->codes()->first();

        // คู่ยังไม่เซ็น ใบรอไว้ โค้ดถูกกันไว้ก่อน
        $entry = $this->enter($this->category($race, 'คู่ ชาย'), coupon: $code->code, sign: false);
        $this->assertSame(RaceEntryStatus::PendingPayment, $entry->status);
        $this->assertSame('กันที่ไว้ รอชำระหรือรอเซ็น', $code->fresh()->useState()['label']);
        $this->assertRaceError('ถูกใช้ครบจำนวนแล้ว', fn () => $this->enter($this->category($race, 'เดี่ยว ชาย'), coupon: $code->code));

        $this->travelTo($entry->hold_expires_at->addMinute());
        $this->assertSame('ยังไม่ใช้', $code->fresh()->useState()['label']);
        $this->assertSame(RaceEntryStatus::Confirmed, $this->enter($this->category($race, 'เดี่ยว ชาย'), coupon: $code->code)->status);
    }

    #[Test]
    public function the_qr_link_fills_in_the_code_and_says_up_front_whether_it_works(): void
    {
        $race = $this->makeRace();
        [$good, $used] = $this->batch($race, 2)->codes()->get()->all();
        $this->enter($this->category($race, 'เดี่ยว หญิง'), coupon: $used->code);

        $this->assertStringContainsString('/race/'.$race->slug.'/register?code='.$good->code, $good->signupUrl());

        $page = Livewire::withQueryParams(['code' => strtolower($good->code)])->actingAs($this->makeRacer())
            ->test(Registration::class, ['slug' => $race->slug])
            ->assertSee($good->code)
            ->assertSee('ระบบใส่โค้ดให้แล้ว')
            ->assertSet('appliedCoupon', $good->code)
            ->call('chooseCategory', $this->category($race, 'เดี่ยว ชาย')->id);

        $this->assertSame(0.0, $page->instance()->quote['amount']);
        $this->assertSame(490.0, $page->instance()->quote['discount']);

        // ไม่ใช้โค้ด: ราคาเต็ม และลิงก์ไม่ติดโค้ดต่อ
        $page->call('removeCoupon')->assertSet('linkCode', null)->assertSet('appliedCoupon', null);
        $this->assertSame(490.0, $page->instance()->quote['amount']);

        Livewire::withQueryParams(['code' => $used->code])->actingAs($this->makeRacer())
            ->test(Registration::class, ['slug' => $race->slug])
            ->assertSee('โค้ดนี้ถูกใช้ไปแล้ว');

        Livewire::withQueryParams(['code' => 'HR1-NOPE-NOPE'])->actingAs($this->makeRacer())
            ->test(Registration::class, ['slug' => $race->slug])
            ->assertSee('ไม่พบโค้ดนี้');

        // ยังไม่มีบัญชี: ไปสร้างบัญชีก่อน แล้วกลับมาที่ลิงก์เดิมพร้อมโค้ด
        auth()->logout();
        $this->get($good->signupUrl())->assertRedirect(route('race.signup'));
        $this->assertSame($good->signupUrl(), session('url.intended'));
    }

    #[Test]
    public function guessing_codes_is_slowed_down(): void
    {
        $race = $this->makeRace();
        $code = $this->batch($race, 1)->codes()->first();

        $page = Livewire::actingAs($this->makeRacer())->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $this->category($race, 'เดี่ยว ชาย')->id);

        foreach (range(1, Registration::COUPON_ATTEMPTS) as $i) {
            $page->set('couponCode', 'HR1-GUES-S'.str_pad((string) $i, 3, 'X'))->call('applyCoupon')->assertSet('couponError', 'ไม่พบโค้ดส่วนลดนี้');
        }

        $page->set('couponCode', $code->code)->call('applyCoupon')
            ->assertSet('appliedCoupon', null);
        $this->assertStringContainsString('ลองโค้ดไม่ถูกหลายครั้งเกินไป', $page->get('couponError'));

        $this->travel(11)->minutes();
        $page->call('applyCoupon')->assertSet('couponError', null)->assertSet('appliedCoupon', $code->code);
    }

    #[Test]
    public function admins_create_a_batch_then_download_the_list_and_print_cards(): void
    {
        $race = $this->makeRace();
        $admin = $this->makeAdmin($this->makeGym());
        $this->actingAs($admin);

        Livewire::test(CreateRaceCouponBatch::class)
            ->fillForm(['name' => 'ผู้สนับสนุน', 'race_id' => $race->id, 'count' => 12, 'prefix' => 'vip', 'type' => 'percent', 'value' => 100])
            ->call('create')
            ->assertHasNoFormErrors();

        $batch = RaceCouponBatch::sole();
        $this->assertSame(['VIP', 12, $admin->id], [$batch->prefix, $batch->codes()->count(), $batch->created_by_user_id]);
        [$first, $second] = $batch->codes()->get()->all();
        $first->update(['recipient' => 'โรงพยาบาลศรีสวรรค์']);
        $used = $this->enter($this->category($race, 'เดี่ยว ชาย'), coupon: $second->code);

        // ไฟล์ Excel: ทุกโค้ด ผู้รับ และใบสมัครที่ใช้
        ob_start();
        RaceCouponBatchExport::download($batch)->sendContent();
        $csv = ob_get_clean();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertSame(13, substr_count(trim($csv), "\n") + 1, 'หัวตาราง + 12 โค้ด');
        $this->assertStringContainsString($first->code.','.$first->signupUrl(), $csv);
        $this->assertStringContainsString('โรงพยาบาลศรีสวรรค์,ยังไม่ใช้', $csv);
        $this->assertStringContainsString('ใช้แล้ว,'.$used->reference, $csv);

        // บัตรพิมพ์: หน้าละ 10 ใบ มี QR และเลขลำดับ เลือกเฉพาะที่ยังไม่ใช้ได้
        $this->get(route('race-coupon-cards', $batch))->assertOk()
            ->assertSee($first->code)->assertSee('No. 001/012')->assertSee('สิทธิ์สมัครฟรี')
            ->assertSee('<svg', false);
        $this->get(route('race-coupon-cards', ['batch' => $batch, 'unused' => 1]))->assertOk()
            ->assertSee($first->code)->assertDontSee($second->code);

        // เพิ่มโค้ด แล้วปิดใช้ที่เหลือ ใบที่ใช้ไปแล้วไม่กระทบ
        Livewire::test(ViewRaceCouponBatch::class, ['record' => $batch->id])
            ->assertSee('1 / 12')
            ->callAction('issueMore', ['count' => 3])
            ->callAction('deactivateUnused');
        $this->assertSame(15, $batch->codes()->count());
        $this->assertSame([$second->id], $batch->codes()->where('is_active', true)->pluck('id')->all());
        $this->assertSame(RaceEntryStatus::Confirmed, $used->fresh()->status);

        // แท็บโค้ดเดี่ยวไม่ปนกับโค้ดจากชุด
        $single = RaceCoupon::create(['code' => 'GYM200', 'name' => 'สมาชิกยิม', 'type' => 'fixed', 'value' => 200, 'is_active' => true]);
        Livewire::test(ListRaceCoupons::class)
            ->assertCanSeeTableRecords([$single])->assertCanNotSeeTableRecords([$first])
            ->set('activeTab', 'batch')
            ->assertCanNotSeeTableRecords([$single])
            // ทีมงานค้นโค้ดบนบัตรที่มีคนถือมาถาม
            ->searchTable($first->code)
            ->assertCanSeeTableRecords([$first])->assertCountTableRecords(1);
    }

    #[Test]
    public function only_admins_reach_batches_and_cards(): void
    {
        $batch = $this->batch($this->makeRace(), 1);
        $staff = $this->makeAdmin($this->makeGym());
        $staff->update(['role' => UserRole::Staff]);

        $this->actingAs($staff->fresh());
        $this->assertFalse(RaceCouponBatchResource::canAccess());
        $this->get(route('race-coupon-cards', $batch))->assertForbidden();

        auth()->logout();
        $this->get(route('race-coupon-cards', $batch))->assertRedirect();
    }

    #[Test]
    public function changing_the_batch_expiry_changes_every_code(): void
    {
        $race = $this->makeRace();
        $batch = $this->batch($race, 3);

        $batch->update(['expires_at' => '2026-12-25 23:59', 'name' => 'แจกหน้างาน']);

        $this->assertSame(['2026-12-25 23:59'], $batch->codes()->get()->map(fn ($c) => $c->expires_at->format('Y-m-d H:i'))->unique()->values()->all());
        $this->assertSame(['แจกหน้างาน'], $batch->codes()->pluck('name')->unique()->values()->all());

        $this->travelTo(CarbonImmutable::parse('2026-12-26 00:00'));
        $this->assertRaceError('หมดอายุ', fn () => $this->enter($this->category($race, 'เดี่ยว ชาย'), coupon: $batch->codes()->first()->code));
        $this->assertSame('หมดอายุ', $batch->codes()->first()->useState()['label']);
    }

    protected function batch(Race $race, int $count): RaceCouponBatch
    {
        $batch = RaceCouponBatch::create([
            'race_id' => $race->id, 'name' => 'สิทธิ์สมัครฟรี', 'prefix' => 'HR1', 'type' => RaceCoupon::TYPE_PERCENT, 'value' => 100,
        ]);
        $batch->issue($count);

        return $batch;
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
