<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Services\Payments\Omise\PaymentMethods;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** การชำระค่าบูธหรือค่าลงทะเบียนช่างภาพ แยกจาก race_payments ของผู้แข่ง */
class RaceApplicationPayment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'refunded_at' => 'datetime',
            'payload' => 'array',
            'needs_review' => 'boolean',
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(RaceApplication::class, 'race_application_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function methodLabel(): string
    {
        if ($this->provider === Payment::PROVIDER_MANUAL) {
            return 'บันทึกโดยทีมงาน';
        }

        $label = PaymentMethods::label((string) $this->method);
        $card = $this->payload['card'] ?? null;

        return $card ? $label.' '.strtoupper((string) ($card['brand'] ?? '')).' •'.($card['last_digits'] ?? '') : $label;
    }

    public function refundableOnline(): bool
    {
        return $this->provider === Payment::PROVIDER_OMISE && PaymentMethods::refundable($this->method);
    }

    public function isRefunded(): bool
    {
        return $this->refunded_at !== null;
    }
}
