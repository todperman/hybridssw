<?php

namespace App\Livewire\Race;

use App\Enums\PaymentStatus;
use App\Enums\RaceApplicationStatus;
use App\Exceptions\RaceException;
use App\Models\Payment;
use App\Models\RaceApplication;
use App\Models\RaceApplicationPayment;
use App\Services\Payments\Omise\OmiseException;
use App\Services\Races\RaceApplicationPaymentService;
use App\Services\Races\RaceApplicationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * หน้าใบสมัครช่างภาพ/ร้านค้าของผู้สมัคร: สถานะ ข้อความจากทีมงาน ชำระค่าธรรมเนียม บัตรพร้อม QR และถอนใบสมัคร
 * เปิดได้เฉพาะบัญชีที่สมัคร (ทีมงานดูในหลังบ้าน)
 */
class ApplicationPage extends Component
{
    public string $reference;

    public string $method = '';

    public string $walletPhone = '';

    public ?string $error = null;

    public int $lastSyncAt = 0;

    public function mount(string $reference): void
    {
        $this->reference = $reference;
        abort_unless($this->application->isOwnedBy(Auth::user()), 404);

        $methods = $this->omiseMethods;
        $this->method = isset($methods['promptpay']) ? 'promptpay' : (string) array_key_first($methods);
    }

    #[Computed]
    public function application(): RaceApplication
    {
        return RaceApplication::where('reference', $this->reference)->with(['race', 'payments', 'user'])->firstOrFail();
    }

    #[Computed]
    public function omiseMethods(): array
    {
        return app(RaceApplicationPaymentService::class)->methods();
    }

    #[Computed]
    public function omise()
    {
        return app(RaceApplicationPaymentService::class)->omise();
    }

    #[Computed]
    public function activeQr(): ?RaceApplicationPayment
    {
        return $this->application->payments
            ->where('provider', Payment::PROVIDER_OMISE)
            ->where('method', Payment::METHOD_PROMPTPAY)
            ->where('status', PaymentStatus::Pending)
            ->filter(fn (RaceApplicationPayment $p) => filled($p->payload['qr'] ?? null) && now()->lt($p->payload['expires_at'] ?? now()))
            ->sortByDesc('id')
            ->first();
    }

    #[Computed]
    public function pendingRedirect(): ?RaceApplicationPayment
    {
        return $this->application->payments
            ->filter(fn (RaceApplicationPayment $p) => $p->provider === Payment::PROVIDER_OMISE
                && $p->status === PaymentStatus::Pending
                && filled($p->provider_charge_id)
                && ! in_array($p->method, [Payment::METHOD_PROMPTPAY, Payment::METHOD_CARD], true))
            ->sortByDesc('id')
            ->first();
    }

    #[Computed]
    public function lastFailure(): ?RaceApplicationPayment
    {
        $latest = $this->application->payments->where('provider', Payment::PROVIDER_OMISE)->sortByDesc('id')->first();

        return $latest?->status === PaymentStatus::Failed ? $latest : null;
    }

    /** wire:poll ขณะรอชำระ: ปิดใบที่เลยกำหนด และถามผลจาก Omise ถ้า webhook ยังไม่มา */
    public function refreshStatus(RaceApplicationService $applications, RaceApplicationPaymentService $payments): void
    {
        $a = $this->application;

        if ($a->status !== RaceApplicationStatus::Approved) {
            return;
        }

        if ($a->pay_by?->isPast()) {
            $applications->expire($a);
            unset($this->application);

            return;
        }

        $pending = $a->payments->filter(fn (RaceApplicationPayment $p) => $p->provider === Payment::PROVIDER_OMISE
            && $p->status === PaymentStatus::Pending && filled($p->provider_charge_id));

        if ($pending->isNotEmpty() && time() - $this->lastSyncAt >= 10) {
            $this->lastSyncAt = time();
            $this->syncPending($payments, $pending);
        }
    }

    public function setMethod(string $method): void
    {
        if (isset($this->omiseMethods[$method])) {
            $this->method = $method;
            $this->error = null;
        }
    }

    public function startPayment(RaceApplicationPaymentService $payments): void
    {
        $this->error = null;

        if (! $this->application->canPayNow() || ! $this->allowAttempt('qr', 10)) {
            return;
        }

        try {
            $payments->promptPay($this->application, Auth::user());
        } catch (OmiseException $e) {
            $this->error = $e->getMessage();
        } catch (\Throwable $e) {
            Log::error('เริ่มชำระค่าบูธ/ค่าลงทะเบียนช่างภาพไม่สำเร็จ', ['reference' => $this->reference, 'error' => $e->getMessage()]);
            $this->error = 'เปิดหน้าชำระเงินไม่สำเร็จ ลองอีกครั้งในอีกสักครู่';
        }

        unset($this->application, $this->activeQr);
    }

