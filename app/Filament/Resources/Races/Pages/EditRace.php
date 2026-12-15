<?php

namespace App\Filament\Resources\Races\Pages;

use App\Filament\Resources\RaceEntries\RaceEntryResource;
use App\Filament\Resources\Races\RaceResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;

class EditRace extends EditRecord
{
    protected static string $resource = RaceResource::class;

    public function getTitle(): string
    {
        return $this->record->title();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('open')->label('ดูหน้าเว็บ')->icon('heroicon-o-arrow-top-right-on-square')->color('gray')
                ->url(fn () => $this->record->url(), shouldOpenInNewTab: true),
            Action::make('entries')->label('ใบสมัคร')->icon('heroicon-o-identification')->color('gray')
                ->url(fn () => RaceEntryResource::getUrl('index', ['filters' => ['race_id' => ['value' => $this->record->id]]])),
            RaceResource::nextEditionAction(),
        ];
    }
}
