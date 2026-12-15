<?php

namespace App\Services\Races;

use App\Enums\PaymentStatus;
use App\Enums\RaceEntryStatus;
use App\Exceptions\RaceException;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\Race;
use App\Models\RaceCategory;
use App\Models\RaceEntry;
use App\Models\RacePayment;
use App\Models\User;
use App\Services\Payments\Omise\OmiseClient;
use App\Services\Payments\Omise\OmiseException;
use App\Services\Payments\Omise\PaymentMethods;
use App\Services\Payments\OmiseGateway;
use App\Services\Payments\PaymentGateways;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * รับชำระค่าสมัครแข่งผ่าน Omise (หรือทีมงานบันทึกเองเมื่อใช้โหมด manual) และคืนเงิน
 *
 * ใช้ตัวเชื่อม Omise และช่องทางชุดเดียวกับการจองยิม แต่บันทึกลง race_payments
 * charge ของงานแข่งมี metadata.race_entry ให้ webhook ตัวเดิมส่งต่อมาที่นี่
 *
 * กติกาที่ห้ามพัง (เหมือนฝั่งยิม)
 * - ผลชำระตัดสินจากข้อมูลที่ดึงจาก Omise ด้วย secret key เท่านั้น
 * - ผลเดียวกันมากี่ครั้งก็บันทึกครั้งเดียว (unique provider + provider_charge_id)
 * - ชำระสำเร็จหลังหมดเวลา ยืนยันได้เฉพาะเมื่อประเภทนั้นยังมีที่ ไม่งั้นทำเครื่องหมายให้ทีมงานตรวจและคืนเงิน
 */
class RacePaymentService
{
    public function __construct(
        protected OmiseClient $omise,
        protected RaceNotifier $notify,
    ) {}

    /** Omise ที่ใช้อยู่ หรือ null ถ้าระบบตั้งเป็นโหมดบันทึกเอง */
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

    /**
     * QR พร้อมเพย์ของใบสมัครนี้ ใช้ QR เดิมถ้ายังไม่หมดอายุ
     */
    public function promptPay(RaceEntry $entry, User $payer): RacePayment
    {
        $gateway = $this->requireMethod(Payment::METHOD_PROMPTPAY);

        return DB::transaction(function () use ($entry, $payer, $gateway) {
            $entry = RaceEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $this->assertPayable($entry);

            $existing = $entry->payments()
                ->where('provider', Payment::PROVIDER_OMISE)
                ->where('method', Payment::METHOD_PROMPTPAY)
                ->where('status', PaymentStatus::Pending->value)
                ->latest('id')
                ->first();

            if ($existing && ($existing->payload['qr'] ?? null) && now()->lt($existing->payload['expires_at'] ?? now())) {
                return $existing;
            }

            $charge = $this->omise->createCharge($this->chargeParams($entry, $gateway) + [
                'source[type]' => 'promptpay',
                'expires_at' => $entry->hold_expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
            ]);

            return $entry->payments()->create([
                'user_id' => $payer->id,
                'provider' => Payment::PROVIDER_OMISE,
                'method' => Payment::METHOD_PROMPTPAY,
                'provider_charge_id' => $charge['id'],
                'amount' => $entry->amount,
                'status' => PaymentStatus::Pending,
                'payload' => [
                    'qr' => data_get($charge, 'source.scannable_code.image.download_uri'),
                    'expires_at' => $charge['expires_at'] ?? $entry->hold_expires_at->toIso8601String(),
                ],
            ]);
        });
    }

    /** @return array{status: string, authorize_uri?: string, message?: string, charge: array} */
    public function chargeCard(RaceEntry $entry, User $payer, string $token, ?string $ip = null): array
    {
        $this->requireMethod(Payment::METHOD_CARD);

        if (! preg_match('/^tokn_[a-zA-Z0-9_]+$/', $token)) {
            throw new OmiseException('ข้อมูลบัตรไม่ถูกต้อง กรุณากรอกใหม่');
        }

        return $this->charge($entry, $payer, Payment::METHOD_CARD, ['card' => $token], $ip);
    }

    /** Mobile Banking, Rabbit LINE Pay, TrueMoney: พาไปยืนยันที่อื่นแล้วกลับมาหน้ารับผล */
    public function chargeRedirect(RaceEntry $entry, User $payer, string $source, array $sourceParams = [], ?string $ip = null): array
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

