<?php

namespace App\Http\Controllers;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\RaceEntry;
use App\Services\Races\RacePaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

/** ธนาคารหรือแอปพาผู้ชำระค่าสมัครแข่งกลับมาที่นี่ ถามผลจาก Omise ทันทีแล้วพากลับหน้าใบสมัคร */
class RaceOmiseReturnController extends Controller
{
    public function __invoke(string $reference, RacePaymentService $payments): RedirectResponse
    {
        $entry = RaceEntry::where('reference', $reference)->with('athletes')->firstOrFail();

        abort_unless($entry->isVisibleTo(auth()->user()), 404);

        $pending = $entry->payments()
            ->where('provider', Payment::PROVIDER_OMISE)
            ->where('status', PaymentStatus::Pending->value)
            ->whereNotNull('provider_charge_id')
            ->get();

        foreach ($pending as $payment) {
            try {
                $payments->syncCharge($payment->provider_charge_id);
            } catch (\Throwable $e) {
                Log::warning('ตรวจผลชำระค่าสมัครแข่งไม่สำเร็จ', ['reference' => $reference, 'error' => $e->getMessage()]);
            }
        }

        $entry->refresh();
        $latest = $entry->payments()->where('provider', Payment::PROVIDER_OMISE)->latest('id')->first();

        $message = match (true) {
            $entry->isConfirmed() => ['success', 'ชำระเงินสำเร็จ ใบสมัครของคุณได้รับการยืนยันแล้ว'],
            $latest?->status === PaymentStatus::Failed => ['error', 'ชำระไม่สำเร็จ: '.($latest->failure_message ?: 'กรุณาลองใหม่')],
            default => ['info', 'กำลังรอผลจากธนาคาร หน้านี้จะอัปเดตเองเมื่อได้ผล'],
        };

        return redirect()->route('race.entry', $reference)->with('race_'.$message[0], $message[1]);
    }
}
