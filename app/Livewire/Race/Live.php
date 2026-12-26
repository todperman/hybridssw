<?php

namespace App\Livewire\Race;

use App\Enums\RaceStatus;
use App\Models\Race;
use App\Models\RaceCategory;
use App\Support\RaceLiveBoard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * ผลสดของงานแข่ง (สาธารณะ) จากเวลาผ่านประตูที่ Race server ส่งเข้ามา รีเฟรชเองทุก 5 วินาที
 * ?screen=1 เป็นโหมดจอในสนาม: รูปและชื่อทีมตัวใหญ่ ทีละประเภท คนเปิดจอเลือกประเภทเอง ไม่วน
 * เลือกแล้วประเภทอยู่ในลิงก์ (&category=) เปิดหลายจอคนละประเภทได้ และรีเฟรชแล้วยังอยู่ประเภทเดิม
 */
class Live extends Component
{
    public string $slug;

    #[Url(as: 'category')]
    public ?int $category = null;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'screen')]
    public bool $screen = false;

    public ?int $open = null;

    public function mount(string $slug): void
    {
        $race = Race::where('slug', $slug)->firstOrFail();

        if ($race->status === RaceStatus::Draft) {
            abort_unless(Auth::user()?->role?->canAccessAdminPanel(), 404);
        }

        $this->slug = $slug;
    }

    public function chooseCategory(?int $id): void
    {
        $this->category = $id;
        $this->open = null;
    }

    public function toggle(int $entryId): void
    {
        $this->open = $this->open === $entryId ? null : $entryId;
    }

    public function render(): View
    {
        $race = Race::where('slug', $this->slug)->firstOrFail();
        // ก่อนวันแข่ง เวลาจากการซ้อมเห็นเฉพาะทีมงาน
        $rehearsal = $race->isRehearsing() && (bool) Auth::user()?->isBackOfficeStaff();
        $board = new RaceLiveBoard($race, rehearsal: $rehearsal);
        $categories = $race->categories()->reorder()->orderBy('sort_order')->orderBy('id')->where('is_active', true)->get();

        if ($this->screen) {
            $current = $categories->firstWhere('id', $this->category) ?? $this->screenCategory($race, $board, $categories);
            // จำไว้ในหน้า จอจึงไม่เปลี่ยนประเภทเองตอนรีเฟรชข้อมูล
            $this->category = $current?->id;
            $rows = $current ? $board->rowsFor($current->id) : collect();
            $podium = $rows->whereNotNull('rank')->take(3)->values();

            return view('livewire.race.live-screen', [
                'race' => $race,
                'board' => $board,
                'categories' => $categories,
                'current' => $current,
                'window' => $current ? $race->startWindow($current->id) : null,
                'counts' => $board->counts($current?->id),
                'podium' => $podium,
                'rest' => $rows->slice($podium->count())->values(),
                // คนละหนึ่งช่อง: จุดล่าสุดของแต่ละคน
                'latest' => $current ? $board->latest(60, $current->id)->unique(fn (array $p) => $p['entry']->id)->take(4)->values() : collect(),
                'rehearsal' => $rehearsal,
            ])->layout('layouts.race-monitor', ['title' => 'จอผลสด · '.$race->title()]);
        }

        $term = mb_strtolower(trim($this->search));
        $rows = $board->rowsFor($this->category)
            ->when($term !== '', fn ($rows) => $rows->filter(fn (array $r) => str_contains(mb_strtolower($r['bib'].' '.$r['entry']->bibLabel().' '.$r['entry']->displayName()), $term)))
            ->values();

        return view('livewire.race.live', [
            'race' => $race,
            'board' => $board,
            'categories' => $categories,
            'rows' => $rows,
            'rehearsal' => $rehearsal,
        ])->layout('layouts.race-monitor', ['title' => 'ผลสด · '.$race->title()]);
    }

    /**
     * ประเภทที่ขึ้นตอนเปิดจอโดยยังไม่ได้เลือก: ประเภทที่เพิ่งมีคนผ่านประตู ไม่มีก็ดูจากช่วงปล่อยตัวตอนนี้ ไม่มีอีกก็ประเภทแรก
     *
     * @param  Collection<int, RaceCategory>  $categories
     */
    protected function screenCategory(Race $race, RaceLiveBoard $board, Collection $categories): ?RaceCategory
    {
        $active = $board->latest(50)->first(fn (array $p) => $categories->contains('id', $p['entry']->race_category_id));

        if ($active) {
            return $categories->firstWhere('id', $active['entry']->race_category_id);
        }

        $clock = $board->now->format('H:i');
        $slot = $race->event_starts_at?->isSameDay($board->now)
            ? collect($race->scheduleRows())->first(fn (array $s) => $s['end'] && $s['start'] <= $clock && $clock < $s['end'] && $s['category_ids'])
            : null;

        return ($slot ? $categories->first(fn (RaceCategory $c) => in_array($c->id, $slot['category_ids'], true)) : null) ?? $categories->first();
    }
}
