<?php

namespace App\Filament\Resources\RaceApplications;

use App\Enums\PaymentStatus;
use App\Enums\RaceApplicationKind;
use App\Enums\RaceApplicationStatus;
use App\Exceptions\RaceException;
use App\Models\Payment;
use App\Models\RaceApplication;
use App\Models\RaceApplicationPayment;
use App\Services\Races\RaceApplicationPaymentService;
use App\Services\Races\RaceApplicationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;

/**
 * ปุ่มจัดการใบสมัครช่างภาพ/ร้านค้า ใช้ทั้งในตารางและหน้ารายละเอียด ทุกปุ่มเรียก service ตัวเดียวกับหน้าบ้าน และส่งอีเมลถึงผู้สมัคร
 * พิจารณา เลขบูธ และเช็กอิน เจ้าหน้าที่ทุกคนทำได้ · เรื่องเงินเฉพาะผู้ดูแลระบบ
 */
class RaceApplicationActions
{
    /** @return array<int, Action> */
    public static function all(): array
    {
        return [
            ...static::review(),
            static::setSlot(),
            static::checkIn(),
            static::recordPayment(),
            static::refund(),
            static::cancel(),
        ];
    }

    /** @return array<int, Action> */
    public static function review(): array
    {
        return [static::approve(), static::waitlist(), static::reject()];
    }

    protected static function isAdmin(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public static function approve(): Action
    {
        return Action::make('approve')
            ->label('อนุมัติ')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (RaceApplication $record) => in_array($record->status, [RaceApplicationStatus::Submitted, RaceApplicationStatus::Waitlisted, RaceApplicationStatus::Expired], true))
            ->modalHeading(fn (RaceApplication $record) => 'อนุมัติ '.$record->displayName())
            ->modalDescription('มียอดต้องชำระ: ผู้สมัครได้อีเมลให้ชำระออนไลน์ภายในกำหนด · ยอด 0: ยืนยันและออกบัตรทันที')
            ->fillForm(fn (RaceApplication $record) => [
                'package_key' => $record->package_key,
                'units' => $record->units,
                'amount' => $record->amount,
                'pay_days' => $record->race->applicationSetting($record->kind, 'pay_days', 3),
                'slot_label' => $record->slot_label,
            ])
            ->schema(fn (RaceApplication $record) => array_values(array_filter([
                $record->kind === RaceApplicationKind::Vendor
                    ? Select::make('package_key')->label('แบบบูธ')->required()->live()
                        ->options(collect($record->race->vendorPackages())->mapWithKeys(fn ($p) => [$p['key'] => $p['name'].' ฿'.number_format($p['price']).($p['capacity'] !== null ? ' · เหลือ '.$record->race->packageRemaining($p['key'], $record->id).' บูธ' : '')]))
                        ->afterStateUpdated(fn ($state, $set, Get $get) => $set('amount', ($record->race->vendorPackage($state)['price'] ?? 0) * max(1, (int) $get('units'))))
                    : null,
                $record->kind === RaceApplicationKind::Vendor
                    ? TextInput::make('units')->label('จำนวนบูธ')->numeric()->minValue(1)->maxValue(10)->required()->live(onBlur: true)
                        ->afterStateUpdated(fn ($state, $set, Get $get) => $set('amount', ($record->race->vendorPackage($get('package_key'))['price'] ?? 0) * max(1, (int) $state)))
                    : null,
                TextInput::make('amount')->label('ยอดที่ต้องชำระ (บาท)')->numeric()->minValue(0)->required()
                    ->helperText('ใส่ 0 ถ้าไม่เก็บเงิน เช่น ร้านผู้สนับสนุน · ชำระออนไลน์ขั้นต่ำ 20 บาท'),
                TextInput::make('pay_days')->label('ให้ชำระภายใน (วัน)')->numeric()->minValue(1)->maxValue(30)->required(),
                TextInput::make('slot_label')->label($record->kind->slotName().' (ไม่บังคับ กำหนดภายหลังได้)')->maxLength(30),
                Textarea::make('message')->label('ข้อความถึงผู้สมัคร (ไม่บังคับ แสดงในอีเมลและหน้าใบสมัคร)')->rows(3)->maxLength(1000),
            ])))
            ->modalSubmitActionLabel('อนุมัติและส่งอีเมล')
            ->action(function (RaceApplication $record, array $data) {
                static::attempt(function () use ($record, $data) {
                    $a = app(RaceApplicationService::class)->approve($record, auth()->user(), $data);
                    Notification::make()
                        ->title($a->isConfirmed() ? 'ยืนยันแล้ว' : 'อนุมัติแล้ว รอชำระ')
                        ->body($a->isConfirmed() ? 'ส่งอีเมลพร้อม'.$a->kind->passName().'ให้ผู้สมัครแล้ว' : 'ส่งอีเมลให้ชำระภายใน '.$a->pay_by->format('d/m/Y H:i').' แล้ว')
                        ->success()->send();
                });
            });
    }

