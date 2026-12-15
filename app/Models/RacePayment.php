<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Services\Payments\Omise\PaymentMethods;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** การชำระค่าสมัครแข่ง แยกจาก payments ของการจองยิม */
class RacePayment extends Model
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

    public function entry(): BelongsTo
    {
        return $this->belongsTo(RaceEntry::class, 'race_entry_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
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
