<?php

namespace App\Filament\Resources\RaceCoupons\Pages;

use App\Filament\Resources\RaceCoupons\RaceCouponResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListRaceCoupons extends ListRecords
{
    protected static string $resource = RaceCouponResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('สร้างโค้ด')];
    }

    /** โค้ดจากชุดแจกมีเป็นร้อย แยกแท็บไว้ไม่ให้ปนกับโค้ดที่สร้างเดี่ยว ค้นโค้ดบนบัตรได้ในแท็บ "โค้ดจากชุดแจก" */
    public function getTabs(): array
    {
        return [
            'single' => Tab::make('โค้ดเดี่ยว')->modifyQueryUsing(fn (Builder $query) => $query->whereNull('race_coupon_batch_id')),
            'batch' => Tab::make('โค้ดจากชุดแจก')->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('race_coupon_batch_id')),
        ];
    }
}
