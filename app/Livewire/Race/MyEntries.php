<?php

namespace App\Livewire\Race;

use App\Models\Race;
use App\Models\RaceApplication;
use App\Models\RaceEntry;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/** ใบสมัครทั้งหมดของบัญชีนี้ ทั้งที่สมัครเอง สมัครให้คนอื่น และที่มีคนสมัครให้ ทุกครั้งของงานแข่ง */
class MyEntries extends Component
{
    public function render()
    {
        $user = Auth::user();

        $entries = RaceEntry::query()
            ->where(fn ($q) => $q->where('user_id', $user->id)->orWhereHas('athletes', fn ($a) => $a->where('user_id', $user->id)))
            ->with(['race', 'category', 'athletes.consents'])
            ->latest('id')
            ->get();

        $current = Race::current();

        // ใบสมัครช่างภาพ/ร้านค้าของบัญชีนี้
        $applications = RaceApplication::where('user_id', $user->id)->with('race')->latest('id')->get();

        return view('livewire.race.my-entries', [
            'entries' => $entries,
            'applications' => $applications,
            'current' => $current && $current->isOpen() ? $current : null,
            // ลงครบทั้งเดี่ยวและคู่แล้ว ปุ่มด้านบนจึงเป็น "สมัครให้คนอื่น" ยังลงได้อีกแบบเป็น "สมัครเพิ่ม"
            'racing' => $current ? $current->athleteEntryFor($user) : null,
            'racingBoth' => $current && $current->athleteEntryFor($user, team: true) && $current->athleteEntryFor($user, team: false),
        ])->layout('layouts.race', ['title' => 'งานแข่งของฉัน', 'noindex' => true]);
    }
}
