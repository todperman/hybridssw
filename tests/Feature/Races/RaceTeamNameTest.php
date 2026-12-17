<?php

namespace Tests\Feature\Races;

use App\Enums\UserRole;
use App\Exceptions\RaceException;
use App\Filament\Resources\RaceEntries\Pages\ViewRaceEntry;
use App\Livewire\Race\EntryPage;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Services\Races\RacePaymentService;
use App\Services\Races\RaceRegistrationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** ชื่อทีม (ประเภทคู่): ผู้สมัครแก้หรือเพิ่มเองถึงวันปิดแก้ข้อมูล ทีมงานแก้ได้ทุกเวลา เปลี่ยนแค่ชื่อทีม */
class RaceTeamNameTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00'));
        Notification::fake();
    }

    #[Test]
    public function the_registrant_adds_changes_and_clears_the_team_name_on_their_entry_page(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'คู่ ผสม'));
        $this->assertNull($entry->team_name);
        Notification::fake();

        $page = Livewire::actingAs($entry->user)->test(EntryPage::class, ['reference' => $entry->reference])
            ->assertSee('ยังไม่ได้ตั้ง ผลการแข่งจะแสดงชื่อผู้แข่งแทน')
            ->assertSee('ตั้งชื่อทีม')
            ->call('editTeam')
            ->set('teamName', '  ทีม   ฟ้าใส  ')
            ->call('saveTeam')
            ->assertHasNoErrors()
            ->assertSet('editingTeam', false)
            ->assertSee('บันทึกชื่อทีม "ทีม ฟ้าใส" แล้ว');

        $this->assertSame('ทีม ฟ้าใส', $entry->fresh()->team_name);

        $page->call('editTeam')->assertSet('teamName', 'ทีม ฟ้าใส')
            ->set('teamName', str_repeat('ก', 41))->call('saveTeam')->assertHasErrors('teamName');
        $this->assertSame('ทีม ฟ้าใส', $entry->fresh()->team_name, 'ชื่อยาวเกินไม่บันทึก');

        $page->set('teamName', '')->call('saveTeam')->assertHasNoErrors()->assertSee('เอาชื่อทีมออกแล้ว');
        $this->assertNull($entry->fresh()->team_name);

        $logs = AuditLog::where('action', 'race_entry.team_renamed')->orderBy('id')->get();
        $this->assertSame(['ชื่อทีม: ไม่มี → ทีม ฟ้าใส', 'ชื่อทีม: ทีม ฟ้าใส → ไม่มี'], $logs->pluck('reason')->all());
        $this->assertSame([$entry->user_id, $entry->user_id], $logs->pluck('actor_user_id')->all());
        $this->assertSame('แก้ชื่อทีม', $logs->first()->actionLabel());

        // บันทึกชื่อเดิมซ้ำ ไม่มีประวัติเพิ่ม
        app(RaceRegistrationService::class)->renameTeam($entry->fresh(), null, $entry->user);
        $this->assertSame(2, AuditLog::where('action', 'race_entry.team_renamed')->count());
        Notification::assertNothingSent();
    }

    #[Test]
    public function only_the_registrant_renames_and_only_until_the_edit_deadline(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'คู่ ผสม'));
        $partner = $this->makeRacer();
        $entry->athletes()->where('position', 2)->update(['user_id' => $partner->id]);

        // คู่ที่ผูกบัญชีแล้วเห็นชื่อทีมแต่แก้ไม่ได้
        app(RaceRegistrationService::class)->renameTeam($entry, 'ฟ้าใส', $entry->user);
        Livewire::actingAs($partner)->test(EntryPage::class, ['reference' => $entry->reference])
            ->assertSee('ฟ้าใส')
            ->assertDontSee('wire:click="editTeam"', false)
            ->call('editTeam')->assertSet('editingTeam', false);

        $this->expectRaceError(fn () => app(RaceRegistrationService::class)->renameTeam($entry->fresh(), 'ทีมคู่', $partner), 'เฉพาะผู้สมัคร');

        // เลยวันปิดแก้ข้อมูล (สิ้นวันก่อนวันงาน) ผู้สมัครแก้เองไม่ได้แล้ว
        $this->travelTo(CarbonImmutable::parse('2027-02-20 06:00'));
        Livewire::actingAs($entry->user)->test(EntryPage::class, ['reference' => $entry->reference])
            ->assertSee('ฟ้าใส')
            ->assertDontSee('wire:click="editTeam"', false)
            ->set('teamName', 'ใหม่')->call('saveTeam');
        $this->expectRaceError(fn () => app(RaceRegistrationService::class)->renameTeam($entry->fresh(), 'ใหม่', $entry->user), 'เลยวันปิดแก้ไขข้อมูล');
        $this->assertSame('ฟ้าใส', $entry->fresh()->team_name);
    }

    #[Test]
    public function singles_have_no_team_name(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'เดี่ยว ชาย'));

        Livewire::actingAs($entry->user)->test(EntryPage::class, ['reference' => $entry->reference])
            ->assertDontSee('ตั้งชื่อทีม')
            ->call('editTeam')->assertSet('editingTeam', false);

        $this->expectRaceError(fn () => app(RaceRegistrationService::class)->renameTeam($entry, 'เดี่ยว', $entry->user), 'ไม่มีชื่อทีม');
        $this->assertNull($entry->fresh()->team_name);
    }

    #[Test]
    public function staff_rename_a_team_from_the_admin_entry_page_even_on_race_day_without_touching_anything_else(): void
    {
        $race = $this->makeRace();
        $entry = $this->enter($this->category($race, 'คู่ ชาย'));
        $admin = $this->makeAdmin($this->makeGym());
        app(RacePaymentService::class)->recordSuccess($entry, Payment::PROVIDER_MANUAL, (string) $entry->amount, null, $admin);
        $entry->refresh()->update(['bib' => '201']);
        $before = $entry->fresh()->only(['status', 'amount', 'bib', 'age_group', 'checked_in_at', 'user_id']);

        $single = $this->enter($this->category($race, 'เดี่ยว หญิง'));
        $staff = $this->makeAdmin($this->makeGym());
        $staff->update(['role' => UserRole::Staff]);
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:00'));
        Notification::fake();

        Livewire::actingAs($staff->fresh())->test(ViewRaceEntry::class, ['record' => $entry->id])
            ->assertActionVisible('renameTeam')
            ->callAction('renameTeam', ['team_name' => 'สิงห์คู่'])
            ->assertHasNoActionErrors();

        $fresh = $entry->fresh();
        $this->assertSame('สิงห์คู่', $fresh->team_name);
        $this->assertSame($before, $fresh->only(array_keys($before)));
        $this->assertSame($staff->id, AuditLog::where('action', 'race_entry.team_renamed')->sole()->actor_user_id);
        Notification::assertNothingSent();

        Livewire::actingAs($staff->fresh())->test(ViewRaceEntry::class, ['record' => $entry->id])
            ->callAction('renameTeam', ['team_name' => str_repeat('ก', 41)])
            ->assertHasActionErrors(['team_name']);
        $this->assertSame('สิงห์คู่', $entry->fresh()->team_name);

        // ประเภทเดี่ยวไม่มีปุ่มนี้
        Livewire::actingAs($staff->fresh())->test(ViewRaceEntry::class, ['record' => $single->id])
            ->assertActionHidden('renameTeam');
    }

    protected function expectRaceError(\Closure $call, string $message): void
    {
        try {
            $call();
            $this->fail('ควรแจ้งข้อผิดพลาด: '.$message);
        } catch (RaceException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }
}
