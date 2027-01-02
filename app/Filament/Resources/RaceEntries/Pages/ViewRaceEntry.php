<?php

namespace App\Filament\Resources\RaceEntries\Pages;

use App\Filament\Resources\RaceEntries\RaceEntryActions;
use App\Filament\Resources\RaceEntries\RaceEntryResource;
use Filament\Resources\Pages\ViewRecord;

class ViewRaceEntry extends ViewRecord
{
    protected static string $resource = RaceEntryResource::class;

    public function getTitle(): string
    {
        return 'ใบสมัคร '.$this->record->reference;
    }

    protected function getHeaderActions(): array
    {
        return array_map(
            fn ($action) => $action->after(function () use ($action) {
                $this->record->refresh();

                // ปุ่มบนหัวหน้าหายไปหลายปุ่ม โหลดหน้าใหม่ ไม่งั้นวงหมุนรอโหลดไปขึ้นผิดปุ่ม
                if ($action->getName() === 'changeCategory') {
                    $this->redirect(RaceEntryResource::getUrl('view', ['record' => $this->record]));
                }
            }),
            RaceEntryActions::all(),
        );
    }
}