    public static function waitlist(): Action
    {
        return Action::make('waitlist')
            ->label('รายชื่อสำรอง')
            ->icon('heroicon-o-queue-list')
            ->color('info')
            ->visible(fn (RaceApplication $record) => $record->status === RaceApplicationStatus::Submitted)
            ->schema([Textarea::make('message')->label('ข้อความถึงผู้สมัคร (ไม่บังคับ)')->rows(3)->maxLength(1000)])
            ->modalSubmitActionLabel('ย้ายไปรายชื่อสำรองและส่งอีเมล')
            ->action(function (RaceApplication $record, array $data) {
                static::attempt(function () use ($record, $data) {
                    app(RaceApplicationService::class)->waitlist($record, auth()->user(), $data['message'] ?? null);
                    Notification::make()->title('ย้ายไปรายชื่อสำรองแล้ว')->success()->send();
                });
            });
    }

    public static function reject(): Action
    {
        return Action::make('reject')
            ->label('ไม่ผ่าน')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->visible(fn (RaceApplication $record) => in_array($record->status, [RaceApplicationStatus::Submitted, RaceApplicationStatus::Waitlisted], true))
            ->schema([Textarea::make('message')->label('ข้อความถึงผู้สมัคร (ไม่บังคับ)')->rows(3)->maxLength(1000)
                ->placeholder('เช่น ครั้งนี้มีร้านกาแฟครบแล้ว')])
            ->modalSubmitActionLabel('แจ้งผลไม่ผ่าน')
            ->action(function (RaceApplication $record, array $data) {
                static::attempt(function () use ($record, $data) {
                    app(RaceApplicationService::class)->reject($record, auth()->user(), $data['message'] ?? null);
                    Notification::make()->title('แจ้งผลไม่ผ่านแล้ว')->success()->send();
                });
            });
    }

    public static function setSlot(): Action
    {
        return Action::make('setSlot')
            ->label(fn (RaceApplication $record) => $record->kind->slotName())
            ->icon('heroicon-o-hashtag')
            ->color('gray')
            ->visible(fn (RaceApplication $record) => in_array($record->status, [RaceApplicationStatus::Approved, RaceApplicationStatus::Confirmed], true))
            ->schema(fn (RaceApplication $record) => [
                TextInput::make('slot_label')->label($record->kind->slotName())->maxLength(30)->default($record->slot_label)
                    ->rule(fn () => fn ($attr, $value, $fail) => filled($value)
                        && RaceApplication::where('race_id', $record->race_id)->where('kind', $record->kind->value)->where('slot_label', trim($value))->whereKeyNot($record->id)
                            ->whereIn('status', RaceApplicationStatus::holding())->exists()
                            ? $fail($record->kind->slotName().'นี้ใช้กับใบอื่นแล้ว') : null),
            ])
            ->action(function (RaceApplication $record, array $data) {
                $record->update(['slot_label' => filled($data['slot_label']) ? trim($data['slot_label']) : null]);
                Notification::make()->title('บันทึก'.$record->kind->slotName().'แล้ว')->success()->send();
            });
    }

    public static function checkIn(): Action
    {
        return Action::make('checkIn')
            ->label(fn (RaceApplication $record) => $record->checked_in_at ? 'ยกเลิกเช็กอิน' : 'เช็กอิน')
            ->icon('heroicon-o-check-badge')
            ->color(fn (RaceApplication $record) => $record->checked_in_at ? 'gray' : 'success')
            ->visible(fn (RaceApplication $record) => $record->isConfirmed())
            ->requiresConfirmation()
            ->modalDescription(fn (RaceApplication $record) => $record->displayName().' · '.$record->kind->label().($record->kind === RaceApplicationKind::Photographer ? ' · ตรวจบัตรประชาชนให้ตรงกับรูปก่อนให้บัตรช่างภาพ' : ' · ให้สายรัดข้อมือ '.$record->detail('staff_count').' เส้น'))
            ->action(function (RaceApplication $record) {
                $record->update(['checked_in_at' => $record->checked_in_at ? null : now()]);
                Notification::make()->title($record->checked_in_at ? 'เช็กอินแล้ว' : 'ยกเลิกเช็กอินแล้ว')->success()->send();
            });
    }

