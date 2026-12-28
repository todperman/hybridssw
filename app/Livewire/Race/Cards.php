<?php

namespace App\Livewire\Race;

use App\Enums\RaceEntryStatus;
use App\Exceptions\RaceCardConfirmation;
use App\Exceptions\RaceException;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCard;
use App\Models\RaceEntry;
use App\Rules\ThaiPhone;
use App\Services\Races\RaceCardService;
use App\Support\RaceCardStock;
use App\Support\RaceCourse;
use App\Support\RaceLiveBoard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * โต๊ะลงทะเบียนการ์ดจับเวลา (เจ้าหน้าที่หลังบ้านเท่านั้น)
 *
 * แจก: หาผู้แข่งจาก QR ในตั๋ว BIB ชื่อ หรือเบอร์ → ใส่เลขการ์ดทีละคน หรือแตะการ์ดที่วางบนเครื่องอ่านโต๊ะ
 *      การ์ดใช้วน: ใบของคนที่เข้าเส้นชัยแล้วลงให้คนใหม่ได้เลย ไม่ต้องกดรับคืนก่อน
 * คืน: ใส่เลขการ์ดหลังแข่ง ระบบบอกว่าเป็นของใครและเหลืออีกกี่ใบ
 * การ์ดทั้งหมด: พร้อมแจกกี่ใบ ต้องตามเก็บจากใคร และช่วงปล่อยตัวถัดไปต้องใช้กี่ใบ
 * ทำด้วยคีย์บอร์ดหรือเครื่องสแกนอย่างเดียวได้ทั้งขั้นตอน หลังลงครบเคอร์เซอร์กลับไปช่องค้นหาให้เอง
 */
class Cards extends Component
{
    public const LIST_LIMIT = 40;

    #[Locked]
    public string $slug;

    /** give = แจก · return = รับคืน · stock = การ์ดทั้งหมด */
    #[Url(as: 'mode', except: 'give')]
    public string $mode = 'give';

    /** missing = ยังไม่ครบ · done = ครบแล้ว · all */
    #[Url(as: 'show', except: 'missing')]
    public string $show = 'missing';

    public string $search = '';

    #[Url(as: 'entry', except: null)]
    public ?string $selected = null;

    /** @var array<int, string> เลขการ์ดที่กำลังพิมพ์ คีย์คือ id ผู้แข่ง */
    public array $minor = [];

    /** ผู้แข่งที่กำลังเปลี่ยนการ์ด */
    public ?int $changing = null;

    public string $returning = '';

    /** เวลาที่คนที่สองของทีมคู่เข้าเส้นชัย ใส่เองเมื่อการ์ดอ่านไม่ติด */
    public string $finishTime = '';

    /** @var array{tone: string, text: string}|null */
    public ?array $notice = null;

    /** @var array{action: string, minor: int, athlete: ?int, text: string, yes: string}|null สิ่งที่รอเจ้าหน้าที่ยืนยัน */
    #[Locked]
    public ?array $confirm = null;

    /** การ์ดที่กำลังดูประวัติในหน้าการ์ดทั้งหมด */
    public ?int $inspecting = null;

    /** เลขการ์ดที่มี เช่น 1-60 (null = ไม่ได้แก้อยู่) */
    public ?string $numbers = null;

    public function mount(string $slug): void
    {
        abort_unless(Monitor::allowed(Auth::user()), 403);
        Race::where('slug', $slug)->firstOrFail();

        $this->slug = $slug;
    }

    /** ตรวจทุกคำขอ เผื่อบัญชีถูกปิดหรือลดสิทธิ์ระหว่างเปิดหน้าค้างไว้ที่โต๊ะ */
    public function hydrate(): void
    {
        abort_unless(Monitor::allowed(Auth::user()), 403);
    }

    protected function race(): Race
    {
        return Race::where('slug', $this->slug)->firstOrFail();
    }

    /** @return Collection<int, RaceEntry> */
    protected function entries(Race $race): Collection
    {
        return $race->entries()->where('status', RaceEntryStatus::Confirmed->value)
            ->with(['category', 'athletes.cards' => fn ($q) => $q->real()->orderByDesc('id')])
            ->get()
            ->sortBy(fn (RaceEntry $e) => [$race->startWindow($e->race_category_id)['start'] ?? '99', $e->bib === null, (int) $e->bib, (string) $e->bib, $e->reference])
            ->values();
    }

