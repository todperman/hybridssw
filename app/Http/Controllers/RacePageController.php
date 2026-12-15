<?php

namespace App\Http\Controllers;

use App\Enums\RaceStatus;
use App\Models\Race;
use App\Models\RaceCategory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * หน้าสาธารณะของงานแข่ง: หน้าโปรโมต และกติกาฉบับเต็ม
 * งานที่ยังเป็นร่างเปิดได้เฉพาะทีมงานหลังบ้าน (ดูตัวอย่างก่อนประกาศ)
 */
class RacePageController extends Controller
{
    public function current(): RedirectResponse|View
    {
        $race = Race::current();

        return $race ? redirect()->route('race.show', $race->slug) : view('race.none');
    }

    public function show(string $slug): View
    {
        $race = $this->find($slug);
        $categories = $race->categories()->where('is_active', true)->get();

        $cards = $categories->map(fn (RaceCategory $c) => [
            'category' => $c,
            'price' => $c->currentPrice(),
            'remaining' => $c->spotsLeft(),
        ]);

        return view('race.show', [
            'race' => $race,
            'cards' => $cards,
            'weightColumns' => $this->weightColumns($categories),
            'myEntry' => Auth::user() ? $race->activeEntryFor(Auth::user()) : null,
            // ราคาเริ่มต้นต่อคน ไม่นับประเภทฟรี แล้วบอกแยกว่ามีประเภทฟรี เช่น เด็กฟรี
            'fromPrice' => $cards->filter(fn ($c) => $c['price']['price'] > 0)->min(fn ($c) => $c['category']->perPerson($c['price']['price'])),
            // ราคาเต็มขีดฆ่าของประเภทที่ราคาเริ่มต้นต่ำสุด (เช่น คู่ ฿600 เหลือ ฿390)
            'fromWas' => $cards->filter(fn ($c) => $c['price']['price'] > 0)
                ->sortBy(fn ($c) => $c['category']->perPerson($c['price']['price']))
                ->map(fn ($c) => $c['price']['was'] ? $c['category']->perPerson($c['price']['was']) : null)
                ->first(),
            'freeLabel' => $this->freeLabel($cards),
            // จำนวนรับรวมและที่เหลือไม่แสดงหน้าเว็บ (เจ้าของงานให้ซ่อนไว้หลังบ้าน 15 ธ.ค. 2569) ประเภทที่เต็มขึ้นว่า "เต็มแล้ว"
        ]);
    }

    public function rules(string $slug): View
    {
        $race = $this->find($slug);
        $categories = $race->categories()->where('is_active', true)->get();

        return view('race.rules', [
            'race' => $race,
            'weightColumns' => $this->weightColumns($categories),
        ]);
    }

    protected function find(string $slug): Race
    {
        $race = Race::where('slug', $slug)->firstOrFail();

        if ($race->status === RaceStatus::Draft) {
            abort_unless(Auth::user()?->role?->canAccessAdminPanel(), 404);
        }

        return $race;
    }

    /** ป้ายประเภทฟรีสำหรับต่อท้ายราคาเริ่มต้น: ประเภทเด็กทั้งหมดฟรี = "เด็กฟรี" นอกนั้นเรียกชื่อประเภท */
    protected function freeLabel($cards): ?string
    {
        $free = $cards->filter(fn ($c) => $c['price']['price'] <= 0)->map(fn ($c) => $c['category']);

        if ($free->isEmpty()) {
            return null;
        }

        $youth = $cards->map(fn ($c) => $c['category'])->filter(fn (RaceCategory $c) => $c->requiresGuardian());

        return $youth->isNotEmpty() && $free->every(fn (RaceCategory $c) => $c->requiresGuardian()) && $free->count() === $youth->count()
            ? 'เด็กฟรี'
            : $free->pluck('name')->implode(', ').' ฟรี';
    }

    /**
     * คอลัมน์ของตารางน้ำหนัก: รวมประเภทที่ใช้น้ำหนักเหมือนกันเป็นคอลัมน์เดียว (เช่น เดี่ยวชาย + คู่ชาย)
     *
     * @return array<int, array{label: string, weights: array<string, string>}>
     */
    protected function weightColumns($categories): array
    {
        return $categories
            // ไม่ประกาศกติกาและน้ำหนักของประเภทเด็ก (เจ้าของงาน 15 ธ.ค. 2569) น้ำหนักยังตั้งไว้ในหลังบ้าน
            ->filter(fn (RaceCategory $c) => filled($c->weights) && ! $c->requiresGuardian())
            ->groupBy(fn (RaceCategory $c) => json_encode($c->weights))
            ->map(fn ($group) => [
                'label' => $group->pluck('name')->implode(' · '),
                'weights' => $group->first()->weights,
            ])
            ->values()
            ->all();
    }
}