    public static function recordPayment(): Action
    {
        return Action::make('recordPayment')
            ->label('บันทึกรับชำระ')
            ->icon('heroicon-o-banknotes')
            ->color('success')
            ->visible(fn (RaceApplication $record) => static::isAdmin()
                && in_array($record->status, [RaceApplicationStatus::Approved, RaceApplicationStatus::Expired], true)
                && ! $record->paidPayment()
                && ! $record->isFree())
            ->modalHeading('บันทึกว่าได้รับเงินแล้ว')
            ->modalDescription(fn (RaceApplication $record) => 'ยอดต้องตรงกับ ฿'.number_format((float) $record->amount, 2))
            ->schema([
                TextInput::make('amount')->label('ยอดที่ได้รับ (บาท)')->numeric()->required()->default(fn (RaceApplication $record) => $record->amount),
                Textarea::make('note')->label('หมายเหตุ เช่น เลขอ้างอิงสลิป')->rows(2),
            ])
            ->modalSubmitActionLabel('บันทึกและยืนยัน')
            ->action(function (RaceApplication $record, array $data) {
                static::attempt(function () use ($record, $data) {
                    $payment = app(RaceApplicationPaymentService::class)->recordSuccess(
                        $record, Payment::PROVIDER_MANUAL, (string) $data['amount'], null, auth()->user(), $data['note'] ?? null, ['method' => Payment::METHOD_TRANSFER],
                    );

                    $payment->needs_review
                        ? Notification::make()->title('บันทึกรับเงินแล้ว แต่ยืนยันไม่ได้')->body('บูธแบบนี้เต็มแล้ว รายการถูกทำเครื่องหมายให้คืนเงิน')->warning()->persistent()->send()
                        : Notification::make()->title('ยืนยันแล้ว')->body('ส่งอีเมลพร้อมบัตรให้ผู้สมัครแล้ว')->success()->send();
                });
            });
    }

    public static function refund(): Action
    {
        return Action::make('refund')
            ->label('คืนเงิน')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('warning')
            ->visible(fn (RaceApplication $record) => static::isAdmin() && static::refundable($record) !== null)
            ->modalDescription(fn (RaceApplication $record) => ($p = static::refundable($record))
                ? 'คืน ฿'.number_format((float) $p->amount, 2).' ('.$p->methodLabel().') '.($p->refundableOnline() ? 'ผ่าน Omise' : 'ทีมงานต้องโอนคืนเอง แล้วกดบันทึกที่นี่')
                : null)
            ->schema([Textarea::make('reason')->label('เหตุผล')->required()->rows(2)])
            ->requiresConfirmation()
            ->action(function (RaceApplication $record, array $data) {
                static::attempt(function () use ($record, $data) {
                    $message = app(RaceApplicationPaymentService::class)->refund(static::refundable($record), auth()->user(), $data['reason']);
                    Notification::make()->title('คืนเงินแล้ว')->body($message)->success()->send();
                });
            });
    }

    public static function cancel(): Action
    {
        return Action::make('cancel')
            ->label('ยกเลิกใบนี้')
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->visible(fn (RaceApplication $record) => $record->isOpen() && ($record->status !== RaceApplicationStatus::Confirmed || static::isAdmin()))
            ->schema(fn (RaceApplication $record) => array_values(array_filter([
                Textarea::make('reason')->label('เหตุผล (แจ้งผู้สมัคร)')->required()->rows(2),
                static::refundable($record) ? Toggle::make('refund')->label('คืนเงิน ฿'.number_format((float) static::refundable($record)->amount, 2).' ด้วย')->default(true) : null,
            ])))
            ->requiresConfirmation()
            ->modalDescription('ผู้สมัครได้อีเมลแจ้งยกเลิกพร้อมเหตุผล')
            ->action(function (RaceApplication $record, array $data) {
                static::attempt(function () use ($record, $data) {
                    $refunded = null;

                    if (($data['refund'] ?? false) && ($p = static::refundable($record))) {
                        app(RaceApplicationPaymentService::class)->refund($p, auth()->user(), $data['reason']);
                        $refunded = (float) $p->amount;
                    }

                    app(RaceApplicationService::class)->cancel($record, auth()->user(), $data['reason'], $refunded);
                    Notification::make()->title('ยกเลิกแล้ว')->success()->send();
                });
            });
    }

    protected static function refundable(RaceApplication $record): ?RaceApplicationPayment
    {
        return $record->payments()->where('status', PaymentStatus::Succeeded->value)->whereNull('refunded_at')->latest('id')->first();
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
