<?php

namespace Tests\Feature\Races;

use App\Enums\RaceEntryStatus;
use App\Livewire\Race\Cards;
use App\Livewire\Race\Live;
use App\Models\AuditLog;
use App\Models\Race;
use App\Models\RaceCard;
use App\Models\RaceEntry;
use App\Models\RaceTimingToken;
use App\Models\User;
use App\Services\Races\RaceCardService;
use App\Support\RaceCourse;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsRaces;
use Tests\Support\BuildsReservations;
use Tests\TestCase;

/** ลงทะเบียนการ์ดจากเครื่องในสนาม: ใช้กติกาเดียวกับโต๊ะบนเว็บ ส่งซ้ำได้ และของที่ใหม่กว่าชนะ */
class RaceCardFieldTest extends TestCase
{
    use BuildsRaces, BuildsReservations, RefreshDatabase;

    protected Race $race;

    protected User $staff;

    protected string $token;

    private int $op = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:00'));
        Notification::fake();
        $this->race = $this->makeRace(['registration_opens_at' => '2027-01-01']);
        $this->staff = $this->makeAdmin($this->makeGym());
        [, $this->token] = RaceTimingToken::issue($this->race, 'สนาม');
    }

    protected function racer(string $name, string $category = 'เดี่ยว ชาย', ?string $bib = null): RaceEntry
    {
        $now = CarbonImmutable::now();
        $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));
        $entry = $this->enter($this->category($this->race, $category));
        $entry->update(['status' => RaceEntryStatus::Confirmed, 'confirmed_at' => now(), 'bib' => $bib]);
        $entry->athletes()->where('position', 1)->update(['first_name' => $name]);
        $this->travelTo($now);

        return $entry->fresh('athletes');
    }

    protected function op(string $action, int $minor, ?RaceEntry $entry = null, string $time = '08:00:00', array $more = []): array
    {
        return array_merge([
            'id' => 'op-000000'.++$this->op, 'action' => $action, 'minor' => $minor, 'reference' => $entry?->reference, 'position' => 1,
            'at_ms' => CarbonImmutable::parse('2027-02-20 '.$time)->getTimestampMs(), 'operator' => 'แนน',
        ], $more);
    }

    protected function send(array ...$operations): TestResponse
    {
        return $this->postJson('/api/race-timing/v1/cards', ['operations' => $operations], ['Authorization' => 'Bearer '.$this->token])->assertOk();
    }

    protected function api(string $path): TestResponse
    {
        return $this->getJson('/api/race-timing/v1/'.$path, ['Authorization' => 'Bearer '.$this->token])->assertOk();
    }

    #[Test]
    public function a_card_given_at_the_venue_appears_on_the_website_and_counts_from_when_it_was_given(): void
    {
        $entry = $this->racer('สมชาย', 'คู่ ผสม');
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:30'));
        // เน็ตหลุดตอน 08:02 เพิ่งส่งได้ตอน 08:30
        $first = $this->op('register', 1001, $entry, '08:02:10');
        $this->send($first, $this->op('register', 1002, $entry, '08:02:20', ['position' => 2]))
            ->assertJsonPath('results.0.status', 'applied')->assertJsonPath('results.0.bib_label', '001')
            ->assertJsonPath('results.1.status', 'applied');

        $card = $this->race->cards()->where('minor', 1001)->sole();
        $this->assertSame('08:02:10', $card->registered_at->format('H:i:s'));
        $this->assertNull($card->registered_by_user_id);
        $this->assertSame($entry->athletes->first()->id, $card->race_athlete_id);
        $log = AuditLog::where('action', 'race_card.registered')->where('after->card', 1001)->sole();
        $this->assertSame('ทำที่เครื่องในสนาม โดย แนน', $log->reason);

        // เน็ตหลุดก่อนได้คำตอบ ส่งซ้ำแล้วได้คำตอบเดิม ไม่ทำซ้ำ
        $this->send($first)->assertJsonPath('results.0.status', 'applied')->assertJsonPath('results.0.bib_label', '001');
        $this->assertSame(2, $this->race->cards()->count());

        Livewire::actingAs($this->staff)->test(Cards::class, ['slug' => $this->race->slug])->set('show', 'all')->assertSee('สมชาย');
        $sync = $this->api('sync')->json('data');
        $this->assertSame([1001, 1002], array_column($sync['cards'], 'minor'));
        $this->assertSame([1, 2], array_column($sync['cards'], 'position'));
        $this->assertSame('001', $sync['entries'][0]['bib_label']);
    }

    #[Test]
    public function the_venue_must_confirm_before_taking_a_card_from_someone_still_racing(): void
    {
        $this->race->readers()->create(['code' => 'G', 'checkpoint' => RaceCourse::START]);
        $a = $this->racer('สมชาย', bib: '1');
        $b = $this->racer('สมศักดิ์', bib: '2');
        $this->send($this->op('register', 1001, $a))->assertJsonPath('results.0.status', 'applied');

        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:20'));
        $this->postJson('/api/race-timing/v1/hits', ['hits' => [['r' => 'G', 'b' => 1001, 't' => CarbonImmutable::parse('2027-02-20 08:10')->getTimestampMs(), 'boot' => 1, 'seq' => 1]]], ['Authorization' => 'Bearer '.$this->token])->assertOk();

        $op = $this->op('register', 1001, $b, '08:15:00');
        $answer = $this->send($op)->assertJsonPath('results.0.status', 'confirm')->json('results.0');
        $this->assertStringContainsString('สมชาย', $answer['message']);
        $this->assertStringContainsString('คืนการ์ดแล้ว', $answer['confirm']);
        $this->assertSame($a->id, $this->race->cards()->held()->sole()->race_entry_id, 'ยังไม่ยืนยัน ไม่เปลี่ยนอะไร');

        $this->send(['confirmed' => true] + $op)->assertJsonPath('results.0.status', 'applied');
        $this->assertSame($b->id, $this->race->cards()->held()->sole()->race_entry_id);
        $this->assertSame('08:15:00', $this->race->cards()->whereNotNull('released_at')->sole()->released_at->format('H:i:s'));
    }

    #[Test]
    public function a_newer_change_on_the_website_beats_an_older_one_from_the_venue(): void
    {
        $a = $this->racer('สมชาย', bib: '1');
        $b = $this->racer('สมศักดิ์', bib: '2');
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:10'));
        app(RaceCardService::class)->register($b->athletes->first(), 1001, $this->staff);
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:20'));

        $old = $this->op('register', 1001, $a, '08:05:00');
        $reply = $this->send($old, $this->op('register', 1002, $a, '08:05:30'), $this->op('return', 1001, null, '08:06:00'))
            ->assertJsonPath('results.0.status', 'refused')->assertJsonPath('results.1.status', 'applied')->assertJsonPath('results.2.status', 'refused');
        $this->assertStringContainsString('ใหม่กว่าเมื่อ 08:10:00', $reply->json('results.0.message'));
        $this->assertSame($b->id, $this->race->cards()->held()->where('minor', 1001)->sole()->race_entry_id);
        $this->send($old)->assertJsonPath('results.0.status', 'refused');

        // คืนจากสนาม แล้วคืนซ้ำ (มีคนรับคืนบนเว็บไปก่อน) ถือว่าสำเร็จ
        $this->send($this->op('return', 1001, null, '08:15:00'))->assertJsonPath('results.0.status', 'applied');
        $this->send($this->op('return', 1001, null, '08:16:00'))->assertJsonPath('results.0.status', 'applied');
        $this->assertSame(RaceCard::RETURNED, $this->race->cards()->where('minor', 1001)->sole()->release_reason);
    }

    #[Test]
    public function broken_operations_are_refused_one_by_one(): void
    {
        $entry = $this->racer('สมชาย');
        $this->travelTo(CarbonImmutable::parse('2027-02-10 09:00'));
        $unpaid = $this->enter($this->category($this->race, 'เดี่ยว หญิง'));
        $other = $this->makeRace(['slug' => 'other', 'edition' => 2]);
        $elsewhere = $this->enter($this->category($other, 'เดี่ยว ชาย'));
        $elsewhere->update(['status' => RaceEntryStatus::Confirmed]);
        $this->travelTo(CarbonImmutable::parse('2027-02-20 08:00'));

        $results = $this->send(
            ['id' => 'x'], $this->op('steal', 5, $entry), $this->op('register', 0, $entry), $this->op('register', 70000, $entry),
            $this->op('register', 5, $entry, more: ['at_ms' => null]), $this->op('register', 5, $entry, more: ['at_ms' => now()->subDays(2)->getTimestampMs()]),
            $this->op('register', 5, $entry, more: ['position' => 9]), $this->op('register', 5, $unpaid), $this->op('register', 5, $elsewhere), $this->op('return', 4242),
            $this->op('register', 7, $entry),
        )->json('results');

        $this->assertSame([...array_fill(0, 10, 'refused'), 'applied'], array_column($results, 'status'));
        $this->assertSame([7], $this->race->cards()->pluck('minor')->all());
        $this->postJson('/api/race-timing/v1/cards', ['operations' => []], ['Authorization' => 'Bearer '.$this->token])->assertUnprocessable();
        $this->postJson('/api/race-timing/v1/cards', ['operations' => [$this->op('register', 8, $entry)]])->assertUnauthorized();
    }

    #[Test]
    public function the_venue_pulls_everything_once_and_only_new_reads_after_that(): void
    {
        $this->racer('สมชาย', bib: '7');
        $etag = $this->api('sync')->headers->get('ETag');
        $this->get('/api/race-timing/v1/sync', ['Authorization' => 'Bearer '.$this->token, 'If-None-Match' => $etag])->assertStatus(304);

        $hit = fn (int $seq) => ['r' => 'A1', 'b' => 7, 't' => now()->getTimestampMs() + $seq, 'boot' => 3, 'seq' => $seq];
        $this->postJson('/api/race-timing/v1/hits', ['hits' => [$hit(1), $hit(2)]], ['Authorization' => 'Bearer '.$this->token])->assertOk();
        $page = $this->api('passings?after=0')->assertJsonCount(2, 'data')->assertJsonPath('data.0.event', 'A1:3:1')->assertJsonPath('data.0.at_ms', now()->getTimestampMs() + 1)->assertJsonPath('more', false);
        $this->api('passings?after='.$page->json('next'))->assertJsonCount(0, 'data')->assertJsonPath('next', $page->json('next'));
        $this->get('/api/race-timing/v1/sync', ['Authorization' => 'Bearer '.$this->token, 'If-None-Match' => $etag])->assertOk();
    }

    #[Test]
    public function the_running_clock_is_not_overwritten_when_the_page_refreshes(): void
    {
        $this->race->readers()->create(['code' => 'G', 'checkpoint' => RaceCourse::START]);
        $this->race->readers()->create(['code' => 'I', 'checkpoint' => 'ST1-IN']);
        $this->racer('สมชาย', bib: '7');
        $this->racer('ไม่เห็นออกตัว', bib: '8');
        $start = CarbonImmutable::parse('2027-02-20 08:01');
        $this->travelTo($start->addMinutes(5));
        $this->postJson('/api/race-timing/v1/hits', ['hits' => [
            ['r' => 'G', 'b' => 7, 't' => $start->getTimestampMs(), 'boot' => 1, 'seq' => 1], ['r' => 'I', 'b' => 8, 't' => $start->getTimestampMs(), 'boot' => 1, 'seq' => 2],
        ]], ['Authorization' => 'Bearer '.$this->token])->assertOk();

        foreach ([['screen' => true, 'category' => $this->category($this->race, 'เดี่ยว ชาย')->id], []] as $query) {
            $html = Livewire::withQueryParams($query)->test(Live::class, ['slug' => $this->race->slug])->assertOk()->html();
            $this->assertStringContainsString('data-race-now="'.now()->getTimestampMs().'"', $html);
            $this->assertMatchesRegularExpression('/wire:ignore data-race-start="'.$start->getTimestampMs().'"[^>]*>5:00</', $html);
            $this->assertSame(1, substr_count($html, 'data-race-start='), 'คนที่ไม่มีเวลาออกตัวไม่มีนาฬิกา');
        }
    }
}
