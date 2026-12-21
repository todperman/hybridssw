<?php

namespace App\Http\Controllers;

use App\Models\RaceCouponBatch;
use App\Support\RaceCouponBatchExport;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * บัตรโค้ดสำหรับพิมพ์แจก หน้าละ 10 ใบ (A4) แต่ละใบมีโค้ดและ QR ที่เปิดหน้าสมัครพร้อมใส่โค้ดให้
 * เปิดจากหลังบ้านเท่านั้น (ผู้ดูแลระบบ) สั่งพิมพ์หรือบันทึกเป็น PDF จากเบราว์เซอร์
 */
class RaceCouponCardsController extends Controller
{
    public function __invoke(Request $request, RaceCouponBatch $batch): View
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $batch->load('race');
        $unused = $request->boolean('unused');
        $codes = $batch->codes()
            ->with('race')
            ->when($unused, fn ($q) => $q->where('is_active', true)->whereDoesntHave('holdingEntries'))
            ->get();

        return view('race.coupon-cards', [
            'batch' => $batch,
            'race' => $batch->race,
            'codes' => $codes,
            'unused' => $unused,
            'total' => $batch->codeCount(),
            'until' => RaceCouponBatchExport::validUntil($batch),
            'categories' => $batch->categoryLabel(),
            'host' => preg_replace('~^https?://~', '', rtrim(config('app.url'), '/')),
        ]);
    }
}