    /** การ์ดที่ผู้แข่งคนนี้ถืออยู่ */
    public static function held(RaceAthlete $athlete): ?RaceCard
    {
        return $athlete->cards->first(fn (RaceCard $c) => $c->released_at === null);
    }

    /** การ์ดที่ถืออยู่ หรือใบล่าสุดที่คืนแล้ว (null = ยังไม่เคยได้) */
    public static function latest(RaceAthlete $athlete): ?RaceCard
    {
        return self::held($athlete) ?? $athlete->cards->first();
    }

    /** ทุกคนในใบได้การ์ดแล้ว คนที่แข่งเสร็จและคืนแล้วไม่ต้องกลับมารับใหม่ */
    protected static function complete(RaceEntry $e): bool
    {
        return $e->athletes->isNotEmpty() && $e->athletes->every(fn (RaceAthlete $a) => self::latest($a) !== null);
    }

    /** @return Collection<int, RaceEntry> */
    protected function find(Collection $entries, string $term): Collection
    {
        $term = mb_strtolower(trim($term));
        $phone = preg_match('/^[\d\s()+-]+$/', $term) ? ThaiPhone::digits($term) : '';

        return $entries->filter(fn (RaceEntry $e) => str_contains(mb_strtolower($e->reference.' '.$e->bibLabel().' '.$e->displayName().' '.$e->athletes->pluck('nickname')->implode(' ')), $term)
            || ($e->bib !== null && RaceEntry::bibKey($e->bib) === RaceEntry::bibKey($term))
            || (strlen($phone) >= 4 && $e->athletes->contains(fn (RaceAthlete $a) => str_contains((string) $a->phone, $phone))))->values();
    }

    public function setMode(string $mode): void
    {
        $this->mode = in_array($mode, ['return', 'stock'], true) ? $mode : 'give';
        $this->reset('search', 'selected', 'minor', 'changing', 'returning', 'notice', 'confirm', 'inspecting', 'numbers');
        $this->dispatch($this->mode === 'return' ? 'focus-return' : 'focus-search');
    }

    public function filter(string $show): void
    {
        $this->show = in_array($show, ['missing', 'done', 'all'], true) ? $show : 'missing';
    }

    /** กด Enter หรือเครื่องสแกนยิง QR: เปิดใบที่ตรงพอดีหรือเหลือใบเดียว */
    public function submitSearch(): void
    {
        $term = trim($this->search);

        if ($term === '') {
            return;
        }

        $entries = $this->entries($this->race());
        $exact = $entries->first(fn (RaceEntry $e) => strcasecmp($e->reference, $term) === 0)
            ?? $entries->first(fn (RaceEntry $e) => $e->bib !== null && RaceEntry::bibKey($e->bib) === RaceEntry::bibKey($term));
        $found = $this->find($entries, $term);
        $entry = $exact ?? ($found->count() === 1 ? $found->first() : null);

        if ($entry) {
            $this->choose($entry->reference);

            return;
        }

        $this->notice = ['tone' => 'warning', 'text' => $found->isEmpty()
            ? 'ไม่พบ "'.$term.'" ในใบสมัครที่ชำระแล้ว'
            : 'พบ '.$found->count().' ใบ เลือกจากรายการด้านล่าง'];
    }

    public function choose(string $reference): void
    {
        $entry = $this->entries($this->race())->firstWhere('reference', $reference);

        if (! $entry) {
            return;
        }

        $this->reset('search', 'minor', 'changing', 'notice', 'finishTime', 'confirm');
        $this->selected = $entry->reference;
        $this->dispatch('focus-card');
    }

    public function clear(): void
    {
        $this->reset('search', 'selected', 'minor', 'changing', 'notice', 'finishTime', 'confirm');
        $this->dispatch('focus-search');
    }

    /** ผู้แข่งในใบที่เปิดอยู่เท่านั้น */
    protected function athlete(int $id): RaceAthlete
    {
        return RaceAthlete::whereKey($id)
            ->whereHas('entry', fn ($q) => $q->where('reference', $this->selected)->where('race_id', $this->race()->id))
            ->firstOrFail();
    }

