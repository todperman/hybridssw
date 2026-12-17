<?php

namespace App\Filament\Resources\RaceEntries;

use App\Enums\PaymentStatus;
use App\Enums\RaceEntryStatus;
use App\Exceptions\RaceException;
use App\Models\Payment;
use App\Models\RaceAthlete;
use App\Models\RaceConsent;
use App\Models\RaceEntry;
use App\Models\RacePayment;
use App\Services\Races\RaceConsentService;
use App\Services\Races\RaceNotifier;
use App\Services\Races\RacePaymentService;
use App\Services\Races\RaceRegistrationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;

/**
 * ปุ่มจัดการใบสมัครแข่ง ใช้ทั้งในตารางและหน้ารายละเอียด ทุกปุ่มเรียก service ตัวเดียวกับหน้าบ้าน
 * เรื่องเงิน (บันทึกรับเงิน ยกเลิก คืนเงิน) เฉพาะผู้ดูแลระบบ · เช็กอิน BIB และชื่อทีม เจ้าหน้าที่ทุกคนทำได้ (ใช้หน้างาน)
 */
class RaceEntryActions
{
    /** @return array<int, Action> */
    public static function all(): array
    {
        return [
            static::checkIn(),
            static::setBib(),
            static::renameTeam(),
            static::recordPayment(),
            static::refund(),
            static::resendInvite(),
            static::paperConsent(),
            static::revokeConsent(),
            static::cancel(),
        ];
    }

