<?php

namespace App\Filament\Resources\RaceApplications\Pages;

use App\Filament\Resources\RaceApplications\RaceApplicationActions;
use App\Filament\Resources\RaceApplications\RaceApplicationResource;
use Filament\Resources\Pages\ViewRecord;

class ViewRaceApplication extends ViewRecord
{
    protected static string $resource = RaceApplicationResource::class;

    public function getTitle(): string
    {
        return $this->record->kind->label().' '.$this->record->reference;
    }

    protected function getHeaderActions(): array
    {
        return array_map(
            fn ($action) => $action->after(fn () => $this->record->refresh()),
            RaceApplicationActions::all(),
        );
    }
}