    public function register(int $athleteId, ?int $nearby = null): void
    {
        $this->confirm = null;
        $typed = trim((string) ($nearby ?? $this->minor[$athleteId] ?? ''));

        if (! ctype_digit($typed)) {
            $this->notice = ['tone' => 'warning', 'text' => $typed === '' ? 'ใส่เลขการ์ดก่อน' : 'เลขการ์ดเป็นตัวเลขเท่านั้น'];
            $this->dispatch('focus-card');

            return;
        }

        $this->give($athleteId, (int) $typed);
    }

    protected function give(int $athleteId, int $minor, bool $confirmed = false): void
    {
        $athlete = $this->athlete($athleteId);
        $previous = $this->race()->cards()->held()->where('minor', $minor)->where('race_entry_id', '!=', $athlete->race_entry_id)->with('athlete')->first();

        try {
            $card = app(RaceCardService::class)->register($athlete, $minor, Auth::user(), $confirmed);
        } catch (RaceCardConfirmation $e) {
            $this->ask('give', $minor, $athleteId, $e);

            return;
        } catch (RaceException $e) {
            $this->notice = ['tone' => 'critical', 'text' => $e->getMessage()];
            $this->dispatch('focus-card');

            return;
        }

        $this->reset('minor', 'changing');
        $this->notice = ['tone' => 'ok', 'text' => 'การ์ด '.$card->minor.' เป็นของ '.$athlete->fullName().' แล้ว'.($previous ? ' รับต่อจาก '.$previous->athlete->fullName() : '')];
        $entry = $this->entries($this->race())->firstWhere('reference', $this->selected);

        if ($entry && $entry->athletes->contains(fn (RaceAthlete $a) => $a->id !== $athlete->id && self::held($a)?->minor === $card->minor)) {
            $this->notice = ['tone' => 'warning', 'text' => 'การ์ดสองใบของทีมนี้เป็นเลข '.$card->minor.' เหมือนกัน ระบบแยกไม่ออกว่าใครเข้าเส้นชัย จะหยุดเวลาที่คนแรก ถ้ามีการ์ดเลขอื่น ให้เปลี่ยนใบใดใบหนึ่ง'];
        }

        $this->dispatch($entry && self::complete($entry) ? 'focus-search' : 'focus-card');
    }

    protected function ask(string $action, int $minor, ?int $athleteId, RaceCardConfirmation $e): void
    {
        $this->notice = null;
        $this->confirm = ['action' => $action, 'minor' => $minor, 'athlete' => $athleteId, 'text' => $e->getMessage(), 'yes' => $e->yes];
    }

    public function confirmYes(): void
    {
        $c = $this->confirm;
        $this->confirm = null;

        match ($c['action'] ?? null) {
            'give' => $this->give($c['athlete'], $c['minor'], confirmed: true),
            'return' => $this->takeBack($c['minor'], confirmed: true),
            default => null,
        };
    }

    /** เลขผิด: ล้างช่องแล้วให้พิมพ์ใหม่ */
    public function confirmNo(): void
    {
        $this->reset('confirm', 'minor', 'returning');
        $this->dispatch($this->mode === 'return' ? 'focus-return' : 'focus-card');
    }

    /** การ์ดที่ใช้ต่อแต่ลงทะเบียนหลังออกตัว: เลือกเวลาออกตัว หรือ null = เวลานั้นไม่ใช่ของคนนี้ */
    public function countFrom(int $cardId, ?int $startMs = null): void
    {
        $card = $this->race()->cards()->held()->whereKey($cardId)->whereHas('entry', fn ($q) => $q->where('reference', $this->selected))->firstOrFail();

        try {
            $card = app(RaceCardService::class)->countFrom($card, $startMs, Auth::user());
            $this->notice = ['tone' => 'ok', 'text' => $startMs === null
                ? 'นับเวลาของการ์ด '.$card->minor.' ตั้งแต่ลงทะเบียน '.$card->registered_at->format('H:i').' น.'
                : 'นับเวลาออกตัวของการ์ด '.$card->minor.' เป็น '.$card->counts_from_at->format('H:i:s').' น. แล้ว'];
        } catch (RaceException $e) {
            $this->notice = ['tone' => 'critical', 'text' => $e->getMessage()];
        }
    }