    protected static function isAdmin(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public static function checkIn(): Action
    {
        return Action::make('checkIn')
            ->label(fn (RaceEntry $record) => $record->checked_in_at ? 'ยกเลิกเช็กอิน' : 'เช็กอิน')
            ->icon('heroicon-o-check-badge')
            ->color(fn (RaceEntry $record) => $record->checked_in_at ? 'gray' : 'success')
            ->visible(fn (RaceEntry $record) => $record->isConfirmed())
            ->requiresConfirmation()
            ->modalDescription(fn (RaceEntry $record) => $record->displayName().' · '.$record->category->name.' · ตรวจบัตรประชาชนของผู้แข่งทุกคนก่อนกดยืนยัน')
            ->action(function (RaceEntry $record) {
                $record->update(['checked_in_at' => $record->checked_in_at ? null : now()]);
                Notification::make()->title($record->checked_in_at ? 'เช็กอินแล้ว' : 'ยกเลิกเช็กอินแล้ว')->success()->send();
            });
    }

    public static function setBib(): Action
    {
        return Action::make('setBib')
            ->label('BIB')
            ->icon('heroicon-o-hashtag')
            ->color('gray')
            ->visible(fn (RaceEntry $record) => $record->isConfirmed())
            ->schema([
                TextInput::make('bib')->label('หมายเลข BIB')->maxLength(10)
                    ->default(fn (RaceEntry $record) => $record->bib)
                    ->rule(fn (RaceEntry $record) => fn ($attr, $value, $fail) => filled($value)
                        && RaceEntry::where('race_id', $record->race_id)->where('bib', $value)->whereKeyNot($record->id)->exists()
                            ? $fail('BIB นี้ใช้กับใบสมัครอื่นของงานนี้แล้ว') : null),
            ])
            ->action(function (RaceEntry $record, array $data) {
                $record->update(['bib' => filled($data['bib']) ? trim($data['bib']) : null]);
                Notification::make()->title('บันทึก BIB แล้ว')->success()->send();
            });
    }

    /** แก้หรือเพิ่มชื่อทีม เจ้าหน้าที่ทุกคนทำได้ทุกเวลา (หน้างานแก้ให้ได้) เปลี่ยนแค่ชื่อทีม ไม่ส่งอีเมล */
    public static function renameTeam(): Action
    {
        return Action::make('renameTeam')
            ->label(fn (RaceEntry $record) => $record->team_name ? 'แก้ชื่อทีม' : 'ตั้งชื่อทีม')
            ->icon('heroicon-o-user-group')
            ->color('gray')
            ->visible(fn (RaceEntry $record) => $record->category->isTeam()
                && in_array($record->status, [RaceEntryStatus::PendingPayment, RaceEntryStatus::Confirmed], true))
            ->modalHeading('ชื่อทีม')
            ->modalDescription(fn (RaceEntry $record) => $record->athleteNames().' · '.$record->category->name)
            ->schema([
                TextInput::make('team_name')->label('ชื่อทีม')->maxLength(RaceRegistrationService::TEAM_NAME_MAX)
                    ->default(fn (RaceEntry $record) => $record->team_name)
                    ->helperText('เว้นว่าง = ไม่มีชื่อทีม ผลการแข่งแสดงชื่อผู้แข่งแทน · ผู้สมัครไม่ได้รับอีเมลแจ้ง'),
            ])
            ->modalSubmitActionLabel('บันทึกชื่อทีม')
            ->action(function (RaceEntry $record, array $data) {
                static::attempt(function () use ($record, $data) {
                    app(RaceRegistrationService::class)->renameTeam($record, $data['team_name'] ?? null, auth()->user(), byStaff: true);
                    Notification::make()->title('บันทึกชื่อทีมแล้ว')->success()->send();
                });
            });
    }

    public static function recordPayment(): Action
    {
        return Action::make('recordPayment')
            ->label('บันทึกรับชำระ')
            ->icon('heroicon-o-banknotes')
            ->color('success')
            ->visible(fn (RaceEntry $record) => static::isAdmin()
                && in_array($record->status, [RaceEntryStatus::PendingPayment, RaceEntryStatus::Expired], true)
                && ! $record->paidPayment()
                && (float) $record->amount > 0)
            ->modalHeading('บันทึกว่าได้รับเงินแล้ว')
            ->modalDescription(fn (RaceEntry $record) => 'ยอดต้องตรงกับ ฿'.number_format((float) $record->amount, 2)
                .' ใบที่หมดเวลาแล้วจะยืนยันได้เฉพาะเมื่อประเภทนั้นยังมีที่ว่าง')
            ->schema([
                TextInput::make('amount')->label('ยอดที่ได้รับ (บาท)')->numeric()->required()->default(fn (RaceEntry $record) => $record->amount),
                Textarea::make('note')->label('หมายเหตุ เช่น เลขอ้างอิงสลิป')->rows(2),
            ])
            ->modalSubmitActionLabel('บันทึกและยืนยัน')
            ->action(function (RaceEntry $record, array $data) {
                static::attempt(function () use ($record, $data) {
                    $payment = app(RacePaymentService::class)->recordSuccess(
                        $record, Payment::PROVIDER_MANUAL, (string) $data['amount'], null, auth()->user(), $data['note'] ?? null,
                        ['method' => Payment::METHOD_TRANSFER],
                    );

                    $payment->needs_review
                        ? Notification::make()->title('บันทึกรับเงินแล้ว แต่ยืนยันไม่ได้')->body('ประเภทนี้เต็มแล้ว รายการถูกทำเครื่องหมายให้คืนเงิน')->warning()->persistent()->send()
                        : Notification::make()->title('ยืนยันใบสมัครแล้ว')->body('ส่งอีเมลยืนยันให้ผู้สมัครแล้ว')->success()->send();
                });
            });
    }

    public static function refund(): Action
    {
        return Action::make('refund')
            ->label('คืนเงิน')
            ->icon('heroicon-o-receipt-refund')
            ->color('warning')
            ->visible(fn (RaceEntry $record) => static::isAdmin() && static::refundable($record))
            ->modalHeading('คืนเงินเต็มจำนวน')
            ->modalDescription(fn (RaceEntry $record) => ($p = static::refundable($record))
                ? ($p->refundableOnline()
                    ? 'สั่งคืน ฿'.number_format((float) $p->amount, 2).' ผ่าน Omise เข้าช่องทางเดิม ('.$p->methodLabel().') ทันที ยกเลิกไม่ได้'
                    : 'ช่องทาง '.$p->methodLabel().' คืนผ่าน Omise ไม่ได้ ทีมงานต้องโอนคืน ฿'.number_format((float) $p->amount, 2).' เองก่อน แล้วกดบันทึกที่นี่')
                : '')
            ->schema([
                Textarea::make('reason')->label('เหตุผล')->required()->rows(2),
                Toggle::make('cancel')->label('ยกเลิกใบสมัครนี้ด้วย')->default(fn (RaceEntry $record) => $record->holdsPlace())
                    ->visible(fn (RaceEntry $record) => $record->holdsPlace()),
            ])
            ->modalSubmitActionLabel('คืนเงิน')
            ->action(function (RaceEntry $record, array $data) {
                static::attempt(function () use ($record, $data) {
                    $payment = static::refundable($record);
                    $message = app(RacePaymentService::class)->refund($payment, auth()->user(), $data['reason']);

                    $fresh = fn () => $record->fresh(['race', 'athletes.user', 'user']);

                    if (($data['cancel'] ?? false) && $record->holdsPlace()) {
                        app(RaceRegistrationService::class)->cancel($record, auth()->user(), $data['reason'], notify: false);
                        app(RaceNotifier::class)->cancelled($fresh(), $data['reason'], (float) $payment->amount);
                    } else {
                        app(RaceNotifier::class)->refunded($fresh(), (float) $payment->amount, $data['reason']);
                    }

                    Notification::make()->title('คืนเงินแล้ว')->body($message)->success()->send();
                });
            });
    }

    public static function resendInvite(): Action
    {
        return Action::make('resendInvite')
            ->label('ส่งลิงก์ยืนยันให้ผู้แข่ง')
            ->icon('heroicon-o-envelope')
            ->color('gray')
            ->visible(fn (RaceEntry $record) => ($record->isConfirmed() || $record->awaitingConsent()) && $record->athletes->contains(fn ($a) => $a->claimUrl() !== null))
            ->requiresConfirmation()
            ->modalDescription(fn (RaceEntry $record) => 'ส่งไปที่ '.$record->athletes->filter(fn ($a) => $a->claimUrl() !== null)->map(fn ($a) => $a->fullName().' <'.$a->email.'>')->implode(', '))
            ->action(function (RaceEntry $record) {
                $sent = app(RaceNotifier::class)->inviteAthletes($record);
                Notification::make()->title('ส่งแล้ว '.$sent.' คน')->success()->send();
            });
    }

    /** ผู้แข่งเซ็นแบบกระดาษมาให้ทีมงาน (เช่น เซ็นออนไลน์ไม่ได้) บันทึกแทนการเซ็นออนไลน์ เก็บกระดาษตัวจริงไว้ */
    public static function paperConsent(): Action
    {
        return Action::make('paperConsent')
            ->label('รับแบบยินยอมกระดาษ')
            ->icon('heroicon-o-document-check')
            ->color('gray')
            ->visible(fn (RaceEntry $record) => $record->race->consentEnabled() && $record->holdsPlace()
                && $record->athletes->contains(fn (RaceAthlete $a) => ! $a->hasValidConsent($record)))
            ->modalDescription('ใช้เมื่อผู้แข่งเซ็นแบบกระดาษมาให้ทีมงานแล้ว ตรวจชื่อกับบัตรประชาชน และลายเซ็นผู้ปกครองถ้าอายุยังไม่ถึง 20 ปี เก็บกระดาษตัวจริงไว้กับทีมงาน')
            ->schema([
                Select::make('athlete_id')->label('ผู้แข่ง')->required()
                    ->options(fn (RaceEntry $record) => $record->athletes->reject(fn (RaceAthlete $a) => $a->hasValidConsent($record))
                        ->mapWithKeys(fn (RaceAthlete $a) => [$a->id => $a->fullName().match ($a->consentRequirement($record)) {
                            RaceConsent::GUARDIAN => ' · ผู้ปกครองเซ็นแทน',
                            RaceConsent::SELF_GUARDIAN => ' · เซ็นร่วมกับผู้ปกครอง',
                            default => '',
                        }])),
                TextInput::make('guardian_name')->label('ชื่อผู้ปกครองที่เซ็น (ถ้ามี)')->maxLength(200),
                TextInput::make('note')->label('หมายเหตุ')->maxLength(200)->placeholder('เช่น รับที่จุดลงทะเบียน 8 ม.ค.'),
            ])
            ->action(function (RaceEntry $record, array $data) {
                static::attempt(function () use ($record, $data) {
                    $athlete = $record->athletes->firstWhere('id', (int) $data['athlete_id']);
                    $consent = app(RaceConsentService::class)->recordPaper($athlete, auth()->user(), $data['guardian_name'] ?? null, $data['note'] ?? null);
                    Notification::make()->title('บันทึกแบบกระดาษแล้ว '.$consent->reference)->success()->send();
                });
            });
    }

    /** ยกเลิกแบบที่เซ็นแล้ว (เช่น ลายเซ็นไม่ใช่ของผู้แข่ง) ผู้แข่งต้องเซ็นใหม่ ใบที่ชำระแล้วยังยืนยันอยู่ */
    public static function revokeConsent(): Action
    {
        return Action::make('revokeConsent')
            ->label('ให้เซ็นแบบยินยอมใหม่')
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->visible(fn (RaceEntry $record) => static::isAdmin() && $record->race->consentEnabled() && $record->holdsPlace()
                && $record->athletes->contains(fn (RaceAthlete $a) => $a->currentConsent() !== null))
            ->modalDescription('แบบเดิมยังเก็บไว้ในประวัติ ใบที่ยังไม่ชำระจะชำระได้อีกครั้งเมื่อเซ็นใหม่ ใบที่ชำระแล้วยังยืนยันอยู่ ผู้แข่งเซ็นใหม่ได้จากหน้าใบสมัคร')
            ->schema([
                Select::make('consent_id')->label('แบบที่ต้องการยกเลิก')->required()
                    ->options(fn (RaceEntry $record) => $record->athletes->mapWithKeys(fn (RaceAthlete $a) => ($c = $a->currentConsent())
                        ? [$c->id => $a->fullName().' · '.$c->reference] : [])),
                Textarea::make('reason')->label('เหตุผล')->required()->rows(2)->maxLength(200),
            ])
            ->action(function (RaceEntry $record, array $data) {
                $consent = RaceConsent::where('race_entry_id', $record->id)->findOrFail((int) $data['consent_id']);
                app(RaceConsentService::class)->revoke($consent, auth()->user(), $data['reason']);
                Notification::make()->title('ยกเลิกแบบ '.$consent->reference.' แล้ว ผู้แข่งต้องเซ็นใหม่')->success()->send();
            });
    }

    public static function cancel(): Action
    {
        return Action::make('cancel')
            ->label('ยกเลิกใบสมัคร')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->visible(fn (RaceEntry $record) => static::isAdmin() && $record->holdsPlace())
            ->modalDescription(fn (RaceEntry $record) => $record->paidPayment()
                ? 'ใบนี้ชำระแล้ว ยกเลิกแล้วที่จะว่างให้คนอื่น ถ้าต้องคืนเงินใช้ปุ่ม "คืนเงิน" แทน (ยกเลิกให้พร้อมกัน)'
                : 'ที่จะว่างให้คนอื่นทันที และแจ้งผู้สมัครทางอีเมล')
            ->schema([
                Textarea::make('reason')->label('เหตุผล (ผู้สมัครเห็น)')->required()->rows(2),
            ])
            ->action(function (RaceEntry $record, array $data) {
                static::attempt(function () use ($record, $data) {
                    app(RaceRegistrationService::class)->cancel($record, auth()->user(), $data['reason']);
                    Notification::make()->title('ยกเลิกแล้ว')->success()->send();
                });
            });
    }

    /** รายการชำระที่ยังคืนได้: ชำระสำเร็จและยังไม่คืน */
    public static function refundable(RaceEntry $entry): ?RacePayment
    {
        return $entry->payments
            ->where('status', PaymentStatus::Succeeded)
            ->first(fn (RacePayment $p) => ! $p->isRefunded());
    }

    protected static function attempt(\Closure $action): void
    {
        try {
            $action();
        } catch (RaceException $e) {
            Notification::make()->title('ทำรายการไม่สำเร็จ')->body($e->getMessage())->danger()->send();
        }
    }
}
