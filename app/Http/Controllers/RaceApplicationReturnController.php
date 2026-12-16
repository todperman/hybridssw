<?php

namespace App\Http\Controllers;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\RaceApplication;
use App\Services\Races\RaceApplicationPaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

/** ธนาคารหรือแอปพาผู้ชำระค่าบูธ/ค่าลงทะเบียนช่างภาพกลับมาที่นี่ ถามผลจาก Omise แล้วพากลับหน้าใบสมัคร */
class RaceApplicationReturnController extends Controller
{
    public function __invoke(string $reference, RaceApplicationPaymentService $payments): RedirectResponse
    {
        $application = RaceApplication::where('reference', $reference)->firstOrFail();

        abort_unless($application->isOwnedBy(auth()->user()), 404);

        $pending = $application->payments()
            ->where('provider', Payment::PROVIDER_OMISE)
            ->where('status', PaymentStatus::Pending->value)
            ->whereNotNull('provider_charge_id')
            ->get();

        foreach ($pending as $payment) {
            try {
                $payments->syncCharge($payment->provider_charge_id);
            } catch (\Throwable $e) {
                Log::warning('ตรวจผลชำระของใบสมัครช่างภาพ/ร้านค้าไม่สำเร็จ', ['reference' => $reference, 'error' => $e->getMessage()]);
            }
        }

        $application->refresh();
        $latest = $application->payments()->where('provider', Payment::PROVIDER_OMISE)->latest('id')->first();

        $message = match (true) {
            $application->isConfirmed() => ['success', 'ชำระเงินสำเร็จ ใบสมัครของคุณได้รับการยืนยันแล้ว'],
            $latest?->status === PaymentStatus::Failed => ['error', 'ชำระไม่สำเร็จ: '.($latest->failure_message ?: 'กรุณาลองใหม่')],
            default => ['info', 'กำลังรอผลจากธนาคาร หน้านี้จะอัปเดตเองเมื่อได้ผล'],
        };

        return redirect()->route('race.application', $reference)->with('race_'.$message[0], $message[1]);
    }
}
