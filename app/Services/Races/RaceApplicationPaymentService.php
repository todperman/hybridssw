<?php

namespace App\Services\Races;

use App\Enums\PaymentStatus;
use App\Enums\RaceApplicationStatus;
use App\Exceptions\RaceException;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\RaceApplication;
use App\Models\RaceApplicationPayment;
use App\Models\User;
use App\Services\Payments\Omise\OmiseClient;
use App\Services\Payments\Omise\OmiseException;
use App\Services\Payments\Omise\PaymentMethods;
use App\Services\Payments\OmiseGateway;
use App\Services\Payments\PaymentGateways;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * รับชำระค่าบูธและค่าลงทะเบียนช่างภาพ ผ่านบัญชี Omise และช่องทางชุดเดียวกับค่าสมัครแข่ง
 * charge มี metadata.race_application ให้ webhook ตัวเดิมส่งมาที่นี่ บันทึกลง race_application_payments
 *
 * กติกาเดียวกับค่าสมัครแข่ง: ผลชำระตัดสินจากข้อมูลที่ดึงจาก Omise เท่านั้น ผลเดียวกันบันทึกครั้งเดียว
 * ชำระหลังเลยกำหนด ยืนยันได้ถ้าบูธแบบนั้นยังว่าง ไม่งั้นทำเครื่องหมายให้ทีมงานตรวจและคืนเงิน
 */
class RaceApplicationPaymentService
{
    public function __construct(
        protected OmiseClient $omise,
        protected RaceApplicationNotifier $notify,
    ) {}

    public function omise(): ?OmiseGateway
    {
        $gateway = app(PaymentGateways::class)->current();

        return $gateway instanceof OmiseGateway ? $gateway : null;
    }

    /** @return array<string, array<int, string>> */
    public function methods(): array
    {
        return $this->omise()?->methods() ?? [];
    }

    public function promptPay(RaceApplication $application, User $payer): RaceApplicationPayment
    {
        $gateway = $this->requireMethod(Payment::METHOD_PROMPTPAY);

        return DB::transaction(function () use ($application, $payer, $gateway) {
            $a = RaceApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            $this->assertPayable($a);

            $existing = $a->payments()
                ->where('provider', Payment::PROVIDER_OMISE)
                ->where('method', Payment::METHOD_PROMPTPAY)
                ->where('status', PaymentStatus::Pending->value)
                ->latest('id')
                ->first();

            if ($existing && ($existing->payload['qr'] ?? null) && now()->lt($existing->payload['expires_at'] ?? now())) {
                return $existing;
            }

            // QR หมดอายุพร้อมกำหนดชำระ แต่ไม่เกิน 1 วัน (เปิดหน้าใหม่ได้ QR ใหม่)
            $expires = $a->pay_by->copy()->min(now()->addDay());

            $charge = $this->omise->createCharge($this->chargeParams($a, $gateway) + [
                'source[type]' => 'promptpay',
                'expires_at' => $expires->utc()->format('Y-m-d\TH:i:s\Z'),
            ]);

            return $a->payments()->create([
                'user_id' => $payer->id,
                'provider' => Payment::PROVIDER_OMISE,
                'method' => Payment::METHOD_PROMPTPAY,
                'provider_charge_id' => $charge['id'],
                'amount' => $a->amount,
                'status' => PaymentStatus::Pending,
                'payload' => [
                    'qr' => data_get($charge, 'source.scannable_code.image.download_uri'),
                    'expires_at' => $charge['expires_at'] ?? $expires->toIso8601String(),
                ],
            ]);
        });
    }

    /** @return array{status: string, authorize_uri?: string, message?: string, charge: array} */
    public function chargeCard(RaceApplication $application, User $payer, string $token, ?string $ip = null): array
    {
        $this->requireMethod(Payment::METHOD_CARD);

        if (! preg_match('/^tokn_[a-zA-Z0-9_]+$/', $token)) {
            throw new OmiseException('ข้อมูลบัตรไม่ถูกต้อง กรุณากรอกใหม่');
        }

        return $this->charge($application, $payer, Payment::METHOD_CARD, ['card' => $token], $ip);
    }

