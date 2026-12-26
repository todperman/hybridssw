<?php

namespace App\Livewire\Race;

use App\Models\Race;
use App\Models\User;
use App\Support\RaceLiveBoard;
use App\Support\RaceMonitor;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Component;

/**
 * แดชบอร์ดติดตามงานแข่งของทีมจัดงาน: ที่ที่ขายแล้ว เงิน แนวโน้ม งานค้าง และการเช็กอินวันแข่ง
 * เปิดได้เฉพาะบัญชีที่เข้าหลังบ้านได้ (เห็นข้อมูลชุดเดียวกับหน้าใบสมัครในหลังบ้าน)
 * รีเฟรชเองทุก 30 วินาที เปิดค้างไว้บนจอในห้องควบคุมได้
 */
class Monitor extends Component
{
    public string $slug;

    public static function allowed(?User $user): bool
    {
        return $user !== null && $user->is_active && (bool) $user->role?->canAccessAdminPanel();
    }

    public function mount(string $slug): void
    {
        abort_unless(self::allowed(Auth::user()), 403);

        $this->slug = $slug;
    }

    public function render(): View
    {
        // ตรวจทุกครั้งที่รีเฟรช เผื่อบัญชีถูกปิดหรือถูกลดสิทธิ์ระหว่างเปิดจอค้างไว้
        abort_unless(self::allowed(Auth::user()), 403);

        $race = Race::where('slug', $this->slug)->firstOrFail();
        $m = new RaceMonitor($race);
        // ส่วนระบบจับเวลา: แสดงเมื่อสร้างโทเคนแล้ว มีเวลาผ่านประตูเข้ามา หรือถึงวันแข่ง
        $timing = $race->timingTokens()->exists() || $race->passings()->exists() || $m->phase() !== RaceMonitor::PHASE_REGISTRATION;

        return view('livewire.race.monitor', [
            'race' => $race,
            'm' => $m,
            'board' => $timing ? new RaceLiveBoard($race, rehearsal: true) : null,
        ])->layout('layouts.race-monitor', [
            'title' => 'แดชบอร์ด · '.$race->title(),
        ]);
    }
}
