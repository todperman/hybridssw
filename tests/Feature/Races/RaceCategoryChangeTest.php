<?php

namespace Tests\Feature\Races;

use App\Enums\RaceEntryStatus;
use App\Enums\RaceStatus;
use App\Exceptions\RaceException;
use App\Filament\Resources\RaceEntries\Pages\ListRaceEntries;
use App\Filament\Resources\RaceEntries\Pages\ViewRaceEntry;
use App\Filament\Resources\RaceEntries\RaceEntryResource;
use App\Filament\Resources\Races\RaceResource;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceConsent;
use App\Models\RaceCoupon;
use App\Models\RaceEntry;
use App\Models\User;
use App\Notifications\RaceNotice;
use App\Services\Races\RaceCategoryChangeService as Change;
use App\Services\Races\RacePaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/**
 * เปลี่ยนประเภทในใบเดิมจากหลังบ้าน (เจ้าของขอ 2 ม.ค. 2570: คู่ถอนตัว เปลี่ยนเป็นเดี่ยว คืนส่วนต่าง ไม่แจกคูปอง)
 */
class RaceCategoryChangeTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected User $admin;

    protected User $racer;

    protected Race $race;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-02 10:00'));
        Notification::fake();
        config([
            'gym.payments.driver' => 'omise',
            'services.omise.public_key' => 'pkey_test_abc',
            'services.omise.secret_key' => 'skey_test_abc',
            'services.omise.methods' => ['promptpay', 'card', 'mobile_banking_kbank'],
        ]);

        $this->admin = $this->makeAdmin($this->makeGym());
        $this->race = $this->makeRace(['event_starts_at' => '2027-01-09 07:30', 'event_ends_at' => '2027-01-09 19:00']);
        $this->racer = $this->makeRacer(['first_name' => 'อรทัย', 'last_name' => 'แข่งต่อ']);
        $this->actingAs($this->admin);
    }

    /** คู่หญิงที่เซ็นครบและชำระ 780 แล้ว */
    protected function paidPair(string $method = 'mobile_banking_kbank', ?string $coupon = null): RaceEntry
    {
        $entry = $this->signAll($this->enter($this->category($this->race, 'คู่ หญิง'), $this->racer, coupon: $coupon));
        app(RacePaymentService::class)->recordSuccess($entry, Payment::PROVIDER_OMISE, $entry->amount, 'chrg_pair', null, null, ['method' => $method]);

        return $this->reload($entry);
    }

    protected function reload(RaceEntry $entry): RaceEntry
    {
        return RaceEntry::with('race', 'category', 'athletes.user', 'athletes.consents', 'payments', 'user', 'coupon')->findOrFail($entry->id);
    }

    protected function fakeCharge(array $extra = [], int $refundStatus = 200): void
    {
        Http::fake([
            'api.omise.co/charges/chrg_pair/refunds' => $refundStatus === 200
                ? Http::response(['object' => 'refund', 'id' => 'rfnd_1', 'voided' => false])
                : Http::response(['object' => 'error', 'code' => 'failed_refund', 'message' => 'ปฏิเสธ'], $refundStatus),
            'api.omise.co/charges/chrg_pair' => Http::response($extra + [
                'object' => 'charge', 'id' => 'chrg_pair', 'status' => 'successful', 'paid' => true, 'amount' => 78000, 'currency' => 'thb',
                'fee' => 2847, 'fee_vat' => 199, 'can_perform_void' => false, 'refundable' => true, 'partially_refundable' => true,
            ]),
        ]);
    }

    protected function toSingle(RaceEntry $entry, array $data = [], string $category = 'เดี่ยว หญิง'): Testable
    {
        return Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])->callAction('changeCategory', array_merge([
            'category_id' => $this->category($this->race, $category)->id,
            'keep_athlete_id' => $entry->athletes->firstWhere('position', 1)->id,
            'refund' => Change::TRANSFERRED,
            'reason' => 'คู่ถอนตัว',
        ], $data));
    }

    #[Test]
    public function a_pair_becomes_a_single_in_the_same_entry_and_the_difference_is_recorded(): void
    {
        $entry = $this->paidPair();
        $this->assertSame(['780.00', 2], [$entry->amount, $entry->athletes->count()]);
        $partner = $entry->partner();
        $this->fakeCharge(['refundable' => false, 'partially_refundable' => false]);

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->mountAction('changeCategory')
            ->assertMountedActionModalSee('เดี่ยว หญิง')
            ->assertMountedActionModalSee('ส่วนต่าง ฿290.00')
            ->assertMountedActionModalDontSee('เดี่ยว ชาย')
            ->assertMountedActionModalDontSee('เด็ก')
            ->setActionData(['category_id' => $this->category($this->race, 'เดี่ยว หญิง')->id])
            ->assertMountedActionModalSee('คืนส่วนต่าง ฿290.00')
            ->assertMountedActionModalSee('ต้องโอนคืนเอง')
            ->assertMountedActionModalDontSee('สั่งคืนผ่าน Omise ตอนนี้');

        $this->toSingle($entry)->assertHasNoActionErrors()->assertNotified('เปลี่ยนประเภทแล้ว');

        $after = $this->reload($entry);
        $payment = $after->payments->sole();
        $this->assertSame([$entry->reference, RaceEntryStatus::Confirmed, 'เดี่ยว หญิง', '490.00', '490.00'],
            [$after->reference, $after->status, $after->category->name, $after->base_price, $after->amount]);
        $this->assertSame(['290.00', null], [$payment->refunded_amount, $payment->provider_refund_id]);
        $this->assertSame(0.0, $after->refundDue());
        $this->assertSame(490.0, RaceResource::revenue($this->race));
        $this->assertTrue($after->consentsComplete(), 'คนที่ยังแข่งไม่ต้องเซ็นใหม่');
        $this->assertSame([1], $after->athletes->pluck('position')->all());
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/refunds'));

        // คนที่ถอนตัว: ออกจากใบ แต่แบบยินยอมยังเก็บไว้และเปิดดูชื่อได้
        $this->assertSoftDeleted($partner);
        $consent = RaceConsent::where('race_athlete_id', $partner->id)->sole();
        $this->assertNotNull($consent->revoked_at);
        $this->assertSame($partner->fullName(), $consent->athlete->fullName());

        $log = AuditLog::where('action', 'race_entry.category_changed')->sole();
        $this->assertStringContainsString('คู่ หญิง → เดี่ยว หญิง', $log->reason);

        Notification::assertSentTo($this->racer, RaceNotice::class, fn (RaceNotice $n) => $n->title === 'เปลี่ยนประเภทเป็น เดี่ยว หญิง แล้ว'
            && str_contains($n->body, 'คืนส่วนต่าง ฿290.00 โดยโอนเข้าบัญชีของผู้ชำระ'));
        Notification::assertSentTo(new AnonymousNotifiable, RaceNotice::class, fn (RaceNotice $n, $c, $to) => $n->title === 'คุณไม่ได้อยู่ในรายชื่อผู้แข่งแล้ว'
            && ($to->routes['mail'] ?? null) === $partner->email);

        // ที่ของคู่ว่างคืน และคนที่ถอนตัวไปลงคู่กับคนอื่นได้
        $this->assertSame(0, $this->category($this->race, 'คู่ หญิง')->takenCount());
        $this->assertSame(1, $this->category($this->race, 'เดี่ยว หญิง')->takenCount());
        $this->enter($this->category($this->race, 'คู่ หญิง'), partner: ['email' => $partner->email]);
    }

    #[Test]
    public function a_card_payment_gets_only_the_difference_back_through_omise(): void
    {
        $entry = $this->paidPair(Payment::METHOD_CARD);
        $this->fakeCharge();

        $this->toSingle($entry, ['refund' => Change::OMISE])->assertHasNoActionErrors()->assertNotified('เปลี่ยนประเภทแล้ว');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/chrg_pair/refunds') && (int) $r['amount'] === 29000);
        $payment = $this->reload($entry)->payments->sole();
        $this->assertSame(['290.00', 'rfnd_1'], [$payment->refunded_amount, $payment->provider_refund_id]);
    }

    #[Test]
    public function a_failed_omise_refund_keeps_the_change_and_the_difference_can_be_paid_later(): void
    {
        $entry = $this->paidPair(Payment::METHOD_CARD);
        $this->fakeCharge(refundStatus: 400);

        $this->toSingle($entry, ['refund' => Change::OMISE])->assertNotified('เปลี่ยนประเภทแล้ว แต่ยังคืนเงินไม่สำเร็จ');

        $after = $this->reload($entry);
        $this->assertSame(['เดี่ยว หญิง', 290.0], [$after->category->name, $after->refundDue()]);
        $this->assertSame('1', RaceEntryResource::getNavigationBadge());
        Livewire::test(ListRaceEntries::class, ['activeTab' => 'review'])->assertCanSeeTableRecords([$after])->assertSee('ค้างคืนส่วนต่าง ฿290.00');

        // ปุ่มคืนเงินตั้งต้นที่ส่วนต่าง และไม่ยกเลิกใบ
        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->mountAction('refund')
            ->assertActionDataSet(['mode' => 'difference', 'cancel' => false])
            ->setActionData(['manual' => true, 'reason' => 'โอนคืนส่วนต่าง'])
            ->callMountedAction()->assertHasNoActionErrors()->assertNotified('คืนเงินแล้ว');

        $after = $this->reload($entry);
        $this->assertSame([RaceEntryStatus::Confirmed, 0.0, '290.00'], [$after->status, $after->refundDue(), $after->payments->sole()->refunded_amount]);
        $this->assertNull(RaceEntryResource::getNavigationBadge());
        Notification::assertSentTo($this->racer, RaceNotice::class, fn (RaceNotice $n) => $n->title === 'คืนเงินค่าสมัคร'
            && ($n->details['ค่าสมัคร เดี่ยว หญิง'] ?? null) === '฿490.00' && ! isset($n->details['หัก']));
    }

    #[Test]
    public function without_a_refund_the_entry_keeps_the_amount_paid(): void
    {
        $entry = $this->paidPair();
        $this->toSingle($entry, ['refund' => Change::NONE])->assertHasNoActionErrors()->assertNotified('เปลี่ยนประเภทแล้ว');

        $after = $this->reload($entry);
        $this->assertSame(['เดี่ยว หญิง', '780.00', 0.0], [$after->category->name, $after->amount, $after->refundDue()]);
        $this->assertFalse($after->payments->sole()->isRefunded());
    }

    #[Test]
    public function the_partner_can_be_the_one_who_stays(): void
    {
        $entry = $this->paidPair();
        $partner = $entry->partner();
        $this->toSingle($entry, ['keep_athlete_id' => $partner->id, 'refund' => Change::LATER])->assertHasNoActionErrors();

        $after = $this->reload($entry);
        $this->assertSame([$partner->id, 1], [$after->athletes->sole()->id, $after->athletes->sole()->position]);
        $this->assertSame([$this->racer->id, 290.0], [$after->user_id, $after->refundDue()], 'ผู้ชำระยังเป็นเจ้าของใบ');
        Notification::assertSentTo($this->racer, RaceNotice::class, fn (RaceNotice $n) => str_starts_with($n->title, 'เปลี่ยนประเภทเป็น'));
        Notification::assertNotSentTo($this->racer, RaceNotice::class, fn (RaceNotice $n) => $n->title === 'คุณไม่ได้อยู่ในรายชื่อผู้แข่งแล้ว');
    }

    #[Test]
    public function a_discount_code_keeps_its_discount_on_the_new_price(): void
    {
        RaceCoupon::create(['code' => 'GYM200', 'name' => 'สมาชิกยิม', 'type' => 'fixed', 'value' => 200, 'race_id' => $this->race->id, 'is_active' => true, 'max_uses' => 1]);
        $entry = $this->paidPair(coupon: 'GYM200');
        $this->assertSame('580.00', $entry->amount);

        $this->toSingle($entry)->assertHasNoActionErrors();
        $after = $this->reload($entry);
        $this->assertSame(['490.00', '200.00', '290.00'], [$after->base_price, $after->discount_amount, $after->amount]);
        $this->assertSame('290.00', $after->payments->sole()->refunded_amount, 'จ่าย 580 ค่าเดี่ยวหลังลด 290');
    }

    #[Test]
    public function a_free_entry_changes_without_asking_about_money(): void
    {
        RaceCoupon::create(['code' => 'FREE1', 'name' => 'ฟรี', 'type' => 'percent', 'value' => 100, 'race_id' => $this->race->id, 'is_active' => true, 'max_uses' => 1]);
        $entry = $this->reload($this->signAll($this->enter($this->category($this->race, 'คู่ หญิง'), $this->racer, coupon: 'FREE1')));
        $this->assertTrue($entry->isConfirmed());

        $this->toSingle($entry, ['refund' => null])->assertHasNoActionErrors()->assertNotified('เปลี่ยนประเภทแล้ว');
        $after = $this->reload($entry);
        $this->assertSame(['เดี่ยว หญิง', '0.00', 0.0], [$after->category->name, $after->amount, $after->refundDue()]);
    }

    #[Test]
    public function it_refuses_when_the_change_would_break_the_rules(): void
    {
        $entry = $this->paidPair();
        $single = $this->category($this->race, 'เดี่ยว หญิง');
        $keep = $entry->captain()->id;
        $try = fn (string $expects, ?User $by = null, ?string $refund = Change::LATER, ?int $who = -1, $to = null) => $this->assertRefused($expects,
            fn () => app(Change::class)->change($this->reload($entry), $to ?? $single, $by ?? $this->admin, 'ทดสอบ', $who === -1 ? $keep : $who, $refund));

        $try('เฉพาะผู้ดูแลระบบ', by: $this->racer);
        $try('Omise คืนส่วนต่างให้ไม่ได้', refund: Change::OMISE);
        $try('เลือกว่าจะคืนส่วนต่าง', refund: null);
        $try('เลือกผู้แข่งที่จะลง', who: null);
        $try('ไม่ได้', to: $this->category($this->race, 'เดี่ยว ชาย'));
        $try('อยู่ประเภท คู่ หญิง แล้ว', to: $this->category($this->race, 'คู่ หญิง'));

        $entry->update(['checked_in_at' => now()]);
        $try('เช็กอินแล้ว');
        $entry->update(['checked_in_at' => null]);

        $card = $this->race->cards()->create(['race_entry_id' => $entry->id, 'race_athlete_id' => $keep, 'minor' => 1005, 'registered_at' => now()]);
        $try('ถือการ์ดจับเวลา');
        $card->delete();

        $single->update(['capacity' => 0]);
        $try('เต็มแล้ว');
        $single->update(['capacity' => null]);

        $this->race->update(['division_capacities' => ['adult-1' => 1]]);
        $this->signAll($this->enter($this->category($this->race, 'เดี่ยว ชาย')));
        $try('เต็มแล้ว');
        $this->race->update(['division_capacities' => null]);

        // คนเดิมลงเดี่ยวไว้อีกใบแล้ว
        $other = $this->enter($single, $this->racer);
        $try('ไว้แล้วในใบ '.$other->reference);
        $other->update(['status' => RaceEntryStatus::Cancelled]);

        $this->race->update(['status' => RaceStatus::Finished]);
        $try('ไม่ได้');

        $after = $this->reload($entry);
        $this->assertSame(['คู่ หญิง', '780.00', 2], [$after->category->name, $after->amount, $after->athletes->count()], 'ไม่มีอะไรเปลี่ยนเมื่อถูกปฏิเสธ');
        $this->assertSame(0, RaceAthlete::onlyTrashed()->count());
    }

    #[Test]
    public function only_an_admin_on_a_confirmed_entry_sees_the_button(): void
    {
        $entry = $this->paidPair();
        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])->assertActionVisible('changeCategory');

        $pending = $this->enter($this->category($this->race, 'คู่ หญิง'));
        Livewire::test(ViewRaceEntry::class, ['record' => $pending->id])->assertActionHidden('changeCategory');

        $single = $this->signAll($this->enter($this->category($this->race, 'เดี่ยว หญิง')));
        $single->update(['status' => RaceEntryStatus::Confirmed]);
        Livewire::test(ViewRaceEntry::class, ['record' => $single->id])->assertActionHidden('changeCategory');
    }

    protected function assertRefused(string $expects, \Closure $do): void
    {
        try {
            $do();
        } catch (RaceException $e) {
            $this->assertStringContainsString($expects, $e->getMessage());

            return;
        }

        $this->fail('ควรถูกปฏิเสธ: '.$expects);
    }
}