    public function chargeRedirect(RaceApplication $application, User $payer, string $source, array $sourceParams = [], ?string $ip = null): array
    {
        $method = isset(PaymentMethods::BANKS[$source]) ? PaymentMethods::MOBILE_BANKING : $source;
        $gateway = $this->requireMethod($method);

        if (! in_array($source, $gateway->methods()[$method] ?? [], true)) {
            throw new OmiseException('ช่องทางชำระนี้ยังไม่เปิดใช้');
        }

        $params = ['source[type]' => $source];

        foreach ($sourceParams as $key => $value) {
            $params['source['.$key.']'] = $value;
        }

        return $this->charge($application, $payer, $source, $params, $ip);
    }

    protected function charge(RaceApplication $application, User $payer, string $method, array $params, ?string $ip): array
    {
        $gateway = $this->omise();

        $payment = DB::transaction(function () use ($application, $payer, $method) {
            $a = RaceApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            $this->assertPayable($a);

            return $a->payments()->create([
                'user_id' => $payer->id,
                'provider' => Payment::PROVIDER_OMISE,
                'method' => $method,
                'amount' => $a->amount,
                'status' => PaymentStatus::Pending,
            ]);
        });

        try {
            $charge = $this->omise->createCharge($this->chargeParams($application, $gateway) + $params + array_filter([
                'return_uri' => route('race.application.payment-return', $application->reference),
                'ip' => $ip,
                'metadata[race_application_payment_id]' => (string) $payment->id,
            ]));
        } catch (OmiseException $e) {
            $payment->update(['status' => PaymentStatus::Failed, 'failure_message' => $e->getMessage()]);

            throw $e;
        }

        $payment->update(['provider_charge_id' => $charge['id']]);

        return ['charge' => $charge] + match (true) {
            ($charge['status'] ?? null) === 'pending' && filled($charge['authorize_uri'] ?? null) => ['status' => 'redirect', 'authorize_uri' => $charge['authorize_uri']],
            ($charge['status'] ?? null) === 'successful' => ['status' => 'successful'],
            ($charge['status'] ?? null) === 'pending' => ['status' => 'pending'],
            default => ['status' => 'failed', 'message' => $gateway->failureMessage($charge)],
        };
    }

    /** charge นี้เป็นค่าบูธ/ค่าลงทะเบียนช่างภาพหรือไม่ (webhook ตัวเดียวกับยิมใช้ตัดสิน) */
    public static function owns(string $chargeId, array $charge): bool
    {
        return filled(data_get($charge, 'metadata.race_application'))
            || RaceApplicationPayment::where('provider', Payment::PROVIDER_OMISE)->where('provider_charge_id', $chargeId)->exists();
    }

    public function syncCharge(string $chargeId, ?array $charge = null): void
    {
        $charge ??= $this->omise->retrieveCharge($chargeId);

        $payment = RaceApplicationPayment::where('provider', Payment::PROVIDER_OMISE)->where('provider_charge_id', $chargeId)->first();
        $reference = data_get($charge, 'metadata.race_application');
        $application = $payment?->application ?? ($reference ? RaceApplication::where('reference', $reference)->first() : null);

        if (! $application || ($reference && $reference !== $application->reference)) {
            Log::warning('ข้ามผลชำระ Omise ที่ไม่ตรงกับใบสมัครช่างภาพ/ร้านค้าในระบบ', ['charge' => $chargeId, 'reference' => $reference]);

            return;
        }

        $status = $charge['status'] ?? null;

        if ($status === 'successful' && ($charge['paid'] ?? false)) {
            $amount = strtoupper((string) ($charge['currency'] ?? 'THB')) === 'THB' ? ((int) $charge['amount']) / 100 : 0;
            $this->recordSuccess($application, Payment::PROVIDER_OMISE, $amount, $chargeId, null, null, $this->summary($charge));

            return;
        }

        if (in_array($status, ['failed', 'expired', 'reversed'], true)) {
            $message = $status === 'expired' ? 'QR หมดอายุ' : app(OmiseGateway::class)->failureMessage($charge);
            $this->recordFailure($chargeId, $message, $this->summary($charge));
        }
    }

    public function recordFailure(string $chargeId, ?string $message = null, ?array $payload = null): void
    {
        RaceApplicationPayment::where('provider', Payment::PROVIDER_OMISE)
            ->where('provider_charge_id', $chargeId)
            ->where('status', PaymentStatus::Pending->value)
            ->update(array_filter([
                'status' => PaymentStatus::Failed->value,
                'failure_message' => $message ? mb_substr($message, 0, 250) : null,
                'payload' => $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
            ]));
    }

