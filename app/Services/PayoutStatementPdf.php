<?php

namespace App\Services;

use App\Enums\EarningStatus;
use App\Models\Trainer;
use App\Models\TrainerEarning;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

/**
 * ใบสรุปจ่ายส่วนแบ่งเทรนเนอร์ (PDF ฟอนต์ TH Sarabun) สำหรับบัญชี
 * ฉบับ "จ่ายแล้ว" = รายการ paid ของเดือนนั้น ฉบับ "รอจ่าย" = รายการ payable ไว้ตรวจก่อนโอน
 * ใช้ทั้งหลังบ้านและหน้าเทรนเนอร์ (เทรนเนอร์เห็นเฉพาะของตัวเอง)
 */
class PayoutStatementPdf
{
    /** @return array{pdf: string, filename: string, number: string} */
    public function build(Trainer $trainer, CarbonInterface $month, EarningStatus $status): array
    {
        $month = CarbonImmutable::parse($month)->startOfMonth();
        $rows = TrainerEarning::query()
            ->where('trainer_id', $trainer->id)
            ->where('status', $status->value)
            ->whereBetween('earned_at', [$month, $month->endOfMonth()])
            ->with(['reservation.payer.user', 'reservation.participants.user', 'paidBy'])
            ->orderBy('earned_at')
            ->get();

        $number = ($status === EarningStatus::Paid ? 'PS' : 'PQ').'-'.$month->format('Ym').'-'.($trainer->code ?: $trainer->id);
        $summary = TrainerEarningService::summarize($rows);
        $trainer->loadMissing('user', 'branch');

        $html = view('pdf.payout-statement', [
            'trainer' => $trainer,
            'branch' => $trainer->branch,
            'month' => $month,
            'status' => $status,
            'rows' => $rows,
            'summary' => $summary,
            'number' => $number,
            'paidAt' => $rows->max('paid_at'),
            'paidBy' => $rows->first()?->paidBy,
            'note' => $rows->pluck('payout_note')->filter()->unique()->implode(' · '),
        ])->render();

        if ((int) ini_get('memory_limit') !== -1) {
            @ini_set('memory_limit', '512M');
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_left' => 14,
            'margin_right' => 14,
            'margin_top' => 14,
            'margin_bottom' => 18,
            'margin_footer' => 8,
            'tempDir' => storage_path('app/mpdf'),
            'fontDir' => array_merge((new ConfigVariables)->getDefaults()['fontDir'], [resource_path('fonts')]),
            'fontdata' => (new FontVariables)->getDefaults()['fontdata'] + [
                'sarabun' => ['R' => 'THSarabun-Regular.ttf', 'B' => 'THSarabun-Bold.ttf', 'BI' => 'THSarabun-BoldItalic.ttf', 'useOTL' => 0xFF, 'useKashida' => 75],
            ],
            'default_font' => 'sarabun',
            'default_font_size' => 14,
            'autoLangToFont' => false,
            'autoScriptToLang' => false,
        ]);

        $mpdf->SetTitle(($status === EarningStatus::Paid ? 'ใบสรุปจ่ายส่วนแบ่ง ' : 'ใบแจ้งยอดส่วนแบ่งรอจ่าย ').$number);
        $mpdf->SetAuthor(config('app.name'));
        $mpdf->SetHTMLFooter('<table width="100%" style="font-size: 10.5pt; color: #5b676c; border-top: 0.5pt solid #d6dcde;"><tr>'
            .'<td width="60%">'.e(config('app.name')).' · '.e($number).' · พิมพ์เมื่อ '.now()->format('d/m/Y H:i').'</td>'
            .'<td width="40%" style="text-align: right;">หน้า {PAGENO} / {nbpg}</td></tr></table>');
        $mpdf->WriteHTML($html);

        return [
            'pdf' => $mpdf->Output('', 'S'),
            'filename' => $number.'.pdf',
            'number' => $number,
        ];
    }
}
