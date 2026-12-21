<?php

namespace App\Filament\Resources\RaceCouponBatches\Pages;

use App\Filament\Resources\RaceCouponBatches\RaceCouponBatchResource;
use Filament\Resources\Pages\EditRecord;

/** แก้ได้แค่ชื่อ ช่วงเวลา และหมายเหตุ โค้ดทุกตัวในชุดเปลี่ยนตาม (RaceCouponBatch::booted) */
class EditRaceCouponBatch extends EditRecord
{
    protected static string $resource = RaceCouponBatchResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return array_intersect_key($data, array_flip(['name', 'starts_at', 'expires_at', 'note']));
    }

    protected function getRedirectUrl(): string
    {
        return RaceCouponBatchResource::getUrl('view', ['record' => $this->record]);
    }
}
