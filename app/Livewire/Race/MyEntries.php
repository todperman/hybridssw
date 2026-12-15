<?php

namespace App\Livewire\Race;

use App\Models\Race;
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

        return view('livewire.race.my-entries', [
            'entries' => $entries,
            'current' => $current && $current->isOpen() ? $current : null,
            'racing' => $current ? $current->athleteEntryFor($user) : null,
        ])->layout('layouts.race', ['title' => 'งานแข่งของฉัน', 'noindex' => true]);
    }
}
