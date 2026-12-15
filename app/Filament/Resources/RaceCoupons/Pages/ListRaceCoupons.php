<?php

namespace App\Filament\Resources\RaceCoupons\Pages;

use App\Filament\Resources\RaceCoupons\RaceCouponResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRaceCoupons extends ListRecords
{
    protected static string $resource = RaceCouponResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('สร้างโค้ด')];
    }
}
