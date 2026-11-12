<?php

namespace App\Http\Controllers;

use App\Models\ScheduleTemplate;
use App\Support\SiteInfo;
use Illuminate\View\View;

/**
 * หน้าสาธารณะ (ไม่ต้องล็อกอิน): บริการและราคา ติดต่อ และนโยบาย
 * ตอบข้อกำหนดของผู้ให้บริการรับชำระเงินว่าเว็บต้องแสดงข้อมูลติดต่อ บริการ ราคาเป็นบาท ขั้นตอนชำระ และนโยบาย
 */
class PublicPageController extends Controller
{
    public function services(): View
    {
        $branch = SiteInfo::branch();
        $table = $branch?->priceTable();
        $max = max(1, (int) ($branch?->max_trainees ?? 5));

        $prices = $table ? collect(range(1, $max))->map(fn (int $n) => [
            'people' => $n,
            'with' => $table->perHour($n, true),
            'without' => $table->perHour($n, false),
        ])->all() : [];

        return view('public.services', [
            'branch' => $branch,
            'prices' => $prices,
            'extraWith' => $table?->table['with_trainer']['extra_per_person'] ?? 0,
            'extraWithout' => $table?->table['without_trainer']['extra_per_person'] ?? 0,
            'hours' => $this->openingHours($branch),
            'methods' => SiteInfo::paymentMethods(),
            'contact' => SiteInfo::contact(),
            'holdMinutes' => (int) config('gym.reservation.hold_minutes', 30),
        ]);
    }

    public function contact(): View
    {
        $branch = SiteInfo::branch();

        return view('public.contact', [
            'contact' => SiteInfo::contact(),
            'branch' => $branch,
            'hours' => $this->openingHours($branch),
        ]);
    }

    public function policy(string $key): View
    {
        abort_unless(array_key_exists($key, SiteInfo::POLICIES), 404);

        return view('public.policy', [
            'key' => $key,
            'title' => SiteInfo::POLICIES[$key],
            'html' => SiteInfo::policyHtml($key),
            'contact' => SiteInfo::contact(),
        ]);
    }

    /** เวลาเปิดตามตารางปกติ จันทร์ → อาทิตย์ แต่ละวันอาจมีหลายช่วง */
    protected function openingHours($branch): array
    {
        if (! $branch) {
            return [];
        }

        $templates = $branch->scheduleTemplates()->active()->get()
            ->filter(fn ($t) => (! $t->effective_from || $t->effective_from->lte(today())) && (! $t->effective_until || $t->effective_until->gte(today())));

        $rows = [];

        foreach ([1, 2, 3, 4, 5, 6, 0] as $dow) {
            $ranges = $templates->where('day_of_week', $dow)->sortBy('start_time')
                ->map(fn ($t) => substr((string) $t->start_time, 0, 5).'–'.substr((string) $t->end_time, 0, 5))
                ->unique()->values()->all();
            $rows[] = ['day' => ScheduleTemplate::DAY_NAMES[$dow], 'ranges' => $ranges];
        }

        return $rows;
    }
}
