<?php

namespace App\Filament\Resources\Races\Pages;

use App\Enums\RaceStatus;
use App\Filament\Resources\Races\RaceResource;
use App\Services\Races\RaceEditions;
use App\Support\RaceDefaults;
use Filament\Resources\Pages\CreateRecord;

/**
 * สร้างงานจากค่าตั้งต้นทั้งชุด (กติกา เอกสาร FAQ สถานี) แล้วใส่ประเภทเดี่ยว/คู่ให้ทันที
 * ถ้ามีงานครั้งก่อนอยู่แล้ว ใช้ปุ่ม "สร้างครั้งถัดไป" ในรายการจะได้ค่าที่ปรับไว้ครบกว่า
 */
class CreateRace extends CreateRecord
{
    protected static string $resource = RaceResource::class;

    protected function fillForm(): void
    {
        $this->form->fill(RaceDefaults::race(RaceEditions::nextEditionNumber()) + ['status' => RaceStatus::Draft->value]);
    }

    protected function afterCreate(): void
    {
        app(RaceEditions::class)->seedCategories($this->record);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('edit', ['record' => $this->record]);
    }
}
