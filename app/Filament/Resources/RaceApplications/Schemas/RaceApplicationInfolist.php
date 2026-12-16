<?php

namespace App\Filament\Resources\RaceApplications\Schemas;

use App\Enums\RaceApplicationKind;
use App\Models\RaceApplication;
use App\Rules\ThaiPhone;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class RaceApplicationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $vendor = fn (RaceApplication $record) => $record->kind === RaceApplicationKind::Vendor;
        $photographer = fn (RaceApplication $record) => $record->kind === RaceApplicationKind::Photographer;

        return $schema->components([
            Section::make('ใบสมัคร')
                ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                ->columnSpanFull()
                ->schema([
                    ImageEntry::make('photo')->label(fn (RaceApplication $record) => $record->kind === RaceApplicationKind::Vendor ? 'โลโก้/หน้าร้าน' : 'รูปสำหรับบัตร')
                        ->disk('public')->imageHeight(96)->placeholder('ไม่มีรูป')
                        ->url(fn (RaceApplication $record) => $record->photoUrl(), shouldOpenInNewTab: true),
                    TextEntry::make('kind')->label('ประเภท')->badge()
                        ->helperText(fn (RaceApplication $record) => $record->race->title()),
                    TextEntry::make('status')->label('สถานะ')->badge()
                        ->helperText(fn (RaceApplication $record) => collect([
                            $record->pay_by ? 'ชำระภายใน '.$record->pay_by->format('d/m/Y H:i') : null,
                            $record->close_reason,
                            $record->reviewedBy ? 'พิจารณาโดย '.$record->reviewedBy->displayName().' '.$record->reviewed_at?->format('d/m/Y H:i') : null,
                        ])->filter()->implode(' · ') ?: null),
                    TextEntry::make('slot_label')->label(fn (RaceApplication $record) => $record->kind->slotName())->placeholder('ยังไม่กำหนด'),
                    TextEntry::make('display')->label(fn (RaceApplication $record) => $record->kind === RaceApplicationKind::Vendor ? 'ร้าน' : 'ช่างภาพ')
                        ->state(fn (RaceApplication $record) => $record->displayName())->weight('bold')
                        ->helperText(fn (RaceApplication $record) => $record->kind === RaceApplicationKind::Vendor ? $record->detail('category') : $record->business_name),
                    TextEntry::make('contact')->label('ผู้ติดต่อ')
                        ->state(fn (RaceApplication $record) => $record->fullName().($record->nickname ? ' ('.$record->nickname.')' : ''))
                        ->helperText(fn (RaceApplication $record) => collect([ThaiPhone::format($record->phone), $record->email, $record->line_id ? 'LINE '.$record->line_id : null])->filter()->implode(' · ')),
                    TextEntry::make('amount')->label('ยอด')->money('THB')
                        ->helperText(fn (RaceApplication $record) => ($p = $record->paidPayment())
                            ? 'ชำระแล้ว '.$p->methodLabel().' '.$p->paid_at?->format('d/m/Y H:i').($p->isRefunded() ? ' · คืนเงินแล้ว' : '').($p->needs_review ? ' · ต้องตรวจ' : '')
                            : ($record->isFree() ? 'ไม่มีค่าใช้จ่าย' : 'ยังไม่ชำระ')),
                    TextEntry::make('created_at')->label('สมัครเมื่อ')->dateTime('d/m/Y H:i')
                        ->helperText(fn (RaceApplication $record) => $record->checked_in_at ? 'เช็กอิน '.$record->checked_in_at->format('d/m/Y H:i') : null),
                ]),

            Section::make('ร้านและบูธ')
                ->visible($vendor)
                ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('details.products')->label('สินค้า')->columnSpan(['lg' => 2]),
                    TextEntry::make('details.price_range')->label('ช่วงราคา')->placeholder('—'),
                    TextEntry::make('package')->label('แบบบูธ')->state(fn (RaceApplication $record) => $record->packageLabel())
                        ->helperText(fn (RaceApplication $record) => '฿'.number_format((float) $record->unit_price).' ต่อบูธ (ราคา ณ วันสมัคร)'),
                    TextEntry::make('details.staff_count')->label('คนในร้าน')->suffix(' คน'),
                    TextEntry::make('details.power_note')->label('ไฟฟ้า')->placeholder('ไม่ได้แจ้ง'),
                    TextEntry::make('details.cooking')->label('ประกอบอาหาร/ใช้แก๊ส')->formatStateUsing(fn ($state) => $state ? 'ใช่ ต้องมีถังดับเพลิง' : 'ไม่')->placeholder('ไม่'),
                    TextEntry::make('details.social_url')->label('เพจร้าน')->placeholder('—')->url(fn ($state) => $state, shouldOpenInNewTab: true),
                    TextEntry::make('details.invoice_to')->label('ใบเสร็จในนาม')->placeholder('—'),
                    ImageEntry::make('gallery')->label('รูปสินค้า')->disk('public')->imageHeight(110)->placeholder('ไม่มีรูป')->columnSpanFull(),
                ]),

            Section::make('งานถ่ายภาพ')
                ->visible($photographer)
                ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('details.role')->label('ถ่าย')->formatStateUsing(fn ($state) => ['photo' => 'ภาพนิ่ง', 'video' => 'วิดีโอ', 'both' => 'ภาพนิ่งและวิดีโอ'][$state] ?? $state),
                    TextEntry::make('details.portfolio_url')->label('ผลงาน')->url(fn ($state) => $state, shouldOpenInNewTab: true)->color('primary'),
                    TextEntry::make('details.social_url')->label('เพจ/IG')->placeholder('—')->url(fn ($state) => $state, shouldOpenInNewTab: true),
                    TextEntry::make('details.sale_mode')->label('ภาพที่ถ่าย')->formatStateUsing(fn ($state) => ['free' => 'แจกฟรีให้นักกีฬา', 'sell' => 'ขายภาพ', 'both' => 'แจกและขาย'][$state] ?? $state)
                        ->helperText(fn (RaceApplication $record) => $record->detail('sale_platform')),
                    TextEntry::make('details.drone')->label('โดรน')->formatStateUsing(fn ($state) => $state ? 'บิน' : 'ไม่บิน')->placeholder('ไม่บิน')
                        ->helperText(fn (RaceApplication $record) => $record->detail('drone_reg') ? 'ทะเบียน '.$record->detail('drone_reg') : null),
                    TextEntry::make('details.equipment')->label('อุปกรณ์')->placeholder('—'),
                    TextEntry::make('details.experience')->label('ประสบการณ์')->placeholder('—')->columnSpanFull(),
                ]),

            Section::make('ข้อความ')
                ->columns(['default' => 1, 'lg' => 2])
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('message')->label('ข้อความถึงผู้สมัคร (เห็นในหน้าใบสมัคร)')->placeholder('—'),
                    TextEntry::make('accepted_terms_at')->label('ยอมรับข้อตกลง')->dateTime('d/m/Y H:i')
                        ->helperText(fn (RaceApplication $record) => 'ฉบับที่ '.$record->terms_version),
                ]),

            Section::make('การชำระเงิน')
                ->visible(fn (RaceApplication $record) => $record->payments->isNotEmpty())
                ->columnSpanFull()
                ->schema([
                    RepeatableEntry::make('payments')->hiddenLabel()
                        ->columns(['default' => 1, 'sm' => 2, 'lg' => 5])
                        ->schema([
                            TextEntry::make('status')->label('สถานะ')->badge(),
                            TextEntry::make('amount')->label('ยอด')->money('THB'),
                            TextEntry::make('method')->label('ช่องทาง')->state(fn ($record) => $record->methodLabel()),
                            TextEntry::make('paid_at')->label('เวลา')->dateTime('d/m/Y H:i')->placeholder('—'),
                            TextEntry::make('note')->label('หมายเหตุ')->placeholder('—')
                                ->helperText(fn ($record) => collect([$record->failure_message, $record->needs_review ? 'ต้องตรวจและคืนเงิน' : null, $record->isRefunded() ? 'คืนเงินแล้ว' : null])->filter()->implode(' · ') ?: null),
                        ]),
                ]),
        ]);
    }
}
