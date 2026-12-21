<?php

namespace App\Filament\Resources\RaceCouponBatches\Pages;

use App\Filament\Resources\RaceCouponBatches\RaceCouponBatchResource;
use App\Models\RaceCouponBatch;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateRaceCouponBatch extends CreateRecord
{
    protected static string $resource = RaceCouponBatchResource::class;

    protected static bool $canCreateAnother = false;

    /** สร้างชุดแล้วออกโค้ดตามจำนวนในครั้งเดียว ถ้าออกโค้ดไม่สำเร็จไม่เหลือชุดเปล่าค้าง */
    protected function handleRecordCreation(array $data): Model
    {
        $count = (int) $data['count'];
        unset($data['count']);

        return DB::transaction(function () use ($data, $count) {
            $batch = RaceCouponBatch::create($data + ['created_by_user_id' => auth()->id()]);
            $batch->issue($count);

            return $batch;
        });
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'สร้าง '.number_format($this->record->codeCount()).' โค้ดแล้ว';
    }

    protected function getRedirectUrl(): string
    {
        return RaceCouponBatchResource::getUrl('view', ['record' => $this->record]);
    }
}