    /** บันทึกยอดที่ได้รับ ทั้งจาก Omise และทีมงานบันทึกเอง (โอน/เงินสด) */
    public function recordSuccess(
        RaceApplication $application,
        string $provider,
        float|string $amount,
        ?string $chargeId = null,
        ?User $recordedBy = null,
        ?string $note = null,
        ?array $payload = null,
    ): RaceApplicationPayment {
        if ($chargeId) {
            $existing = RaceApplicationPayment::where('provider', $provider)->where('provider_charge_id', $chargeId)->first();

            if ($existing?->status === PaymentStatus::Succeeded) {
                return $existing;
            }
        }

        $amountMatches = bccomp((string) $amount, (string) $application->amount, 2) === 0;

        if ($provider === Payment::PROVIDER_MANUAL && ! $amountMatches) {
            throw new RaceException('ยอดที่บันทึกต้องเท่ากับยอดของใบสมัคร ฿'.number_format((float) $application->amount, 2));
        }

        [$payment, $outcome] = DB::transaction(function () use ($application, $provider, $amount, $chargeId, $recordedBy, $note, $payload, $amountMatches) {
            $a = RaceApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            $alreadyPaid = $a->payments()->where('status', PaymentStatus::Succeeded->value)->where('needs_review', false)->exists();

            if ($alreadyPaid && $provider === Payment::PROVIDER_MANUAL) {
                throw new RaceException('ใบนี้ชำระแล้ว');
            }

            $attributes = [
                'amount' => $amount,
                'status' => PaymentStatus::Succeeded,
                'paid_at' => now(),
                'recorded_by_user_id' => $recordedBy?->id,
                'note' => $note,
                'payload' => $payload,
                'method' => $payload['method'] ?? ($provider === Payment::PROVIDER_MANUAL ? Payment::METHOD_TRANSFER : null),
            ];

            $payment = $chargeId ? RaceApplicationPayment::where('provider', $provider)->where('provider_charge_id', $chargeId)->first() : null;

            if ($payment) {
                $payment->update(array_filter($attributes, fn ($v) => $v !== null));
            } else {
                $payment = $a->payments()->create($attributes + [
                    'user_id' => $a->user_id,
                    'provider' => $provider,
                    'provider_charge_id' => $chargeId,
                ]);
            }

            $outcome = match (true) {
                $alreadyPaid, ! $amountMatches => 'review',
                $a->status === RaceApplicationStatus::Approved && $a->pay_by?->isFuture() => $this->confirm($a),
                in_array($a->status, [RaceApplicationStatus::Approved, RaceApplicationStatus::Expired], true) => $this->confirmLate($a),
                default => 'review',
            };

            if ($outcome === 'review') {
                $payment->update(['needs_review' => true]);
            }

            if ($recordedBy) {
                AuditLog::record('race_application.payment_recorded', $a, null, ['amount' => (string) $amount, 'outcome' => $outcome], $note, $recordedBy);
            }

            return [$payment, $outcome];
        });

        $fresh = $application->fresh(['race', 'user', 'payments']);

        if ($outcome === 'confirmed') {
            $this->notify->confirmed($fresh);
        } elseif ($outcome === 'review') {
            $this->notify->paymentNeedsReview($fresh);
        }

        return $payment->refresh();
    }

    /** คืนเงินเต็มจำนวน บัตรและวอลเล็ตคืนผ่าน Omise ช่องทางอื่นทีมงานโอนคืนเองแล้วบันทึกไว้ */
    public function refund(RaceApplicationPayment $payment, User $admin, string $reason): string
    {
        if (! $admin->isBackOfficeStaff()) {
            throw new RaceException('คืนเงินได้เฉพาะเจ้าหน้าที่หลังบ้าน');
        }

        if ($payment->status !== PaymentStatus::Succeeded || $payment->isRefunded()) {
            throw new RaceException('รายการนี้คืนเงินไม่ได้หรือคืนไปแล้ว');
        }

        $providerRefundId = null;
        $message = 'บันทึกว่าโอนคืนให้ผู้ชำระแล้ว';

        if ($payment->refundableOnline() && $payment->provider_charge_id) {
            try {
                $result = $this->omise->refund($payment->provider_charge_id, (int) round(((float) $payment->amount) * 100), [
                    'race_application_payment' => (string) $payment->id,
                    'race_application' => $payment->application->reference,
                ]);
                $providerRefundId = $result['id'] ?? null;
                $message = 'สั่งคืนเงินผ่าน Omise แล้ว เงินจะเข้าบัตร/วอลเล็ตเดิมตามรอบของผู้ออกบัตร';
            } catch (OmiseException $e) {
                throw new RaceException('Omise คืนเงินไม่สำเร็จ: '.$e->getMessage());
            }
        }

        $payment->update([
            'refunded_amount' => $payment->amount,
            'refunded_at' => now(),
            'provider_refund_id' => $providerRefundId,
            'needs_review' => false,
            'note' => trim(($payment->note ? $payment->note.' · ' : '').'คืนเงิน: '.$reason),
        ]);

        AuditLog::record('race_application.refunded', $payment->application, null, ['amount' => (string) $payment->amount, 'payment' => $payment->id], $reason, $admin);

        return $message;
    }

