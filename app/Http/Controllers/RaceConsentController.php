<?php

namespace App\Http\Controllers;

use App\Models\RaceConsent;
use App\Models\RaceEntry;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;

/**
 * หน้าพิมพ์แบบรับทราบความเสี่ยงที่เซ็นแล้ว (A4 พิมพ์หรือบันทึกเป็น PDF จากเบราว์เซอร์)
 * เปิดได้เฉพาะผู้สมัคร ผู้แข่งในใบ และทีมงานหลังบ้าน
 */
class RaceConsentController extends Controller
{
    /** แบบที่ใช้อยู่ของทุกคนในใบสมัคร */
    public function entry(string $reference): View
    {
        $entry = RaceEntry::where('reference', $reference)->with('race', 'category', 'athletes.consents')->firstOrFail();
        $staff = $this->authorize($entry);

        $consents = $entry->athletes->sortBy('position')
            ->map(fn ($a) => $a->currentConsent())
            ->filter()
            ->values();

        abort_if($consents->isEmpty(), 404);

        return view('race.consent-print', ['entry' => $entry, 'race' => $entry->race, 'consents' => $consents, 'staff' => $staff]);
    }

    /** แบบหนึ่งใบตามเลขอ้างอิง (รวมใบที่ถูกยกเลิกแล้ว แสดงว่ายกเลิก) */
    public function show(string $reference): View
    {
        $consent = RaceConsent::where('reference', $reference)->with('entry.race', 'entry.category', 'revoker')->firstOrFail();
        $staff = $this->authorize($consent->entry);

        return view('race.consent-print', ['entry' => $consent->entry, 'race' => $consent->entry->race, 'consents' => collect([$consent]), 'staff' => $staff]);
    }

    /** @return bool เป็นทีมงานหลังบ้าน (เห็นข้อมูลตรวจสอบเต็ม) */
    protected function authorize(RaceEntry $entry): bool
    {
        /** @var User $user */
        $user = Auth::user();
        $staff = (bool) $user->role?->canAccessAdminPanel();

        abort_unless($staff || $entry->isVisibleTo($user), 404);

        return $staff;
    }
}
