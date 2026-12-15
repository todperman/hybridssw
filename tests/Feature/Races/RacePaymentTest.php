<?php

namespace Tests\Feature\Races;

use App\Enums\PaymentStatus;
use App\Enums\RaceEntryStatus;
use App\Exceptions\RaceException;
use App\Livewire\Race\EntryPage;
use App\Models\Payment;
use App\Models\RaceEntry;
use App\Models\RacePayment;
use App\Notifications\RaceNotice;
use App\Services\Races\RacePaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** ชำระค่าสมัครผ่าน Omise (webhook ตัวเดียวกับยิม) และทีมงานบันทึกเอง */
class RacePaymentTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00'));
        Notification::fake();
        RateLimiter::clear('race-pay:card:1');

        config([
            'gym.payments.driver' => 'omise',
            'services.omise.public_key' => 'pkey_test_abc',
            'services.omise.secret_key' => 'skey_test_abc',
            'services.omise.methods' => ['promptpay', 'card'],
            'services.omise.webhook_secret' => null,
        ]);

        Http::fake(['api.omise.co/capability' => Http::response([
            'object' => 'capability',
            'payment_methods' => [['name' => 'promptpay'], ['name' => 'card']],
        ])]);
    }

    protected function charge(string $id, RaceEntry $e, string $status, array $extra = []): array
    {
        return array_merge([
            'object' => 'charge', 'id' => $id, 'status' => $status, 'paid' => $status === 'successful',
            'amount' => (int) round((float) $e->amount * 100), 'currency' => 'thb',
            'metadata' => ['race_entry' => $e->reference],
        ], $extra);
    }

    protected function doublesEntry(): RaceEntry
    {
        return $this->enter($this->category($this->makeRace(), 'คู่ ผสม'), partner: ['email' => 'mate@example.test']);
    }

    #[Test]
    public function promptpay_creates_one_qr_tagged_with_the_entry_and_the_webhook_confirms_it(): void
    {
        $e = $this->doublesEntry();
        Http::fake([
            'api.omise.co/charges' => Http::response($this->charge('chrg_race_qr', $e, 'pending', [
                'source' => ['type' => 'promptpay', 'scannable_code' => ['image' => ['download_uri' => 'https://api.omise.co/race-qr.svg']]],
            ])),
            'api.omise.co/charges/chrg_race_qr' => Http::response($this->charge('chrg_race_qr', $e, 'successful')),
        ]);

        $page = Livewire::actingAs($e->user)->test(EntryPage::class, ['reference' => $e->reference])
            ->assertSee('พร้อมเพย์')
            ->call('startPayment')
            ->assertSee('https://api.omise.co/race-qr.svg', false);

        // กดซ้ำได้ QR เดิม ไม่สร้าง charge ใหม่
        $page->call('startPayment');
        $this->assertSame(1, Http::recorded(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/charges'))->count());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/charges')
            && $r['metadata[race_entry]'] === $e->reference
            && str_starts_with($r['description'], 'Package Hybrid Race 1 '.$e->reference)
            && (int) $r['amount'] === 78000);

        $this->postJson('/webhooks/omise', ['key' => 'charge.complete', 'data' => ['id' => 'chrg_race_qr']])->assertOk();

        $e->refresh();
        $this->assertSame(RaceEntryStatus::Confirmed, $e->status);
        $this->assertSame(PaymentStatus::Succeeded, $e->payments->first()->status);
        $this->assertSame(0, Payment::count(), 'ค่าสมัครแข่งไม่ปนกับรายการชำระของยิม');
        Notification::assertSentTo($e->user, RaceNotice::class);
        Notification::assertSentOnDemand(RaceNotice::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'mate@example.test');
    }

    #[Test]
    public function a_payment_after_the_hold_expired_confirms_only_while_places_remain(): void
    {
        $race = $this->makeRace();
        $category = $this->category($race, 'เดี่ยว ชาย');
        $category->update(['capacity' => 1]);
        $late = $this->enter($category);

        $this->travel(31)->minutes();
        $this->artisan('races:expire-holds');
        $taker = $this->enter($category);

        Http::fake(['api.omise.co/charges/chrg_late' => Http::response($this->charge('chrg_late', $late, 'successful'))]);
        $this->postJson('/webhooks/omise', ['key' => 'charge.complete', 'data' => ['id' => 'chrg_late']])->assertOk();

        $this->assertSame(RaceEntryStatus::Expired, $late->fresh()->status, 'ที่ถูกคนอื่นจองไปแล้ว');
        $this->assertTrue(RacePayment::where('provider_charge_id', 'chrg_late')->first()->needs_review);
        $this->assertSame(RaceEntryStatus::PendingPayment, $taker->fresh()->status);

        // อีกประเภทที่ยังว่าง จ่ายช้าก็ยังยืนยันได้
        $roomy = $this->enter($this->category($race, 'เดี่ยว หญิง'));
        $this->travel(31)->minutes();
        Http::fake(['api.omise.co/charges/chrg_ok' => Http::response($this->charge('chrg_ok', $roomy, 'successful'))]);
        $this->postJson('/webhooks/omise', ['key' => 'charge.complete', 'data' => ['id' => 'chrg_ok']])->assertOk();
        $this->assertSame(RaceEntryStatus::Confirmed, $roomy->fresh()->status);
    }

    #[Test]
    public function a_charge_naming_another_entry_and_a_wrong_amount_are_not_confirmed(): void
    {
        $e = $this->enter($this->category($this->makeRace(), 'เดี่ยว ชาย'));

        Http::fake([
            'api.omise.co/charges/chrg_short' => Http::response($this->charge('chrg_short', $e, 'successful', ['amount' => 100000])),
        ]);
        $this->postJson('/webhooks/omise', ['key' => 'charge.complete', 'data' => ['id' => 'chrg_short']])->assertOk();

        $this->assertSame(RaceEntryStatus::PendingPayment, $e->fresh()->status);
        $this->assertTrue(RacePayment::where('provider_charge_id', 'chrg_short')->first()->needs_review);
    }

    #[Test]
    public function the_sync_job_picks_up_race_payments_whose_webhook_never_arrived(): void
    {
        $e = $this->enter($this->category($this->makeRace(), 'เดี่ยว ชาย'));
        $e->payments()->create([
            'user_id' => $e->user_id, 'provider' => Payment::PROVIDER_OMISE, 'method' => Payment::METHOD_PROMPTPAY,
            'provider_charge_id' => 'chrg_quiet', 'amount' => $e->amount, 'status' => PaymentStatus::Pending,
        ]);
        Http::fake(['api.omise.co/charges/chrg_quiet' => Http::response($this->charge('chrg_quiet', $e, 'successful'))]);

        $this->artisan('payments:sync-omise')->assertSuccessful();

        $this->assertSame(RaceEntryStatus::Confirmed, $e->fresh()->status);
    }

    #[Test]
    public function staff_record_transfers_with_the_exact_amount_and_card_refunds_go_back_through_omise(): void
    {
        $admin = $this->makeAdmin($this->makeGym());
        $e = $this->enter($this->category($this->makeRace(), 'เดี่ยว ชาย'));
        $payments = app(RacePaymentService::class);

        try {
            $payments->recordSuccess($e, Payment::PROVIDER_MANUAL, '1000', null, $admin);
            $this->fail('ยอดไม่ตรงต้องถูกปฏิเสธ');
        } catch (RaceException $ex) {
            $this->assertStringContainsString('490.00', $ex->getMessage());
        }

        $paid = $payments->recordSuccess($e, Payment::PROVIDER_MANUAL, '490', null, $admin, 'สลิป 123');
        $this->assertSame(RaceEntryStatus::Confirmed, $e->fresh()->status);
        $this->assertSame($admin->id, $paid->recorded_by_user_id);

        // โอนคืนเองแล้วบันทึก ไม่ยิง Omise
        $payments->refund($paid, $admin, 'ผู้แข่งบาดเจ็บ');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/refunds'));
        $this->assertTrue($paid->fresh()->isRefunded());

        // บัตรคืนผ่าน Omise
        $card = $this->enter($this->category($e->race, 'เดี่ยว หญิง'));
        $cardPayment = $card->payments()->create([
            'user_id' => $card->user_id, 'provider' => Payment::PROVIDER_OMISE, 'method' => Payment::METHOD_CARD,
            'provider_charge_id' => 'chrg_card', 'amount' => $card->amount, 'status' => PaymentStatus::Succeeded, 'paid_at' => now(),
        ]);
        Http::fake(['api.omise.co/charges/chrg_card/refunds' => Http::response(['object' => 'refund', 'id' => 'rfnd_1', 'amount' => 49000])]);

        $payments->refund($cardPayment, $admin, 'งานเลื่อน');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/charges/chrg_card/refunds') && (int) $r['amount'] === 49000);
        $this->assertSame('rfnd_1', $cardPayment->fresh()->provider_refund_id);
    }
}