        return $this->charge($entry, $payer, $source, $params, $ip);
    }

    protected function charge(RaceEntry $entry, User $payer, string $method, array $params, ?string $ip): array
    {
        $gateway = $this->omise();

        $payment = DB::transaction(function () use ($entry, $payer, $method) {
            $entry = RaceEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $this->assertPayable($entry);

            return $entry->payments()->create([
                'user_id' => $payer->id,
                'provider' => Payment::PROVIDER_OMISE,
                'method' => $method,
                'amount' => $entry->amount,
                'status' => PaymentStatus::Pending,
            ]);
        });

        try {
            $charge = $this->omise->createCharge($this->chargeParams($entry, $gateway) + $params + array_filter([
                'return_uri' => route('race.payment-return', $entry->reference),
                'ip' => $ip,
                'metadata[race_payment_id]' => (string) $payment->id,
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

    /** charge นี้เป็นของงานแข่งหรือไม่ (webhook ตัวเดียวกับยิมใช้ตัดสินว่าจะส่งมาที่นี่) */
    public static function owns(string $chargeId, array $charge): bool
    {
        return filled(data_get($charge, 'metadata.race_entry'))
            || RacePayment::where('provider', Payment::PROVIDER_OMISE)->where('provider_charge_id', $chargeId)->exists();
    }

    /**
     * ดึงสถานะ charge จาก Omise แล้วบันทึกผล เรียกซ้ำกี่ครั้งก็ได้ผลเดิม
     *
     * @param  array|null  $charge  charge ที่เพิ่งดึงจาก Omise มาแล้ว (จาก webhook) ไม่ต้องดึงซ้ำ
     */
    public function syncCharge(string $chargeId, ?array $charge = null): void
    {
        $charge ??= $this->omise->retrieveCharge($chargeId);

        $payment = RacePayment::where('provider', Payment::PROVIDER_OMISE)->where('provider_charge_id', $chargeId)->first();
        $reference = data_get($charge, 'metadata.race_entry');
        $entry = $payment?->entry ?? ($reference ? RaceEntry::where('reference', $reference)->first() : null);

        if (! $entry || ($reference && $reference !== $entry->reference)) {
            Log::warning('ข้ามผลชำระ Omise ที่ไม่ตรงกับใบสมัครแข่งในระบบ', ['charge' => $chargeId, 'reference' => $reference]);

            return;
        }

        $status = $charge['status'] ?? null;

        if ($status === 'successful' && ($charge['paid'] ?? false)) {
            $amount = strtoupper((string) ($charge['currency'] ?? 'THB')) === 'THB' ? ((int) $charge['amount']) / 100 : 0;
            $this->recordSuccess($entry, Payment::PROVIDER_OMISE, $amount, $chargeId, null, null, $this->summary($charge));

            return;
        }

        if (in_array($status, ['failed', 'expired', 'reversed'], true)) {
            $message = $status === 'expired' ? 'QR หมดอายุ' : app(OmiseGateway::class)->failureMessage($charge);
            $this->recordFailure($chargeId, $message, $this->summary($charge));
        }
    }

    public function recordFailure(string $chargeId, ?string $message = null, ?array $payload = null): void
    {
        RacePayment::where('provider', Payment::PROVIDER_OMISE)
            ->where('provider_charge_id', $chargeId)
            ->where('status', PaymentStatus::Pending->value)
            ->update(array_filter([
                'status' => PaymentStatus::Failed->value,
                'failure_message' => $message ? mb_substr($message, 0, 250) : null,
                'payload' => $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
            ]));
    }

    /**
     * บันทึกยอดที่ได้รับ ใช้ทั้ง Omise และทีมงานบันทึกเอง (โอนเงิน/เงินสด)
     */
    public function recordSuccess(
        RaceEntry $entry,
        string $provider,
        float|string $amount,
        ?string $chargeId = null,
        ?User $recordedBy = null,
        ?string $note = null,
        ?array $payload = null,
    ): RacePayment {
        if ($chargeId) {
            $existing = RacePayment::where('provider', $provider)->where('provider_charge_id', $chargeId)->first();

            if ($existing?->status === PaymentStatus::Succeeded) {
                return $existing;
            }
        }

        $amountMatches = bccomp((string) $amount, (string) $entry->amount, 2) === 0;

        if ($provider === Payment::PROVIDER_MANUAL && ! $amountMatches) {
            throw new RaceException('ยอดที่บันทึกต้องเท่ากับยอดของใบสมัคร ฿'.number_format((float) $entry->amount, 2));
        }

        [$payment, $outcome] = DB::transaction(function () use ($entry, $provider, $amount, $chargeId, $recordedBy, $note, $payload, $amountMatches) {
            $e = RaceEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $alreadyPaid = $e->payments()->where('status', PaymentStatus::Succeeded->value)->where('needs_review', false)->exists();

            if ($alreadyPaid && $provider === Payment::PROVIDER_MANUAL) {
                throw new RaceException('ใบสมัครนี้ชำระแล้ว');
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

            $payment = $chargeId
                ? RacePayment::where('provider', $provider)->where('provider_charge_id', $chargeId)->first()
                : null;

            if ($payment) {
                $payment->update(array_filter($attributes, fn ($v) => $v !== null));
            } else {
                $payment = $e->payments()->create($attributes + [
                    'user_id' => $e->user_id,
                    'provider' => $provider,
                    'provider_charge_id' => $chargeId,
                ]);
            }

            $outcome = match (true) {
                $alreadyPaid, ! $amountMatches => 'review',
                $e->status === RaceEntryStatus::PendingPayment && $e->hold_expires_at?->isFuture() => $this->confirm($e),
                in_array($e->status, [RaceEntryStatus::PendingPayment, RaceEntryStatus::Expired], true) => $this->confirmLate($e),
                default => 'review',
            };

            if ($outcome === 'review') {
                $payment->update(['needs_review' => true]);
            }

            if ($recordedBy) {
                AuditLog::record('race_entry.payment_recorded', $e, null, ['amount' => (string) $amount, 'outcome' => $outcome], $note, $recordedBy);
            }

            return [$payment, $outcome];
        });

        $fresh = $entry->fresh(['race', 'category', 'athletes.user', 'user']);

        if ($outcome === 'confirmed') {
            $this->notify->confirmed($fresh);
        } elseif ($outcome === 'review') {
            $this->notify->paymentNeedsReview($fresh);
        }

        return $payment->refresh();
    }

    /**
     * คืนเงินรายการนี้เต็มจำนวน บัตรและวอลเล็ตคืนผ่าน Omise ช่องทางอื่นทีมงานโอนคืนเองแล้วบันทึกไว้ที่นี่
     *
     * @return string ข้อความบอกผลให้ทีมงาน
     */
    public function refund(RacePayment $payment, User $admin, string $reason): string
    {
        if ($payment->status !== PaymentStatus::Succeeded || $payment->isRefunded()) {
            throw new RaceException('รายการนี้คืนเงินไม่ได้หรือคืนไปแล้ว');
        }

        $providerRefundId = null;
        $message = 'บันทึกว่าโอนคืนให้ผู้ชำระแล้ว';

        if ($payment->refundableOnline() && $payment->provider_charge_id) {
            try {
                $result = $this->omise->refund($payment->provider_charge_id, (int) round(((float) $payment->amount) * 100), [
                    'race_payment' => (string) $payment->id,
                    'race_entry' => $payment->entry->reference,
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

        AuditLog::record('race_entry.refunded', $payment->entry, null, ['amount' => (string) $payment->amount, 'payment' => $payment->id], $reason, $admin);

        return $message;
    }

    protected function confirm(RaceEntry $e): string
    {
        $e->update(['status' => RaceEntryStatus::Confirmed, 'confirmed_at' => now()]);

        return 'confirmed';
    }

    /** จ่ายหลังหมดเวลา: ยืนยันได้ถ้างานและประเภทนั้นยังมีที่ว่าง */
    protected function confirmLate(RaceEntry $e): string
    {
        $race = Race::whereKey($e->race_id)->lockForUpdate()->firstOrFail();
        $category = RaceCategory::whereKey($e->race_category_id)->lockForUpdate()->firstOrFail();
        $raceFull = $race->capacity !== null && $race->holdingEntries()->whereKeyNot($e->id)->count() >= $race->capacity;
        $categoryFull = $category->capacity !== null && $category->holdingQuery()->whereKeyNot($e->id)->count() >= $category->capacity;

        if ($raceFull || $categoryFull) {
            $e->update(['status' => RaceEntryStatus::Expired]);

            return 'review';
        }

        return $this->confirm($e);
    }

    protected function assertPayable(RaceEntry $entry): void
    {
        if (! $entry->canPayNow()) {
            throw new OmiseException('ใบสมัครนี้ไม่อยู่ในสถานะรอชำระเงินแล้ว');
        }

        if ($entry->payments()->where('status', PaymentStatus::Succeeded->value)->exists()) {
            throw new OmiseException('ใบสมัครนี้ชำระแล้ว');
        }

        $satang = (int) round(((float) $entry->amount) * 100);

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

    protected function chargeParams(RaceEntry $entry, OmiseGateway $gateway): array
    {
        $entry->loadMissing('race', 'category');

        return [
            'amount' => $gateway->satang($entry->amount),
            'currency' => 'thb',
            // ขึ้นต้นด้วย "Package" ทั้งยิมและงานแข่ง (เจ้าของขอ 15 ธ.ค. 2569)
            'description' => mb_substr('Package Hybrid Race '.$entry->race->edition.' '.$entry->reference.' '.$entry->category->name, 0, 250),
            'metadata[race_entry]' => $entry->reference,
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
