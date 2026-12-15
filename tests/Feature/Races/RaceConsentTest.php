<?php

namespace Tests\Feature\Races;

use App\Enums\RaceEntryStatus;
use App\Exceptions\RaceException;
use App\Filament\Resources\RaceEntries\Pages\ViewRaceEntry;
use App\Livewire\Race\EntryPage;
use App\Livewire\Race\Registration;
use App\Models\AuditLog;
use App\Models\RaceConsent;
use App\Models\RaceEntry;
use App\Notifications\RaceNotice;
use App\Rules\SignatureImage;
use App\Services\Races\RaceConsentService;
use App\Services\Races\RaceRegistrationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/**
 * แบบรับทราบความเสี่ยงและยืนยันเข้าร่วมการแข่งขัน: ทุกคนเซ็นของตัวเองก่อนชำระ คู่ได้ 2 แบบ
 * เด็กผู้ปกครองเซ็นแทน ผู้ใหญ่อายุยังไม่ถึง 20 ปีเซ็นร่วมกับผู้ปกครอง
 */
class RaceConsentTest extends TestCase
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
    public function signatures_must_be_a_real_drawing_not_a_blank_box(): void
    {
        $blank = imagecreatetruecolor(600, 200);
        imagesavealpha($blank, true);
        imagefill($blank, 0, 0, imagecolorallocatealpha($blank, 0, 0, 0, 127));
        ob_start();
        imagepng($blank);
        $blankPng = 'data:image/png;base64,'.base64_encode(ob_get_clean());

        $this->assertTrue(SignatureImage::inspect($this->signature()));
        $this->assertFalse(SignatureImage::inspect($blankPng), 'กรอบว่างไม่นับเป็นลายเซ็น');
        $this->assertFalse(SignatureImage::inspect('data:image/jpeg;base64,'.base64_encode('x')));
        $this->assertFalse(SignatureImage::inspect('https://example.test/sign.png'));
        $this->assertFalse(SignatureImage::inspect(null));
    }

    #[Test]
    public function adults_under_twenty_sign_together_with_a_guardian(): void
    {
        $race = $this->makeRace();
        $user = $this->makeRacer(['first_name' => 'ต้น', 'last_name' => 'กล้า']);

        $page = Livewire::actingAs($user)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $this->category($race, 'เดี่ยว ชาย')->id)
            ->set('athletes.0', array_merge($this->formFor(['first_name' => 'ต้น', 'last_name' => 'กล้า', 'bd_year' => 2551]), ['email' => $user->email]))
            ->call('toConfirm')
            ->assertSet('step', 3)
            ->set('rulesRead', true)->set('acceptRules', true)
            ->set('consents.0', $this->consentFor('ต้น กล้า'))
            ->call('submit')
            ->assertHasErrors(['consents.0.guardian_name', 'consents.0.guardian_agree', 'consents.0.guardian_signature'])
            // ผู้ปกครองต้องเป็นคนละคนกับผู้แข่ง
            ->set('consents.0', $this->consentFor('ต้น กล้า', RaceConsent::SELF_GUARDIAN, ['guardian_name' => 'ต้น กล้า']))
            ->call('submit')
            ->assertHasErrors(['consents.0.guardian_name'])
            ->set('consents.0.guardian_name', 'สมศรี กล้า')
            ->call('submit')
            ->assertHasNoErrors();

        $entry = RaceEntry::firstOrFail();
        $page->assertRedirect($entry->url());
        $consent = $entry->captain()->currentConsent();
        $this->assertTrue($consent->athlete_signs);
        $this->assertTrue($consent->guardian_required);
        $this->assertSame('สมศรี กล้า', $consent->guardian_name);
        $this->assertSame('0891234567', $consent->guardian_phone);
        $this->assertStringContainsString('ข้าพเจ้า สมศรี กล้า', $consent->document);
        $this->assertTrue($entry->fresh()->canPayNow());
        $this->assertTrue($entry->hold_expires_at->eq(now()->addMinutes(30)), 'เซ็นครบตอนสมัคร ได้เวลาชำระปกติ');

        // แบบที่ไม่มีผู้ปกครองใช้กับผู้แข่งอายุยังไม่ถึง 20 ปีไม่ได้
        $this->assertFalse(RaceConsent::make(['athlete_signs' => true, 'guardian_required' => false])->covers(RaceConsent::SELF_GUARDIAN));
    }

    #[Test]
    public function doubles_pay_once_both_racers_signed_and_the_last_signature_restarts_the_payment_clock(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'คู่ ผสม'), partner: ['email' => 'mate@example.test', 'first_name' => 'มิ้นท์'], sign: false);
        $owner = $entry->user;
        $partner = $entry->partner();

        $this->assertSame(1, $entry->athletes->filter->hasValidConsent($entry)->count());
        $this->assertFalse($entry->canPayNow());

        // หน้าใบสมัคร: ขึ้นสถานะการเซ็นแทนช่องชำระ มีลิงก์ให้คัดลอกและ QR ให้ส่งคู่ (ไม่มีปุ่ม LINE ตามที่เจ้าของงานขอ)
        Livewire::actingAs($owner)->test(EntryPage::class, ['reference' => $entry->reference])
            ->assertSee('รอผู้แข่งเซ็นแบบยินยอม')
            ->assertSee('เซ็นแล้ว 1 จาก 2 คน')
            ->assertSee('ชำระเงินได้เมื่อทุกคนเซ็นครบ')
            ->assertDontSee('line.me', false)
            ->assertSee($partner->claimUrl())
            ->assertDontSee('ชำระเงินเพื่อยืนยันที่ของคุณ')
            // อยู่ด้วยกันให้คู่เซ็นบนเครื่องนี้ได้ (ดูการทดสอบใน RacePartnerLinkTest) แต่คู่ต้องยอมรับกติกาเองด้วย
            ->assertSee('ให้ มิ้นท์ เซ็นบนเครื่องนี้');

        try {
            app(RaceConsentService::class)->sign($partner, $this->consentFor('มิ้นท์ ใจดี'), $owner);
            $this->fail('คู่ที่เซ็นบนเครื่องของผู้สมัครต้องติ๊กยอมรับกติกาเอง');
        } catch (RaceException $e) {
            $this->assertStringContainsString('ให้ มิ้นท์ ติ๊กยอมรับกติกาการแข่งขันด้วย', $e->getMessage());
        }

        // คนอื่นที่ไม่ใช่ผู้สมัครเซ็นแทนไม่ได้
        try {
            app(RaceConsentService::class)->sign($partner, $this->consentFor('มิ้นท์ ใจดี') + ['accept_rules' => true], $this->makeRacer());
            $this->fail('คนนอกใบเซ็นแทนไม่ได้');
        } catch (RaceException $e) {
            $this->assertStringContainsString('ผู้แข่งต้องเซ็นแบบของตัวเอง', $e->getMessage());
        }

        // คู่เปิดลิงก์มาเซ็นตอนใกล้หมดเวลากันที่ ได้เวลาชำระเต็ม 30 นาที
        $this->travel(23 * 60 + 50)->minutes();
        $mate = $this->makeRacer(['email' => 'mate@example.test']);
        $this->service()->claim($partner, $mate, $this->athlete(['gender' => 'female', 'email' => 'mate@example.test', 'first_name' => 'มิ้นท์']), $this->consentFor('มิ้นท์ ใจดี'));

        $entry = $entry->fresh(['athletes.consents']);
        $this->assertTrue($entry->canPayNow());
        $this->assertTrue($entry->hold_expires_at->eq(now()->addMinutes(30)));
        $this->assertSame(2, RaceConsent::where('race_entry_id', $entry->id)->whereNull('revoked_at')->count(), 'คู่ได้แบบที่เซ็นแล้ว 2 ใบ');

        Livewire::actingAs($owner)->test(EntryPage::class, ['reference' => $entry->reference])
            ->assertSee('ชำระเงินเพื่อยืนยันที่ของคุณ')
            ->assertSee('พิมพ์แบบที่เซ็นแล้ว');
    }

    #[Test]
    public function an_entry_nobody_finishes_signing_is_released_when_the_signing_hold_ends(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'คู่ ผสม'), sign: false);

        $this->travel(23)->hours();
        $this->service()->expireDue();
        $this->assertSame(RaceEntryStatus::PendingPayment, $entry->fresh()->status);

        $this->travel(2)->hours();
        $this->service()->expireDue();
        $this->assertSame(RaceEntryStatus::Expired, $entry->fresh()->status);
    }

    #[Test]
    public function renaming_a_racer_asks_for_a_new_signature_on_the_entry_page(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'เดี่ยว ชาย'));
        $seat = $entry->captain();
        $old = $seat->currentConsent();
        $this->assertTrue($entry->canPayNow());

        $seat->update(['first_name' => 'สมศักดิ์']);
        $entry = $entry->fresh(['athletes.consents']);
        $this->assertFalse($entry->canPayNow(), 'ชื่อในแบบไม่ตรงกับชื่อผู้แข่งแล้ว');

        Livewire::actingAs($entry->user)->test(EntryPage::class, ['reference' => $entry->reference])
            ->assertSee('แบบที่เซ็นไว้ใช้ไม่ได้แล้วเพราะชื่อหรืออายุเปลี่ยน')
            ->call('startSign', $seat->id)
            ->assertSet('signing', $seat->id)
            ->set('consent', $this->consentFor('สมชาย ใจดี'))
            ->call('sign')
            ->assertHasErrors(['consent.signer_name'])
            ->set('consent.signer_name', 'สมศักดิ์ ใจดี')
            ->call('sign')
            ->assertHasNoErrors()
            ->assertSet('signing', null);

        $this->assertTrue($entry->fresh(['athletes.consents'])->canPayNow());
        $this->assertNotNull($old->fresh()->revoked_at, 'แบบเดิมเก็บไว้เป็นประวัติ');
        $this->assertSame('สมศักดิ์ ใจดี', $seat->fresh()->currentConsent()->athlete_name);
    }

    #[Test]
    public function a_guardian_signs_both_kids_forms_once_with_same_as_first(): void
    {
        $race = $this->makeRace();
        $parent = $this->makeRacer(['first_name' => 'แม่', 'last_name' => 'น้องฟ้า', 'phone' => '0861112222']);
        $kid = fn (array $o) => $this->formFor(array_merge(['last_name' => 'ใส', 'email' => '', 'phone' => '', 'bd_year' => 2558], $o));

        Livewire::actingAs($parent)->test(Registration::class, ['slug' => $race->slug])
            ->call('chooseCategory', $this->category($race, 'คู่ เด็ก')->id)
            ->set('athletes.0', $kid(['first_name' => 'ฟ้า', 'gender' => 'female']))
            ->set('athletes.1', $kid(['first_name' => 'ฝน', 'gender' => 'male', 'bd_year' => 2557]))
            ->call('toConfirm')
            ->assertSet('step', 3)
            ->set('rulesRead', true)->set('acceptRules', true)
            ->set('consents.0', $this->consentFor('ฟ้า ใส', RaceConsent::GUARDIAN, ['guardian_name' => 'แม่ น้องฟ้า']))
            ->set('consents.1.read', true)->set('consents.1.same_as_first', true)
            ->call('submit')
            ->assertHasNoErrors();

        $entry = RaceEntry::firstOrFail();
        $this->assertSame(RaceEntryStatus::Confirmed, $entry->status, 'เด็กฟรี เซ็นครบยืนยันสิทธิ์ทันที');
        $consents = RaceConsent::where('race_entry_id', $entry->id)->get();
        $this->assertCount(2, $consents);
        $this->assertSame(['แม่ น้องฟ้า'], $consents->pluck('guardian_name')->unique()->values()->all());
        $this->assertSame(1, $consents->pluck('guardian_signature')->unique()->count());
        $this->assertEqualsCanonicalizing(['ฟ้า ใส', 'ฝน ใส'], $consents->pluck('athlete_name')->all());
    }

    #[Test]
    public function registrants_hold_up_to_five_unfinished_entries_and_can_withdraw_one(): void
    {
        $race = $this->makeRace();
        $men = $this->category($race, 'เดี่ยว ชาย');
        $coach = $this->makeRacer();
        $friend = fn () => [$this->athlete()];

        $entries = collect(range(1, RaceRegistrationService::MAX_UNPAID))
            ->map(fn () => $this->service()->register($men, $coach, $friend(), registrantRaces: false));

        try {
            $this->service()->register($men, $coach, $friend(), registrantRaces: false);
            $this->fail('ใบที่ยังไม่เสร็จเกินจำนวน');
        } catch (RaceException $e) {
            $this->assertStringContainsString('5 ใบแล้ว', $e->getMessage());
        }

        // คนอื่นยกเลิกใบของผู้สมัครไม่ได้
        try {
            $this->service()->withdraw($entries[0], $this->makeRacer());
            $this->fail('ยกเลิกใบของคนอื่นได้');
        } catch (RaceException $e) {
            $this->assertStringContainsString('ยกเลิกได้เฉพาะใบของคุณ', $e->getMessage());
        }

        Livewire::actingAs($coach)->test(EntryPage::class, ['reference' => $entries[0]->reference])
            ->assertSee('ยกเลิกใบสมัครนี้')
            ->call('withdraw')
            ->assertRedirect(route('race.my'));

        $withdrawn = $entries[0]->fresh();
        $this->assertSame(RaceEntryStatus::Cancelled, $withdrawn->status);
        // ยกเลิกเองก็ได้อีเมลยืนยัน เหมือนทุกขั้นตอนของการสมัคร
        Notification::assertSentTo($coach, RaceNotice::class, fn ($n) => $n->title === 'ยกเลิกใบสมัคร' && ($n->details['เหตุผล'] ?? null) === 'ผู้สมัครยกเลิกก่อนชำระ');
        $this->assertSame('ผู้สมัครยกเลิกก่อนชำระ', $withdrawn->cancel_reason);
        $this->assertTrue(AuditLog::where('action', 'race_entry.withdrawn')->exists());

        $this->service()->register($men, $coach, $friend(), registrantRaces: false);
        $this->assertSame(RaceRegistrationService::MAX_UNPAID, $race->unpaidEntriesBy($coach)->count());
    }

    #[Test]
    public function signed_forms_print_only_for_people_in_the_entry_and_staff(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'คู่ ผสม'));
        $refs = RaceConsent::where('race_entry_id', $entry->id)->pluck('reference');
        $this->assertCount(2, $refs);

        $this->get(route('race.entry.consents', $entry->reference))->assertRedirect(route('login'));

        $this->actingAs($entry->user)->get(route('race.entry.consents', $entry->reference))
            ->assertOk()
            ->assertSee($refs[0])->assertSee($refs[1])
            ->assertSee('ลงชื่อผู้เข้าแข่งขัน')
            ->assertSee('data:image/png;base64', false)
            ->assertSee('SHA-256');

        $this->actingAs($this->makeRacer())->get(route('race.entry.consents', $entry->reference))->assertNotFound();
        $this->actingAs($this->makeRacer())->get(route('race.consent', $refs[0]))->assertNotFound();

        $this->actingAs($this->makeAdmin($this->makeGym()))->get(route('race.consent', $refs[1]))->assertOk()->assertSee($refs[1]);
    }

    #[Test]
    public function staff_record_a_paper_form_and_can_ask_for_a_new_signature(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'คู่ ผสม'), sign: false);
        $partner = $entry->partner();
        $this->actingAs($this->makeAdmin($this->makeGym()));

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->callAction('paperConsent', ['athlete_id' => $partner->id, 'note' => 'รับที่จุดลงทะเบียน'])
            ->assertHasNoActionErrors();

        $paper = $partner->fresh()->currentConsent();
        $this->assertTrue($paper->isPaper());
        $this->assertSame('รับที่จุดลงทะเบียน', $paper->note);
        $this->assertTrue($entry->fresh(['athletes.consents'])->canPayNow());
        $this->assertTrue(AuditLog::where('action', 'race_consent.paper')->exists());

        Livewire::test(ViewRaceEntry::class, ['record' => $entry->id])
            ->callAction('revokeConsent', ['consent_id' => $paper->id, 'reason' => 'ลายเซ็นไม่ใช่ของผู้แข่ง'])
            ->assertHasNoActionErrors();

        $this->assertNotNull($paper->fresh()->revoked_at);
        $this->assertFalse($entry->fresh(['athletes.consents'])->canPayNow());
        $this->assertTrue(AuditLog::where('action', 'race_consent.revoked')->exists());
    }

    #[Test]
    public function editing_the_form_text_makes_a_new_version_and_signed_copies_keep_what_was_signed(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'เดี่ยว ชาย'));
        $signed = $entry->captain()->currentConsent();
        $original = $signed->document;
        $this->assertSame(1, $signed->version);

        $race->update(['consent_body' => "ข้อความฉบับแก้ไข ย่อหน้าแรก\n\nย่อหน้าที่สอง"]);
        $this->assertSame(2, $race->fresh()->consent_version);

        $this->assertSame($original, $signed->fresh()->document);
        $this->assertSame($signed->document_hash, $signed->fresh()->document_hash);
        $this->assertTrue($entry->captain()->fresh()->hasValidConsent(), 'แบบที่เซ็นแล้วยังใช้ได้');

        $next = $this->enter($this->category($race->fresh(), 'เดี่ยว หญิง'));
        $this->assertSame(2, $next->captain()->currentConsent()->version);
        $this->assertStringContainsString('ข้อความฉบับแก้ไข ย่อหน้าแรก', $next->captain()->currentConsent()->document);

        // ลบข้อความแบบออก = ปิดการเซ็น ใบที่สมัครหลังจากนั้นชำระได้ทันที
        $race->update(['consent_body' => null]);
        $plain = $this->service()->register($this->category($race->fresh(), 'คู่ ผสม'), $this->makeRacer(), [
            $this->athlete(), $this->athlete(['first_name' => 'สมหญิง', 'gender' => 'female']),
        ]);
        $this->assertTrue($plain->canPayNow());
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
}
