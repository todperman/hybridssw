<?php

namespace Tests\Feature\Races;

use App\Enums\PaymentStatus;
use App\Enums\RaceEntryStatus;
use App\Exceptions\RaceException;
use App\Exceptions\ReservationException;
use App\Filament\Resources\RaceEntries\Pages\ViewRaceEntry;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\RaceApplicationPayment;
use App\Models\RaceEntry;
use App\Models\RacePayment;
use App\Models\Reservation;
use App\Models\User;
use App\Notifications\RaceNotice;
use App\Services\Payments\PaymentService;
use App\Services\Races\RaceApplicationPaymentService;
use App\Services\Races\RacePaymentService;
use App\Services\Races\RaceRegistrationService;
use App\Services\Reservations\ReservationService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/**
 * คืนเงินค่าสมัครแบบมือโปร: เต็มจำนวน หักค่าธรรมเนียมที่ Omise ไม่คืน หรือกำหนดยอดเอง
 * และบอกทีมงานก่อนกดว่าค่าธรรมเนียมจะกลับมาไหม (void) หรือเลยระยะที่ Omise คืนให้ได้แล้ว
 */
class RaceRefundTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00'));
        Notification::fake();

        config([
            'gym.payments.driver' => 'omise',
            'services.omise.public_key' => 'pkey_test_abc',
            'services.omise.secret_key' => 'skey_test_abc',
            'services.omise.methods' => ['promptpay', 'card', 'truemoney'],
        ]);

        $this->admin = $this->makeAdmin($this->makeGym());
        $this->actingAs($this->admin);
    }

    /** ใบสมัครเดี่ยว 490 ที่ชำระผ่าน Omise แล้ว */
    protected function paidEntry(string $method, string $chargeId, ?CarbonInterface $paidAt = null): array
    {
        $entry = $this->enter($this->category($this->makeRace(), 'เดี่ยว ชาย'));
        $entry->update(['status' => RaceEntryStatus::Confirmed, 'confirmed_at' => now()]);

        $payment = $entry->payments()->create([
            'user_id' => $entry->user_id, 'provider' => Payment::PROVIDER_OMISE, 'method' => $method,
            'provider_charge_id' => $chargeId, 'amount' => $entry->amount, 'status' => PaymentStatus::Succeeded,
            'paid_at' => $paidAt ?? now(),
        ]);

        return [$entry->fresh(), $payment];
    }

    /** charge จาก Omise: ค่าธรรมเนียม 17.88 + VAT 1.25 = 19.13 บาท */
    protected function fakeCharge(string $id, bool $voidable, array $extra = []): void
    {
        Http::fake([
            'api.omise.co/charges/'.$id.'/refunds' => Http::response(['object' => 'refund', 'id' => 'rfnd_'.$id, 'voided' => $voidable]),
            'api.omise.co/charges/'.$id => Http::response(array_merge([
                'object' => 'charge', 'id' => $id, 'status' => 'successful', 'paid' => true, 'amount' => 49000, 'currency' => 'thb',
                'fee' => 1788, 'fee_vat' => 125, 'can_perform_void' => $voidable, 'refundable' => true, 'partially_refundable' => true,
            ], $extra)),
        ]);
    }

    #[Test]
    public function a_same_day_full_card_refund_is_voided_and_staff_are_told_the_fee_comes_back(): void
    {
        [$entry, $payment] = $this->paidEntry(Payment::METHOD_CARD, 'chrg_today');
        $this->fakeCharge('chrg_today', voidable: true);

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->mountAction('refund')
            ->assertMountedActionModalSee('ยังทันรอบตัดยอดของ Omise')
            ->assertMountedActionModalSee('คืนค่าธรรมเนียม ฿19.13 ให้ยิมด้วย')
            ->assertMountedActionModalSee('หักค่าธรรมเนียมชำระเงิน ฿19.13 คืน ฿470.87')
            ->assertActionDataSet(['mode' => 'full', 'manual' => false]);

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->callAction('refund', ['mode' => 'full', 'reason' => 'สมัครผิดประเภท', 'cancel' => true])
            ->assertHasNoActionErrors()
            ->assertNotified('คืนเงินแล้ว');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/charges/chrg_today/refunds') && (int) $r['amount'] === 49000);
        $payment->refresh();
        $this->assertSame('490.00', $payment->refunded_amount);
        $this->assertSame('rfnd_chrg_today', $payment->provider_refund_id);
        $this->assertSame(RaceEntryStatus::Cancelled, $entry->fresh()->status);
        $this->assertSame('omise_void', AuditLog::where('action', 'race_entry.refunded')->latest('id')->first()->after['via'] ?? null);
    }

    #[Test]
    public function after_settlement_staff_refund_less_the_omise_fee_and_the_email_shows_the_split(): void
    {
        [$entry, $payment] = $this->paidEntry(Payment::METHOD_CARD, 'chrg_old', now()->subDays(3));
        $this->fakeCharge('chrg_old', voidable: false);

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->mountAction('refund')
            ->assertMountedActionModalSee('ข้ามรอบตัดยอดแล้ว ค่าธรรมเนียมชำระเงิน ฿19.13 Omise ไม่คืนให้ยิม');

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->callAction('refund', ['mode' => 'less_fee', 'reason' => 'บาดเจ็บ มีใบรับรองแพทย์ คืนเงินหักค่าธรรมเนียมชำระเงิน', 'cancel' => true])
            ->assertHasNoActionErrors()
            ->assertNotified('คืนเงินแล้ว');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/charges/chrg_old/refunds') && (int) $r['amount'] === 47087);
        $this->assertSame('470.87', $payment->fresh()->refunded_amount);
        $this->assertStringContainsString('คืนเงิน ฿470.87 จาก ฿490.00', $payment->fresh()->note);
        $this->assertSame(RaceEntryStatus::Cancelled, $entry->fresh()->status);

        Notification::assertSentTo($entry->user, RaceNotice::class, fn (RaceNotice $n) => $n->title === 'ยกเลิกใบสมัคร'
            && ($n->details['ยอดที่ชำระ'] ?? null) === '฿490.00'
            && ($n->details['หัก'] ?? null) === '฿19.13'
            && ($n->details['ยอดคืน'] ?? null) === '฿470.87 ตามช่องทางที่ชำระ');

        // รายการเดียวคืนได้ครั้งเดียว
        $this->expectException(RaceException::class);
        app(RacePaymentService::class)->refund($payment->fresh(), $this->admin, 'ซ้ำ');
    }

    #[Test]
    public function past_the_wallet_refund_window_staff_transfer_it_themselves_and_record_a_chosen_amount(): void
    {
        [$entry, $payment] = $this->paidEntry(Payment::METHOD_TRUEMONEY, 'chrg_wallet', now()->subDays(40));
        $this->fakeCharge('chrg_wallet', voidable: false, extra: ['refundable' => false]);

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->mountAction('refund')
            ->assertMountedActionModalSee('เลยระยะที่ Omise คืนให้ได้แล้ว (30 วันหลังชำระ)')
            ->assertActionDataSet(['manual' => true]);

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->callAction('refund', ['mode' => 'custom', 'amount' => '400', 'manual' => true, 'cancel' => false, 'reason' => 'หักค่าดำเนินการ 90 บาทตามที่ตกลง'])
            ->assertHasNoActionErrors()
            ->assertNotified('คืนเงินแล้ว');

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/refunds'));
        $payment->refresh();
        $this->assertSame('400.00', $payment->refunded_amount);
        $this->assertNull($payment->provider_refund_id);
        $this->assertStringContainsString('(โอนคืนเอง)', $payment->note);
        // ใบสมัครยังอยู่ (ไม่ได้เลือกยกเลิก)
        $this->assertSame(RaceEntryStatus::Confirmed, $entry->fresh()->status);

        Notification::assertSentTo($entry->user, RaceNotice::class, fn (RaceNotice $n) => $n->title === 'คืนเงินค่าสมัคร'
            && ($n->details['ยอดคืน'] ?? null) === '฿400.00 โดยโอนเข้าบัญชีของผู้ชำระ'
            && str_contains(implode(' ', $n->next), 'ตรวจยอดในบัญชีได้เลย'));
    }

    #[Test]
    public function promptpay_cannot_be_refunded_through_omise_so_staff_record_the_transfer_and_see_the_fee(): void
    {
        [$entry, $payment] = $this->paidEntry(Payment::METHOD_PROMPTPAY, 'chrg_qr');
        $this->fakeCharge('chrg_qr', voidable: false, extra: ['refundable' => false, 'fee' => 735, 'fee_vat' => 51]);

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->mountAction('refund')
            ->assertMountedActionModalSee('ช่องทางนี้ Omise คืนให้ไม่ได้')
            ->assertMountedActionModalSee('ค่าธรรมเนียมชำระเงิน ฿7.86 Omise ไม่คืนให้ยิม')
            ->setActionData(['mode' => 'less_fee', 'reason' => 'ป่วย มีใบรับรองแพทย์'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/refunds'));
        $this->assertSame('482.14', $payment->fresh()->refunded_amount);
    }

    #[Test]
    public function the_service_rejects_amounts_above_what_was_paid(): void
    {
        [, $payment] = $this->paidEntry(Payment::METHOD_CARD, 'chrg_x');

        try {
            app(RacePaymentService::class)->refund($payment, $this->admin, 'ผิด', 500);
            $this->fail('คืนเกินยอดที่ชำระต้องถูกปฏิเสธ');
        } catch (RaceException $e) {
            $this->assertStringContainsString('฿490.00', $e->getMessage());
        }

        $this->assertFalse($payment->fresh()->isRefunded());
        $this->assertNotNull(RacePayment::find($payment->id));
        $this->assertInstanceOf(RaceEntry::class, $payment->entry);
    }

    #[Test]
    public function only_back_office_staff_can_refund_and_racers_cannot_cancel_an_entry_that_has_money_in(): void
    {
        [$entry, $payment] = $this->paidEntry(Payment::METHOD_CARD, 'chrg_guard');
        $racer = $entry->user;

        foreach ([
            fn () => app(RacePaymentService::class)->refund($payment, $racer, 'ขอเงินคืน'),
            fn () => app(RaceApplicationPaymentService::class)->refund(new RaceApplicationPayment, $racer, 'ขอเงินคืน'),
            fn () => app(PaymentService::class)->refundInFull(new Reservation, new Payment, $racer, 'ขอเงินคืน'),
            fn () => app(ReservationService::class)->cancelByAdmin(new Reservation, $racer, 'ขอเงินคืน'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('คนที่ไม่ใช่เจ้าหน้าที่หลังบ้านต้องคืนเงินไม่ได้');
            } catch (RaceException|ReservationException $e) {
                $this->assertStringContainsString('เฉพาะเจ้าหน้าที่หลังบ้าน', $e->getMessage());
            }
        }

        $this->assertFalse($payment->fresh()->isRefunded());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/refunds'));

        // เงินเข้ามาแต่ยอดไม่ตรง ใบยังรอชำระ: ผู้สมัครกดยกเลิกเองไม่ได้ ต้องให้ทีมงานตรวจและคืนจากหลังบ้าน
        $entry->update(['status' => RaceEntryStatus::PendingPayment, 'confirmed_at' => null, 'hold_expires_at' => now()->addMinutes(20)]);
        $payment->update(['needs_review' => true]);

        $this->expectExceptionMessage('ใบนี้มีเงินเข้าแล้ว ยกเลิกเองไม่ได้');
        app(RaceRegistrationService::class)->withdraw($entry->fresh(), $racer);
    }

    #[Test]
    public function an_unreachable_omise_is_asked_once_not_for_every_line_of_the_dialog(): void
    {
        [$entry] = $this->paidEntry(Payment::METHOD_CARD, 'chrg_down');
        Http::fake(['api.omise.co/*' => Http::response(['object' => 'error', 'code' => 'not_found', 'message' => 'charge was not found'], 404)]);

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->mountAction('refund')
            ->assertMountedActionModalSee('ถาม Omise ไม่ได้ตอนนี้');

        Http::assertSentCount(1);
    }
}
