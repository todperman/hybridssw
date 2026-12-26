<?php

namespace App\Livewire\Race;

use App\Enums\RaceEntryStatus;
use App\Exceptions\RaceException;
use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCard;
use App\Models\RaceEntry;
use App\Rules\ThaiPhone;
use App\Services\Races\RaceCardService;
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
 * คืน: ใส่เลขการ์ดหลังแข่ง ระบบบอกว่าเป็นของใครและเหลืออีกกี่ใบ
 * ทำด้วยคีย์บอร์ดหรือเครื่องสแกนอย่างเดียวได้ทั้งขั้นตอน หลังลงครบเคอร์เซอร์กลับไปช่องค้นหาให้เอง
 */
class Cards extends Component
{
    public const LIST_LIMIT = 40;

    #[Locked]
    public string $slug;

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
    public string $partnerTime = '';

    /** @var array{tone: string, text: string}|null */
    public ?array $notice = null;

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
            ->with(['category', 'athletes.cards' => fn ($q) => $q->whereNull('released_at')])
            ->get()
            ->sortBy(fn (RaceEntry $e) => [$e->bib === null, (int) $e->bib, (string) $e->bib, $e->reference])
            ->values();
    }

    /** การ์ดที่ผู้แข่งคนนี้ถืออยู่ (จาก entries() ที่โหลดเฉพาะใบที่ยังไม่คืน) */
    public static function held(RaceAthlete $athlete): ?RaceCard
    {
        return $athlete->cards->first();
    }

    protected static function complete(RaceEntry $e): bool
    {
        return $e->athletes->isNotEmpty() && $e->athletes->every(fn (RaceAthlete $a) => self::held($a) !== null);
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
        $this->mode = $mode === 'return' ? 'return' : 'give';
        $this->reset('search', 'selected', 'minor', 'changing', 'returning', 'notice');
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

        $this->reset('search', 'minor', 'changing', 'notice', 'partnerTime');
        $this->selected = $entry->reference;
        $this->dispatch('focus-card');
    }

    public function clear(): void
    {
        $this->reset('search', 'selected', 'minor', 'changing', 'notice', 'partnerTime');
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
        $typed = trim((string) ($nearby ?? $this->minor[$athleteId] ?? ''));

        if (! ctype_digit($typed)) {
            $this->notice = ['tone' => 'warning', 'text' => $typed === '' ? 'ใส่เลขการ์ดก่อน' : 'เลขการ์ดเป็นตัวเลขเท่านั้น'];
            $this->dispatch('focus-card');

            return;
        }

        $athlete = $this->athlete($athleteId);

        try {
            $card = app(RaceCardService::class)->register($athlete, (int) $typed, Auth::user());
        } catch (RaceException $e) {
            $this->notice = ['tone' => 'critical', 'text' => $e->getMessage()];
            $this->dispatch('focus-card');

            return;
        }

        $this->reset('minor', 'changing');
        $this->notice = ['tone' => 'ok', 'text' => 'การ์ด '.$card->minor.' เป็นของ '.$athlete->fullName().' แล้ว'];
        $entry = $this->entries($this->race())->firstWhere('reference', $this->selected);

        if ($entry && $entry->athletes->contains(fn (RaceAthlete $a) => $a->id !== $athlete->id && self::held($a)?->minor === $card->minor)) {
            $this->notice = ['tone' => 'warning', 'text' => 'การ์ดสองใบของทีมนี้เป็นเลข '.$card->minor.' เหมือนกัน ระบบแยกไม่ออกว่าใครเข้าเส้นชัย จะหยุดเวลาที่คนแรก ถ้ามีการ์ดเลขอื่น ให้เปลี่ยนใบใดใบหนึ่ง'];
        }

        $this->dispatch($entry && self::complete($entry) ? 'focus-search' : 'focus-card');
    }

    public function change(int $athleteId): void
    {
        $this->changing = $this->changing === $athleteId ? null : $athleteId;
        $this->reset('minor', 'notice');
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

    public function savePartnerTime(): void
    {
        $entry = $this->race()->entries()->where('status', RaceEntryStatus::Confirmed->value)->where('reference', $this->selected)->firstOrFail();

        try {
            $at = app(RaceCardService::class)->recordPartnerFinish($entry, $this->partnerTime, Auth::user());
            $this->partnerTime = '';
            $this->notice = ['tone' => 'ok', 'text' => 'บันทึกเวลาเข้าเส้นชัยของทีมเป็น '.$at->format('H:i:s').' น. แล้ว'];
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
        $this->dispatch('focus-return');

        if (! ctype_digit($typed)) {
            $this->notice = ['tone' => 'warning', 'text' => 'ใส่เลขการ์ดที่คืน'];

            return;
        }

        try {
            $card = app(RaceCardService::class)->returnByMinor($this->race(), (int) $typed, Auth::user());
            $this->notice = ['tone' => 'ok', 'text' => 'รับคืนการ์ด '.$card->minor.' ของ '.$card->athlete->fullName().' แล้ว'];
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

        return view('livewire.race.cards', [
            'race' => $race,
            'entry' => $entry,
            'list' => $list->take(self::LIST_LIMIT),
            'listTotal' => $list->count(),
            'missingEntries' => $entries->reject(self::complete(...))->count(),
            'doneEntries' => $entries->filter(self::complete(...))->count(),
            'people' => $athletes->count(),
            'heldPeople' => $athletes->filter(fn (RaceAthlete $a) => self::held($a) !== null)->count(),
            'noBib' => $entries->filter(fn (RaceEntry $e) => blank($e->bib))->count(),
            'desk' => $desk,
            'partner' => $this->mode === 'give' && $entry && $entry->athletes->count() > 1 && $race->passings()->exists()
                ? (new RaceLiveBoard($race, rehearsal: true))->rows()->first(fn (array $r) => $r['entry']->id === $entry->id)['partner'] ?? null
                : null,
            'nearby' => $desk && $entry ? $service->nearby($race) : collect(),
            'outstanding' => $this->mode === 'return' ? $race->cards()->held()->with('entry', 'athlete')->orderBy('minor')->get() : collect(),
            'returned' => $this->mode === 'return' ? $race->cards()->where('release_reason', RaceCard::RETURNED)->with('entry', 'athlete')->latest('released_at')->latest('id')->limit(8)->get() : collect(),
        ])->layout('layouts.race-desk', ['title' => 'ลงทะเบียนการ์ด · '.$race->title(), 'race' => $race]);
    }
}