    public function change(int $athleteId): void
    {
        $this->changing = $this->changing === $athleteId ? null : $athleteId;
        $this->reset('minor', 'notice', 'confirm');
        $this->dispatch('focus-card');
    }

    /** ลงผิดคน: เอาการ์ดออก เวลาที่อ่านไว้ไม่นับเป็นของคนนี้ */
    public function undo(int $athleteId): void
    {
        $athlete = $this->athlete($athleteId);

        if ($card = $athlete->cards()->held()->first()) {
            app(RaceCardService::class)->release($card, Auth::user(), RaceCard::MISTAKE);
            $this->notice = ['tone' => 'ok', 'text' => 'เอาการ์ด '.$card->minor.' ออกจาก '.$athlete->fullName().' แล้ว'];
        }

        $this->reset('minor', 'changing');
        $this->dispatch('focus-card');
    }

    public function saveFinishTime(bool $clear = false): void
    {
        $entry = $this->race()->entries()->where('status', RaceEntryStatus::Confirmed->value)->where('reference', $this->selected)->firstOrFail();

        try {
            $at = app(RaceCardService::class)->recordFinish($entry, $clear ? '' : ($this->finishTime ?: '-'), Auth::user());
            $this->finishTime = '';
            $this->notice = ['tone' => 'ok', 'text' => $at ? 'บันทึกเวลาเข้าเส้นชัยเป็น '.$at->format('H:i:s').' น. แล้ว' : 'เอาเวลาที่ใส่เองออกแล้ว'];
        } catch (RaceException $e) {
            $this->notice = ['tone' => 'critical', 'text' => $e->getMessage()];
        }
    }

    public function checkIn(): void
    {
        $entry = $this->race()->entries()->where('status', RaceEntryStatus::Confirmed->value)->where('reference', $this->selected)->firstOrFail();
        $entry->update(['checked_in_at' => $entry->checked_in_at ? null : now()]);
        $this->notice = ['tone' => 'ok', 'text' => $entry->checked_in_at ? 'เช็กอิน '.$entry->displayName().' แล้ว' : 'ยกเลิกเช็กอินแล้ว'];
    }

    public function issueBibs(): void
    {
        $count = app(RaceCardService::class)->issueBibs($this->race(), Auth::user());
        $this->notice = ['tone' => 'ok', 'text' => $count ? 'ออก BIB ให้ '.$count.' ใบแล้ว' : 'ทุกใบมี BIB แล้ว'];
    }

    public function returnCard(): void
    {
        $typed = trim($this->returning);
        $this->returning = '';
        $this->confirm = null;
        $this->dispatch('focus-return');

        if (! ctype_digit($typed)) {
            $this->notice = ['tone' => 'warning', 'text' => 'ใส่เลขการ์ดที่คืน'];

            return;
        }

        $this->takeBack((int) $typed);
    }

    protected function takeBack(int $minor, bool $confirmed = false): void
    {
        try {
            $card = app(RaceCardService::class)->returnByMinor($this->race(), $minor, Auth::user(), $confirmed);
            $this->notice = ['tone' => 'ok', 'text' => 'รับคืนการ์ด '.$card->minor.' ของ '.$card->athlete->fullName().' แล้ว แจกต่อได้เลย'];
        } catch (RaceCardConfirmation $e) {
            $this->ask('return', $minor, null, $e);
        } catch (RaceException $e) {
            $this->notice = ['tone' => 'critical', 'text' => $e->getMessage()];
        }

        $this->dispatch('focus-return');
    }

    /** คืนผิดใบ: ให้คนเดิมถือต่อ */
    public function reopen(int $cardId): void
    {
        try {
            $card = app(RaceCardService::class)->reopen($this->race()->cards()->findOrFail($cardId), Auth::user());
            $this->notice = ['tone' => 'ok', 'text' => 'การ์ด '.$card->minor.' กลับเป็นของ '.$card->athlete->fullName().' แล้ว เวลานับต่อเนื่อง'];
        } catch (RaceException $e) {
            $this->notice = ['tone' => 'critical', 'text' => $e->getMessage()];
        }

        $this->dispatch('focus-return');
    }

    public function inspect(int $minor): void
    {
        $this->inspecting = $this->inspecting === $minor ? null : $minor;
    }

