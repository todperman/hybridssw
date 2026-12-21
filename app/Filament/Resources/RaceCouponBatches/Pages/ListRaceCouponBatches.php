<?php

namespace App\Filament\Resources\RaceCouponBatches\Pages;

use App\Filament\Resources\RaceCouponBatches\RaceCouponBatchResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRaceCouponBatches extends ListRecords
{
    protected static string $resource = RaceCouponBatchResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('สร้างชุดโค้ด')];
    }
}
