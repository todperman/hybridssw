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
            fn ($action) => $action->after(fn () => $this->record->refresh()),
            RaceEntryActions::all(),
        );
    }
}
