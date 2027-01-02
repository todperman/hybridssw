<?php

namespace App\Filament\Resources\RaceEntries\Schemas;

use App\Models\Race;
use App\Models\RaceAthlete;
use App\Models\RaceCard;
use App\Models\RaceConsent;
use App\Models\RaceEntry;
use App\Models\RacePayment;
use App\Rules\ThaiPhone;
use App\Support\RaceAthleteForm;
use App\Support\ThaiDate;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class RaceEntryInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('ใบสมัคร')
                ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('race.name')->label('งาน')->formatStateUsing(fn (RaceEntry $record) => $record->race->title()),
                    TextEntry::make('category.name')->label('ประเภท')->helperText(fn (RaceEntry $record) => $record->team_name ? 'ทีม '.$record->team_name : null),
                    TextEntry::make('age_group')->label('กลุ่มอายุ (จัดอันดับ)')->placeholder('ไม่แยกกลุ่มอายุ')
                        ->formatStateUsing(fn (?string $state) => Race::ageGroupText($state)),
                    TextEntry::make('status')->label('สถานะ')->badge()
                        ->helperText(fn (RaceEntry $record) => $record->cancel_reason ? 'เหตุผล: '.$record->cancel_reason : null),
                    TextEntry::make('bib')->label('BIB')->state(fn (RaceEntry $record) => $record->bibLabel())->placeholder('ยังไม่กำหนด'),
                    TextEntry::make('cards')->label('การ์ดจับเวลา')
                        ->state(fn (RaceEntry $record) => $record->cards()->real()->with('athlete')->orderBy('id')->get()
                            ->map(fn (RaceCard $c) => $c->minor.' · '.$c->athlete->fullName().($c->released_at ? ' · คืน '.$c->released_at->format('H:i').' น.' : ''))->all())
                        ->listWithLineBreaks()->placeholder('ยังไม่ลงทะเบียน'),
                    TextEntry::make('amount')->label('ยอด')->money('THB')
                        ->helperText(fn (RaceEntry $record) => collect([
                            $record->price_tier,
                            $record->refundDue() > 0 ? 'ค้างคืนส่วนต่าง ฿'.number_format($record->refundDue(), 2) : null,
                            (float) $record->discount_amount > 0 ? 'ส่วนลด '.($record->coupon?->code ?? '').' ฿'.number_format((float) $record->discount_amount, 2) : null,
                        ])->filter()->implode(' · ') ?: null),
                    TextEntry::make('hold_expires_at')->label('ต้องชำระภายใน')->dateTime('d/m/Y H:i')->placeholder('—')
                        ->visible(fn (RaceEntry $record) => $record->isPending()),
                    TextEntry::make('user.name')->label(fn (RaceEntry $record) => $record->category->requiresGuardian() ? 'ผู้ปกครอง (ผู้สมัคร)' : 'ผู้สมัครและผู้ชำระ')
                        ->formatStateUsing(fn (RaceEntry $record) => $record->user?->displayName().($record->registrantRaces() ? ' · ลงแข่งเอง' : ' · ไม่ได้ลงแข่ง'))
                        ->helperText(fn (RaceEntry $record) => collect([$record->user?->email, ThaiPhone::format($record->user?->phone)])->filter()->implode(' · ')),
                    TextEntry::make('created_at')->label('สมัครเมื่อ')->dateTime('d/m/Y H:i'),
                    TextEntry::make('checked_in_at')->label('เช็กอิน')->dateTime('d/m/Y H:i')->placeholder('ยังไม่เช็กอิน'),
                ]),

            Section::make('ผู้แข่ง')
                ->columnSpanFull()
                ->schema([
                    RepeatableEntry::make('athletes')
                        ->hiddenLabel()
                        ->columns(['default' => 1, 'sm' => 2, 'lg' => 5])
                        ->schema([
                            ImageEntry::make('photo')->label('รูปโปรไฟล์ (จอวันแข่ง)')->disk('public')->circular()->imageHeight(64)
                                ->placeholder('ไม่มีรูป')
                                ->url(fn (RaceAthlete $record) => $record->photoUrl(), shouldOpenInNewTab: true),
                            TextEntry::make('first_name')->label(fn (RaceAthlete $record) => 'คนที่ '.$record->position)
                                ->formatStateUsing(fn (RaceAthlete $record) => $record->fullName().($record->nickname ? ' ('.$record->nickname.')' : ''))
                                ->weight('bold')
                                ->helperText(fn (RaceAthlete $record) => $record->genderLabel().' · อายุ '.$record->ageOn($record->entry->race->event_starts_at ?? now()).' ปี ณ วันแข่ง'),
                            TextEntry::make('email')->label('ติดต่อ')->placeholder('ไม่มีอีเมล (เด็ก)')->helperText(fn (RaceAthlete $record) => ThaiPhone::format($record->phone))->copyable(),
                            TextEntry::make('emergency_name')->label('ผู้ติดต่อฉุกเฉิน')->helperText(fn (RaceAthlete $record) => ThaiPhone::format($record->emergency_phone)),
                            TextEntry::make('consent_status')->label('แบบรับทราบความเสี่ยง')
                                ->visible(fn (RaceAthlete $record) => $record->entry->race->consentEnabled())
                                ->state(function (RaceAthlete $record) {
                                    $c = $record->currentConsent();

                                    return match (true) {
                                        $record->hasValidConsent() => $c->reference.' · '.$c->methodLabel(),
                                        $c !== null => 'ต้องเซ็นใหม่ (ชื่อหรืออายุเปลี่ยน)',
                                        default => 'ยังไม่เซ็น',
                                    };
                                })
                                ->helperText(function (RaceAthlete $record) {
                                    $c = $record->currentConsent();

                                    return $c ? $c->signedByLabel().' · '.$c->signed_at->format('d/m/Y H:i') : match ($record->consentRequirement()) {
                                        RaceConsent::GUARDIAN => 'ผู้ปกครองเซ็นแทน',
                                        RaceConsent::SELF_GUARDIAN => 'อายุยังไม่ถึง 20 ปี เซ็นร่วมกับผู้ปกครอง',
                                        default => 'ผู้แข่งเซ็นเอง',
                                    };
                                })
                                ->url(fn (RaceAthlete $record) => $record->currentConsent()?->url(), shouldOpenInNewTab: true)
                                ->color(fn (RaceAthlete $record) => $record->hasValidConsent() ? 'success' : 'warning')
                                ->icon(fn (RaceAthlete $record) => $record->hasValidConsent() ? 'heroicon-o-check-badge' : 'heroicon-o-clock'),
                            TextEntry::make('accepted_at')->label('ยอมรับกติกา')
                                ->formatStateUsing(fn (RaceAthlete $record) => 'ฉบับที่ '.$record->rules_version.' · '.$record->accepted_at?->format('d/m/Y H:i')
                                    .($record->acceptedByGuardian() ? ' · ผู้ปกครองยอมรับแทน' : '')
                                    .($record->signedInPerson() ? ' · ยอมรับบนเครื่องของผู้สมัคร ยังไม่ผูกบัญชี' : ''))
                                ->placeholder('ยังไม่ยืนยัน (รอผู้แข่งเปิดลิงก์ในอีเมล)')
                                ->color(fn (RaceAthlete $record) => $record->hasConfirmed() ? null : 'warning'),
                            TextEntry::make('run_5k_minutes')->label('วิ่ง 5 กม. ปกติ')->placeholder('ยังไม่กรอก')
                                ->formatStateUsing(fn (?int $state) => $state ? $state.' นาที · เพซ '.RaceAthleteForm::pacePerKm($state).' /กม.' : null),
                            TextEntry::make('shirt_size')->label('ไซซ์เสื้อ')->badge()->color('gray')->visible(fn (RaceAthlete $record) => $record->entry->race->givesShirt()),
                            TextEntry::make('birth_date')->label('วันเกิด')->formatStateUsing(fn (RaceAthlete $record) => $record->birth_date ? ThaiDate::short($record->birth_date) : '—'),
                            TextEntry::make('medical_note')->label('ข้อมูลสุขภาพ')->placeholder('—')->columnSpan(['lg' => 2]),
                        ]),
                ]),

            Section::make('การชำระเงิน')
                ->columnSpanFull()
                ->schema([
                    RepeatableEntry::make('payments')
                        ->hiddenLabel()
                        ->placeholder('ยังไม่มี')
                        ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                        ->schema([
                            TextEntry::make('amount')->label('ยอด')->money('THB')
                                ->helperText(fn (RacePayment $record) => $record->isRefunded() ? 'คืนแล้ว ฿'.number_format((float) $record->refunded_amount, 2).' · '.$record->refunded_at->format('d/m/Y H:i') : null),
                            TextEntry::make('status')->label('สถานะ')->badge()
                                ->helperText(fn (RacePayment $record) => $record->needs_review && ! $record->isRefunded() ? 'ได้รับเงินแต่ยืนยันไม่ได้ ต้องคืนเงิน' : $record->failure_message)
                                ->color(fn (RacePayment $record) => $record->needs_review && ! $record->isRefunded() ? 'danger' : null),
                            TextEntry::make('method')->label('ช่องทาง')->formatStateUsing(fn (RacePayment $record) => $record->methodLabel())
                                ->helperText(fn (RacePayment $record) => $record->provider_charge_id),
                            TextEntry::make('paid_at')->label('เวลา')->dateTime('d/m/Y H:i')->placeholder('—')
                                ->helperText(fn (RacePayment $record) => $record->recordedBy ? 'บันทึกโดย '.$record->recordedBy->name : null),
                            TextEntry::make('note')->label('หมายเหตุ')->placeholder('—')->columnSpanFull()
                                ->visible(fn (RacePayment $record) => filled($record->note)),
                        ]),
                ]),

            Section::make('ประวัติการเปลี่ยนแปลง')
                ->columnSpanFull()
                ->collapsible()
                ->collapsed()
                ->schema([
                    RepeatableEntry::make('auditLogs')
                        ->hiddenLabel()
                        ->placeholder('ยังไม่มี')
                        ->columns(['default' => 1, 'sm' => 3])
                        ->schema([
                            TextEntry::make('action')->label('รายการ')->formatStateUsing(fn ($record) => $record->actionLabel()),
                            TextEntry::make('actor.name')->label('ผู้ทำ')->placeholder('ระบบ')
                                ->helperText(fn ($record) => $record->created_at->format('d/m/Y H:i')),
                            TextEntry::make('reason')->label('เหตุผล')->placeholder('—'),
                        ]),
                ]),
        ]);
    }
}
