<?php

namespace Tests\Feature;

use App\Filament\Pages\SiteSettings;
use App\Support\SiteInfo;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** หน้าสาธารณะตามข้อกำหนดร้านค้าของผู้ให้บริการรับชำระเงิน: ติดต่อ บริการ ราคาเป็นบาท ขั้นตอนชำระ นโยบาย */
class PublicPagesTest extends TestCase
{
    use BuildsReservations, RefreshDatabase;

    #[Test]
    public function guests_can_read_services_with_thai_baht_prices_hours_and_the_checkout_flow(): void
    {
        $gym = $this->makeGym(['pricing' => config('gym.pricing'), 'max_trainees' => 5, 'address' => '123 ถนนทดสอบ นครสวรรค์', 'phone' => '056000000']);
        foreach ([1, 2, 3, 4, 5] as $d) {
            $this->makeTemplate($gym, ['day_of_week' => $d, 'start_time' => '06:00', 'end_time' => '22:00']);
        }

        $this->get('/')->assertRedirect(route('public.services'));

        $this->get('/services')
            ->assertOk()
            ->assertSee('บริการของเรา')
            ->assertSee('สกุลเงินบาท (THB)')
            ->assertSee('฿1,050')->assertSee('฿2,650')
            ->assertSee('จันทร์')->assertSee('06:00–22:00')
            ->assertSee('สรุปรายการจอง')->assertSee('หน้าชำระเงิน')
            ->assertSee('123 ถนนทดสอบ นครสวรรค์')
            ->assertSee(route('public.policy', 'refund'))
            ->assertSee(route('public.policy', 'privacy'))
            ->assertSee(route('register'));
    }

    #[Test]
    public function contact_and_policy_pages_show_contact_details_and_live_numbers(): void
    {
        $this->makeGym(['address' => '99 หมู่ 1 นครสวรรค์', 'phone' => '0812345678']);
        config(['gym.reservation.hold_minutes' => 25, 'gym.notifications.admin_email' => 'admin@srisawan.com']);

        $this->get('/contact')->assertOk()->assertSee('99 หมู่ 1 นครสวรรค์')->assertSee('081-234-5678')->assertSee('admin@srisawan.com');

        $this->get('/policies/refund')->assertOk()->assertSee('นโยบายการยกเลิกและคืนเงิน')->assertSee('25 นาที')->assertSee('คืนเงินเต็มจำนวน')->assertDontSee('{hold_minutes}');
        $this->get('/policies/privacy')->assertOk()->assertSee('พระราชบัญญัติคุ้มครองข้อมูลส่วนบุคคล')->assertSee('admin@srisawan.com');
        $this->get('/policies/terms')->assertOk()->assertSee('ข้อกำหนดและเงื่อนไขการใช้บริการ');
        $this->get('/policies/other')->assertNotFound();
    }

    #[Test]
    public function an_admin_edits_contact_details_and_policy_text_safely(): void
    {
        $gym = $this->makeGym();
        $this->actingAs($this->makeAdmin($gym));

        Livewire::test(SiteSettings::class)
            ->fillForm([
                'legal_name' => 'บริษัท ทดสอบ จำกัด', 'address' => 'ที่อยู่ใหม่', 'phone' => '021234567', 'email' => 'help@example.org',
                'policy_refund' => "## เงื่อนไขพิเศษ\n\nกันเวลา {hold_minutes} นาที <script>alert(1)</script>",
            ])
            ->call('save')
            ->assertNotified('บันทึกแล้ว');

        $this->assertSame([], SiteInfo::missing());
        $this->assertSame('บริษัท ทดสอบ จำกัด', SiteInfo::contact()['legal_name']);

        auth()->logout();
        $this->get('/policies/refund')->assertOk()->assertSee('เงื่อนไขพิเศษ')->assertSee('กันเวลา 30 นาที')->assertDontSee('<script>', false);
        $this->get('/contact')->assertSee('บริษัท ทดสอบ จำกัด')->assertSee('02-123-4567');

        // ล้างข้อความ = กลับไปใช้ข้อความมาตรฐาน
        $this->actingAs($this->makeAdmin($gym));
        Livewire::test(SiteSettings::class)->fillForm(['policy_refund' => ''])->call('save');
        $this->assertSame(SiteInfo::defaultPolicy('refund'), SiteInfo::policySource('refund'));
    }

    #[Test]
    public function policy_links_appear_on_login_registration_booking_and_checkout(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-12 09:00'));
        Notification::fake();
        $gym = $this->makeGym();

        $this->get('/login')->assertOk()->assertSee(route('public.policy', 'refund'))->assertSee(route('public.contact'));
        $this->get('/register')->assertOk()->assertSee(route('public.policy', 'terms'))->assertSee(route('public.policy', 'privacy'));

        $member = $this->makeMember($gym);
        $this->actingAs($member->user)->get('/member/book')->assertOk()->assertSee('ราคาเป็นบาท (THB)')->assertSee(route('public.policy', 'refund'));

        $r = $this->bookAsTrainee($gym, $member, [], $this->makeAvailableTrainer($gym));
        $this->actingAs($member->user)->get('/reservations/'.$r->reference)->assertOk()
            ->assertSee('ราคาเป็นสกุลเงินบาท (THB)')
            ->assertSee(route('public.policy', 'terms'));
    }

    #[Test]
    public function the_doctor_reports_missing_contact_details(): void
    {
        $this->makeGym(['address' => null, 'phone' => null]);

        $this->artisan('gym:doctor')->expectsOutputToContain('หน้าติดต่อ/นโยบายยังขาด');
    }

    #[Test]
    public function the_owner_contact_defaults_show_two_tap_to_call_numbers_and_a_multi_line_address(): void
    {
        config(['gym.site' => [
            'address' => "33/64 ถนนดาวดึงส์\nตำบลปากน้ำโพ อำเภอเมืองนครสวรรค์\nนครสวรรค์ 60000",
            'phone' => '1254 หรือ 056-008-800',
            'email' => 'admin@srisawan.com',
        ]]);
        $this->makeGym(['address' => 'ที่อยู่สาขา', 'phone' => '0999999999']);

        $this->assertSame([['label' => '1254', 'tel' => '1254'], ['label' => '056-008-800', 'tel' => '056008800']], SiteInfo::phones());
        $this->assertSame([], array_values(array_diff(SiteInfo::missing(), ['ชื่อผู้ประกอบการ/นิติบุคคล'])));

        $this->get('/contact')->assertOk()
            ->assertSee('href="tel:1254"', false)
            ->assertSee('href="tel:056008800"', false)
            ->assertSee('33/64 ถนนดาวดึงส์<br />', false)
            ->assertSee('admin@srisawan.com')
            ->assertDontSee('ที่อยู่สาขา');

        $this->get('/policies/refund')->assertOk()->assertSee('โทร 1254 หรือ 056-008-800');
        $this->get('/policies/privacy')->assertOk()->assertSee('33/64 ถนนดาวดึงส์ ตำบลปากน้ำโพ อำเภอเมืองนครสวรรค์ นครสวรรค์ 60000');
    }
}