    public function editNumbers(): void
    {
        $this->numbers = $this->numbers === null ? (string) $this->race()->card_numbers : null;
        $this->notice = null;
    }

    public function saveNumbers(): void
    {
        try {
            $count = app(RaceCardService::class)->setNumbers($this->race(), (string) $this->numbers, Auth::user());
            $this->notice = ['tone' => 'ok', 'text' => $count ? 'ตั้งชุดการ์ดของงานเป็น '.number_format($count).' ใบแล้ว' : 'ยกเลิกชุดการ์ดที่ตั้งไว้แล้ว'];
            $this->numbers = null;
        } catch (RaceException $e) {
            $this->notice = ['tone' => 'critical', 'text' => $e->getMessage()];
        }
    }

    public function render(RaceCardService $service): View
    {
        $race = $this->race();
        $entries = $this->entries($race);
        $entry = $this->selected ? $entries->firstWhere('reference', $this->selected) : null;
        $athletes = $entries->flatMap->athletes;
        $term = trim($this->search);
        $list = $term !== '' ? $this->find($entries, $term) : match ($this->show) {
            'done' => $entries->filter(self::complete(...))->values(),
            'all' => $entries,
            default => $entries->reject(self::complete(...))->values(),
        };
        $desk = $this->mode === 'give' && $race->readers()->where('checkpoint', RaceCourse::DESK)->exists();
        $board = new RaceLiveBoard($race, rehearsal: true);
        $stock = RaceCardStock::build($race, $board);
        $loose = array_column($stock->groups[RaceCardStock::LOOSE], 'minor');
        $outstanding = $this->mode === 'return' ? $race->cards()->held()->with('entry', 'athlete')->orderBy('minor')->get()
            ->map(fn (RaceCard $c) => ['card' => $c, 'state' => $board->cardState($c), 'loose' => in_array($c->minor, $loose, true)]) : collect();

        return view('livewire.race.cards', [
            'race' => $race,
            'entry' => $entry,
            'list' => $list->take(self::LIST_LIMIT),
            'listTotal' => $list->count(),
            'missingEntries' => $entries->reject(self::complete(...))->count(),
            'doneEntries' => $entries->filter(self::complete(...))->count(),
            'people' => $athletes->count(),
            'servedPeople' => $athletes->filter(fn (RaceAthlete $a) => self::latest($a) !== null)->count(),
            'noBib' => $entries->filter(fn (RaceEntry $e) => blank($e->bib))->count(),
            'desk' => $desk,
            'stock' => $stock,
            'board' => $board,
            'run' => $run = $this->mode === 'give' && $entry ? $board->rows()->first(fn (array $r) => $r['entry']->id === $entry->id) : null,
            'partner' => $run['partner'] ?? null,
            'handovers' => $this->mode === 'give' && $entry ? $board->handovers()->filter(fn (array $h) => $h['next']?->id === $entry->id)->values() : collect(),
            'nearby' => $desk && $entry ? $service->nearby($race, board: $board) : collect(),
            // คนที่เข้าเส้นชัยแล้วมาก่อน เรียงตามเวลาเข้า จะได้ตามเก็บการ์ดมาแจกต่อ
            'toCollect' => $outstanding->where('state.done', true)->sortBy(fn (array $o) => $o['state']['at']?->getTimestamp() ?? 0)->values(),
            'stillOut' => $outstanding->where('state.done', false)->values(),
            // แถวล่าสุดของการ์ดแต่ละใบ แถวเก่ากว่านั้นส่งต่อไปแล้ว ย้อนการคืนไม่ได้
            'lastTurns' => $this->mode === 'return' ? $race->cards()->real()->selectRaw('max(id) as id')->groupBy('minor')->pluck('id')->flip() : collect(),
            'history' => $this->mode === 'stock' && $this->inspecting ? $race->cards()->real()->where('minor', $this->inspecting)->with('entry', 'athlete')->orderByDesc('id')->get() : collect(),
            'returned' => $this->mode === 'return' ? $race->cards()->where('release_reason', RaceCard::RETURNED)->with('entry', 'athlete')->latest('released_at')->latest('id')->limit(8)->get() : collect(),
        ])->layout('layouts.race-desk', ['title' => 'ลงทะเบียนการ์ด · '.$race->title(), 'race' => $race]);
    }
}