    protected function confirm(RaceApplication $a): string
    {
        $a->update(['status' => RaceApplicationStatus::Confirmed, 'confirmed_at' => now(), 'pay_by' => null, 'closed_at' => null, 'close_reason' => null]);

        return 'confirmed';
    }

    /** จ่ายหลังเลยกำหนด: ยืนยันได้ถ้าบูธแบบนั้น (หรือจำนวนช่างภาพ) ยังว่าง */
    protected function confirmLate(RaceApplication $a): string
    {
        $race = $a->race()->lockForUpdate()->firstOrFail();
        $full = $a->package_key
            ? (($left = $race->packageRemaining($a->package_key, $a->id)) !== null && $left < $a->units)
            : (($left = $race->photographerRemaining()) !== null && $left < 1);

        if ($full) {
            $a->update(['status' => RaceApplicationStatus::Expired]);

            return 'review';
        }

        return $this->confirm($a);
    }

    protected function assertPayable(RaceApplication $a): void
    {
        if (! $a->canPayNow()) {
            throw new OmiseException('ใบสมัครนี้ไม่อยู่ในสถานะรอชำระแล้ว');
        }

        if ($a->payments()->where('status', PaymentStatus::Succeeded->value)->exists()) {
            throw new OmiseException('ใบนี้ชำระแล้ว');
        }

        $satang = (int) round(((float) $a->amount) * 100);

        if ($satang < OmiseGateway::MIN_AMOUNT || $satang > OmiseGateway::MAX_AMOUNT) {
            throw new OmiseException('ยอดชำระต้องอยู่ระหว่าง 20 ถึง 150,000 บาท');
        }
    }

    protected function requireMethod(string $method): OmiseGateway
    {
        $gateway = $this->omise();

        if (! $gateway || ! isset($gateway->methods()[$method])) {
            throw new OmiseException('ช่องทางชำระนี้ยังไม่เปิดใช้');
        }

        return $gateway;
    }

    protected function chargeParams(RaceApplication $a, OmiseGateway $gateway): array
    {
        $a->loadMissing('race');

        return [
            'amount' => $gateway->satang($a->amount),
            'currency' => 'thb',
            // ขึ้นต้นด้วย "Package" เหมือนค่าสมัครแข่งและยิม (เจ้าของขอ 15 ธ.ค. 2569)
            'description' => mb_substr('Package Hybrid Race '.$a->race->edition.' '.$a->reference.' '.$a->kind->label().($a->package_name ? ' '.$a->package_name : ''), 0, 250),
            'metadata[race_application]' => $a->reference,
        ];
    }

    protected function summary(array $charge): array
    {
        return array_filter([
            'id' => $charge['id'] ?? null,
            'status' => $charge['status'] ?? null,
            'amount' => $charge['amount'] ?? null,
            'currency' => $charge['currency'] ?? null,
            'paid_at' => $charge['paid_at'] ?? null,
            'failure_code' => $charge['failure_code'] ?? null,
            'livemode' => $charge['livemode'] ?? null,
            'method' => isset($charge['card']) ? Payment::METHOD_CARD : data_get($charge, 'source.type'),
            'card' => isset($charge['card']) ? array_filter([
                'brand' => data_get($charge, 'card.brand'),
                'last_digits' => data_get($charge, 'card.last_digits'),
            ]) : null,
        ], fn ($v) => $v !== null);
    }
}