    public function payByCard(string $token, RaceApplicationPaymentService $payments): void
    {
        $this->error = null;

        if (! $this->omise || ! $this->application->canPayNow() || ! $this->allowAttempt('card', 5)) {
            return;
        }

        $this->syncPromptPay($payments);

        if (! $this->application->canPayNow()) {
            return;
        }

        $this->handleCharge($payments, fn () => $payments->chargeCard($this->application, Auth::user(), $token, request()->ip()));
    }

    public function payRedirect(string $source, RaceApplicationPaymentService $payments): void
    {
        $this->error = null;

        if (! $this->omise || ! $this->application->canPayNow() || ! $this->allowAttempt('redirect', 5)) {
            return;
        }

        $params = [];

        if ($source === Payment::METHOD_TRUEMONEY) {
            $phone = preg_replace('/\D+/', '', $this->walletPhone);

            if (! preg_match('/^0\d{9}$/', $phone)) {
                $this->error = 'กรอกเบอร์ TrueMoney Wallet 10 หลัก ขึ้นต้นด้วย 0';

                return;
            }

            $params['phone_number'] = $phone;
        }

        $this->syncPromptPay($payments);

        if (! $this->application->canPayNow()) {
            return;
        }

        $this->handleCharge($payments, fn () => $payments->chargeRedirect($this->application, Auth::user(), $source, $params, request()->ip()));
    }

    public function withdraw(RaceApplicationService $applications): void
    {
        $this->error = null;

        try {
            $applications->withdraw($this->application, Auth::user());
        } catch (RaceException $e) {
            $this->error = $e->getMessage();

            return;
        }

        unset($this->application);
        session()->flash('race_info', 'ยกเลิกใบสมัครแล้ว');
    }

    protected function handleCharge(RaceApplicationPaymentService $payments, \Closure $charge): void
    {
        try {
            $result = $charge();
        } catch (OmiseException $e) {
            $this->error = $e->getMessage();
            unset($this->application);

            return;
        } catch (\Throwable $e) {
            Log::error('ชำระค่าบูธ/ค่าลงทะเบียนช่างภาพไม่สำเร็จ', ['reference' => $this->reference, 'error' => $e->getMessage()]);
            $this->error = 'ระบบชำระเงินขัดข้อง ยังไม่มีการตัดเงิน ลองใหม่อีกครั้ง';

            return;
        }

        if ($result['status'] === 'redirect') {
            $this->redirect($result['authorize_uri']);

            return;
        }

        if ($result['status'] === 'failed') {
            $payments->recordFailure($result['charge']['id'], $result['message']);
            $this->error = 'ชำระไม่สำเร็จ: '.$result['message'];
        } else {
            $this->syncPending($payments, collect([(object) ['provider_charge_id' => $result['charge']['id']]]));
        }

        unset($this->application, $this->pendingRedirect);
    }

    protected function allowAttempt(string $action, int $perMinute): bool
    {
        $key = 'race-app-pay:'.$action.':'.Auth::id();

        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            $this->error = 'ลองบ่อยเกินไป กรุณารอ '.RateLimiter::availableIn($key).' วินาที';

            return false;
        }

        RateLimiter::hit($key, 60);

        return true;
    }

    protected function syncPromptPay(RaceApplicationPaymentService $payments): void
    {
        $this->syncPending($payments, $this->application->payments->filter(
            fn (RaceApplicationPayment $p) => $p->method === Payment::METHOD_PROMPTPAY && $p->status === PaymentStatus::Pending && filled($p->provider_charge_id)
        ));
    }

    protected function syncPending(RaceApplicationPaymentService $payments, iterable $pending): void
    {
        foreach ($pending as $payment) {
            try {
                $payments->syncCharge($payment->provider_charge_id);
            } catch (\Throwable $e) {
                Log::warning('ตรวจสถานะ Omise ของใบสมัครช่างภาพ/ร้านค้าไม่สำเร็จ', ['reference' => $this->reference, 'error' => $e->getMessage()]);
            }
        }

        unset($this->application, $this->activeQr, $this->lastFailure);
    }

    public function render()
    {
        return view('livewire.race.application-page')->layout('layouts.race', [
            'race' => $this->application->race,
            'title' => 'ใบสมัคร'.$this->application->kind->label().' '.$this->application->reference,
            'noindex' => true,
        ]);
    }
}
