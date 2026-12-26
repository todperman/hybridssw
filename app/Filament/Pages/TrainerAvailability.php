<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Reservations\ReservationResource;
use App\Filament\Resources\Trainers\TrainerResource;
use App\Models\Branch;
use App\Models\Reservation;
use App\Models\Trainer;
use App\Services\Reservations\TrainerAvailabilityGrid;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * เวลาว่างของ Trainer ทั้งสาขาในวันที่เลือก: ใครว่าง ใครติดงาน ใครลา ใครยังไม่เปิดเวลา
 * ตอบคำถาม "ทำไมลูกค้าเลือก Trainer ไม่ได้" ได้ในหน้าเดียว ใช้ขอบเขตสาขาเดียวกับหน้าการจอง
 */
class TrainerAvailability extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|\UnitEnum|null $navigationGroup = 'การจอง';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'เวลาว่างเทรนเนอร์';

    protected static ?string $title = 'เวลาว่างเทรนเนอร์';

    protected static ?string $slug = 'trainer-availability';

    protected string $view = 'filament.pages.trainer-availability';

    #[Url(as: 'd')]
    public string $date = '';

    #[Url(as: 'branch')]
    public ?int $branchId = null;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->role?->canAccessAdminPanel();
    }

    public function mount(): void
    {
        $this->date = $this->validDate($this->date) ?? CarbonImmutable::today()->toDateString();
        $allowed = $this->branches()->pluck('id');

        if (! $this->branchId || ! $allowed->contains($this->branchId)) {
            $mine = auth()->user()?->branch_id;
            $this->branchId = $mine && $allowed->contains($mine) ? $mine : $allowed->first();
        }
    }

    /** สาขาที่ผู้ใช้คนนี้ดูได้ แอดมินทุกสาขา เจ้าหน้าที่เฉพาะสาขาตัวเอง */
    public function branches(): Collection
    {
        $user = auth()->user();
        $query = Branch::query()->where('is_active', true)->orderBy('name');

        if ($user && ! $user->canSeeAllBranches()) {
            $query->where('id', $user->branch_id ?? 0);
        }

        return $query->get(['id', 'name']);
    }

    #[Computed]
    public function branch(): ?Branch
    {
        return $this->branchId ? Branch::find($this->branchId) : null;
    }

    #[Computed]
    public function grid(): array
    {
        return $this->branch
            ? app(TrainerAvailabilityGrid::class)->day($this->branch, CarbonImmutable::parse($this->date))
            : ['slots' => [], 'rows' => [], 'freeBySlot' => [], 'totals' => ['free' => 0, 'booked' => 0, 'trainers' => 0]];
    }

    /** แถบวัน 14 วันนับจากวันที่ดู (ย้อน 3 วัน) พร้อมชั่วโมงว่างรวม */
    #[Computed]
    public function strip(): array
    {
        if (! $this->branch) {
            return [];
        }

        $from = CarbonImmutable::parse($this->date)->subDays(3);

        return app(TrainerAvailabilityGrid::class)->summary($this->branch, $from, 14);
    }

    public function shiftDay(int $by): void
    {
        $this->selectDay(CarbonImmutable::parse($this->date)->addDays($by)->toDateString());
    }

    public function selectDay(string $date): void
    {
        if ($valid = $this->validDate($date)) {
            $this->date = $valid;
            unset($this->grid, $this->strip);
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'date') {
            $this->date = $this->validDate($this->date) ?? CarbonImmutable::today()->toDateString();
        }

        unset($this->branch, $this->grid, $this->strip);
    }

    public function reservationUrl(Reservation $r): string
    {
        return ReservationResource::getUrl('view', ['record' => $r]);
    }

    public function trainerUrl(Trainer $t): string
    {
        return TrainerResource::getUrl('edit', ['record' => $t]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('today')->label('วันนี้')->icon('heroicon-o-calendar')->color('gray')
                ->action(fn () => $this->selectDay(CarbonImmutable::today()->toDateString())),
            Action::make('calendar')->label('ปฏิทินการจอง')->icon('heroicon-o-calendar-days')->color('gray')
                ->url(fn () => ReservationCalendar::getUrl(['d' => $this->date])),
        ];
    }

    protected function validDate(?string $value): ?string
    {
        if (! $value || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
