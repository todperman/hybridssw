<?php

namespace Tests\Feature;

use App\Enums\TrainerType;
use App\Enums\UserRole;
use App\Filament\Pages\TrainerEarnings as AdminPage;
use App\Support\ThaiBaht;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** ใบสรุปจ่ายส่วนแบ่ง (PDF) และคำอ่านจำนวนเงินภาษาไทย */
class PayoutStatementTest extends TestCase
{
    use BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-03 09:00'));
        Notification::fake();
    }

    #[Test]
    public function amounts_read_in_thai(): void
    {
        $this->assertSame('หนึ่งพันเจ็ดร้อยบาทถ้วน', ThaiBaht::text(1700));
        $this->assertSame('สองหมื่นหนึ่งพันห้าร้อยยี่สิบเอ็ดบาทห้าสิบสตางค์', ThaiBaht::text(21521.50));
        $this->assertSame('หนึ่งล้านหนึ่งร้อยบาทถ้วน', ThaiBaht::text(1000100));
        $this->assertSame('ศูนย์บาทถ้วน', ThaiBaht::text(0));
        $this->assertSame('สิบเอ็ดบาทห้าสตางค์', ThaiBaht::text(11.05));
    }

    #[Test]
    public function the_statement_pdf_lists_the_jobs_and_the_bank_account_and_is_scoped_by_role(): void
    {
        $gym = $this->makeGym(['pricing' => config('gym.pricing'), 'payout' => null]);
        $admin = $this->makeAdmin($gym);
        $trainer = $this->makeAvailableTrainer($gym, ['type' => TrainerType::External, 'bank_code' => 'KBANK', 'bank_account_number' => '1234567890', 'bank_account_name' => 'ครูฝน ตัวอย่าง']);
        $other = $this->makeAvailableTrainer($gym, ['type' => TrainerType::External]);
        $r = $this->confirmManually($this->bookAsTrainee($gym, $this->makeMember($gym), [$this->makeMember($gym)], $trainer, CarbonImmutable::parse('2026-11-04 18:00'), hours: 2));
        $this->travelTo(CarbonImmutable::parse('2026-11-05 09:00'));

        // ใบแจ้งยอดรอจ่าย (ก่อนโอน) เฉพาะเจ้าหน้าที่
        $draft = $this->actingAs($admin)->get(route('payouts.statement', ['trainer' => $trainer, 'month' => '2026-11', 'status' => 'payable']));
        $draft->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $draft->getContent());
        $this->assertStringContainsString('THSarabun', $draft->getContent());
        $draft->assertHeader('content-disposition', 'inline; filename="PQ-202611-'.$trainer->code.'.pdf"');

        // จ่ายแล้ว → แจ้งเตือนมีปุ่มเปิด PDF และหัวแถวมีลิงก์
        Livewire::actingAs($admin)->test(AdminPage::class, ['m' => '2026-11'])
            ->callAction('pay', ['note' => 'โอน KBANK 5/11'], ['trainer' => $trainer->id])
            ->assertNotified();

        $this->actingAs($admin)->get('/admin/trainer-earnings?m=2026-11')->assertOk()->assertSee('ใบสรุปจ่าย PDF')->assertSee('/payouts/'.$trainer->id.'/2026-11/statement.pdf');

        $paid = $this->actingAs($admin)->get(route('payouts.statement', ['trainer' => $trainer, 'month' => '2026-11']));
        $paid->assertOk();
        $paid->assertHeader('content-disposition', 'inline; filename="PS-202611-'.$trainer->code.'.pdf"');
        $this->assertGreaterThan(15000, strlen($paid->getContent()));

        // เทรนเนอร์เปิดฉบับจ่ายแล้วของตัวเองได้ แต่ไม่ใช่ของคนอื่น และไม่ใช่ใบแจ้งยอดภายใน
        $this->actingAs($trainer->user)->get(route('payouts.statement', ['trainer' => $trainer, 'month' => '2026-11']))->assertOk();
        $this->actingAs($trainer->user)->get('/trainer/earnings?m=2026-11')->assertOk()->assertSee('ใบสรุปจ่ายส่วนแบ่ง (PDF)');
        $this->actingAs($other->user)->get(route('payouts.statement', ['trainer' => $trainer, 'month' => '2026-11']))->assertForbidden();
        $this->actingAs($trainer->user)->get(route('payouts.statement', ['trainer' => $trainer, 'month' => '2026-11', 'status' => 'payable']))->assertForbidden();

        // เจ้าหน้าที่สาขาอื่นเปิดไม่ได้
        $staff = $this->makeAdmin($this->makeGym(['code' => 'B2', 'name' => 'สาขาสอง']));
        $staff->update(['role' => UserRole::Staff]);
        $this->actingAs($staff->fresh())->get(route('payouts.statement', ['trainer' => $trainer, 'month' => '2026-11']))->assertForbidden();
    }
}
