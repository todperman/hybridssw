<?php

namespace App\Http\Controllers;

use App\Enums\EarningStatus;
use App\Models\Trainer;
use App\Services\PayoutStatementPdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * เปิดใบสรุปจ่าย/ใบแจ้งยอดส่วนแบ่งเป็น PDF
 * แอดมิน/เจ้าหน้าที่ดูได้ทุกคนในสาขาตัวเอง เทรนเนอร์ดูได้เฉพาะของตัวเอง
 */
class PayoutStatementController extends Controller
{
    public function __invoke(Request $request, Trainer $trainer, string $month, PayoutStatementPdf $pdf): Response
    {
        $user = $request->user();
        $isStaff = (bool) $user->role?->canAccessAdminPanel() && ($user->canSeeAllBranches() || $user->branch_id === $trainer->branch_id);

        abort_unless($isStaff || $user->trainer?->id === $trainer->id, 403);
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $month), 404);

        $status = $request->query('status') === 'payable' ? EarningStatus::Payable : EarningStatus::Paid;

        // เทรนเนอร์เห็นเฉพาะฉบับจ่ายแล้ว (ใบแจ้งยอดก่อนโอนเป็นเอกสารภายในของบัญชี)
        abort_if(! $isStaff && $status !== EarningStatus::Paid, 403);

        $result = $pdf->build($trainer, CarbonImmutable::parse($month.'-01'), $status);

        return response($result['pdf'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.$result['filename'].'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
