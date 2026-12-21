<?php

namespace App\Filament\Resources\RaceCouponBatches\Pages;

use App\Filament\Resources\RaceCouponBatches\RaceCouponBatchResource;
use App\Models\RaceCoupon;
use App\Models\RaceCouponBatch;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewRaceCouponBatch extends ViewRecord
{
    protected static string $resource = RaceCouponBatchResource::class;

    protected function getHeaderActions(): array
    {
        return [
            RaceCouponBatchResource::exportAction(),
            ActionGroup::make([
                RaceCouponBatchResource::cardsAction()->label('ทุกโค้ด'),
                Action::make('cardsUnused')
                    ->label('เฉพาะโค้ดที่ยังไม่ใช้')
                    ->url(fn () => route('race-coupon-cards', ['batch' => $this->record, 'unused' => 1]), shouldOpenInNewTab: true),
            ])->label('พิมพ์บัตร')->icon('heroicon-o-printer')->color('gray')->button(),
            ActionGroup::make([
                Action::make('issueMore')
                    ->label('เพิ่มโค้ด')
                    ->icon('heroicon-o-plus')
                    ->modalHeading('เพิ่มโค้ดในชุดนี้')
                    ->modalDescription('โค้ดใหม่ได้ส่วนลดและเงื่อนไขเดียวกับชุด เลขลำดับต่อจากโค้ดเดิม')
                    ->schema([
                        TextInput::make('count')->label('จำนวน')->numeric()->integer()->minValue(1)
                            ->maxValue(fn () => RaceCouponBatch::MAX_CODES - $this->record->codeCount())->required(),
                    ])
                    ->modalSubmitActionLabel('เพิ่มโค้ด')
                    ->action(function (array $data) {
                        $codes = $this->record->issue((int) $data['count']);
                        Notification::make()->title('เพิ่ม '.$codes->count().' โค้ดแล้ว ลำดับที่ '.$codes->first()->serial.'–'.$codes->last()->serial)->success()->send();
                        $this->dispatch('refreshCodes');
                    }),
                Action::make('deactivateUnused')
                    ->label('ปิดใช้โค้ดที่ยังไม่ใช้ทั้งหมด')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('โค้ดที่ยังไม่มีใบสมัครใช้จะใช้ไม่ได้อีก ใบที่ใช้โค้ดไปแล้วไม่กระทบ เปิดใช้ทีละโค้ดได้ภายหลังในรายการด้านล่าง')
                    ->modalSubmitActionLabel('ปิดใช้')
                    ->action(function () {
                        $count = RaceCoupon::where('race_coupon_batch_id', $this->record->id)->where('is_active', true)->whereDoesntHave('holdingEntries')->update(['is_active' => false]);
                        Notification::make()->title('ปิดใช้ '.$count.' โค้ดแล้ว')->success()->send();
                        $this->dispatch('refreshCodes');
                    }),
                EditAction::make()->label('แก้ชื่อหรือช่วงเวลา'),
            ])->icon('heroicon-o-ellipsis-vertical'),
        ];
    }
}
