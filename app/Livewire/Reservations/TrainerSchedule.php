<?php

namespace App\Livewire\Reservations;

use App\Models\Branch;
use App\Services\Reservations\TrainerAvailabilityGrid;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * ตาราง Trainer สำหรับสมาชิก: เลือกวัน ดู Trainer แต่ละคนว่างชั่วโมงไหน แตะชั่วโมงว่างแล้วไปจองพร้อม Trainer คนนั้น
 * แสดงเฉพาะ "จองได้ / ไม่ว่าง" ไม่บอกว่าไม่ว่างเพราะงานของใครหรือลา
 */
class TrainerSchedule extends Component
{
    #[Url(as: 'd')]
    public string $date = '';

    #[Url(as: 'free')]
    public bool $onlyFree = false;

    /** ชั่วโมงที่แตะไว้เพื่อเลือกจำนวนชั่วโมง ['trainer' => id, 'time' => 'H:i'] */
    public ?array $picked = null;

    public function mount(): void
    {
        abort_unless(auth()->user()?->member, 403);

        $this->date = $this->clampDate($this->date) ?? CarbonImmutable::today()->toDateString();
    }

    #[Computed]
    public function branch(): Branch
    {
        return auth()->user()->member->branch;
    }

    #[Computed]
    public function lastDay(): CarbonImmutable
    {
        return CarbonImmutable::today()->addDays(max(0, (int) $this->branch->booking_window_days));
    }

    #[Computed]
    public function strip(): array
    {
        $days = min(14, CarbonImmutable::today()->diffInDays($this->lastDay) + 1);

        return app(TrainerAvailabilityGrid::class)->memberStrip($this->branch, CarbonImmutable::today(), (int) $days);
    }

    #[Computed]
    public function trainers(): array
    {
        $rows = app(TrainerAvailabilityGrid::class)->memberDay($this->branch, CarbonImmutable::parse($this->date), auth()->user());

        return $this->onlyFree ? array_values(array_filter($rows, fn ($r) => $r['free'] > 0)) : $rows;
    }

    public function selectDay(string $date): void
    {
        if ($valid = $this->clampDate($date)) {
            $this->date = $valid;
            $this->picked = null;
            unset($this->trainers);
        }
    }

    public function updatedOnlyFree(): void
    {
        unset($this->trainers);
    }

    public function pick(int $trainerId, string $time): void
    {
        $same = $this->picked && $this->picked['trainer'] === $trainerId && $this->picked['time'] === $time;
        $this->picked = $same ? null : ['trainer' => $trainerId, 'time' => $time];
    }

    /** วันที่อยู่ในช่วงจองได้ (วันนี้ถึงระยะจองล่วงหน้าของสาขา) */
    protected function clampDate(?string $value): ?string
    {
        if (! $value || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $d = CarbonImmutable::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }

        return $d->lt(CarbonImmutable::today()) || $d->gt($this->lastDay) ? null : $d->toDateString();
    }

    public function render()
    {
        return view('livewire.reservations.trainer-schedule')->layout('layouts.app');
    }
}
