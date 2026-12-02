{{-- ใบสรุปจ่ายส่วนแบ่งเทรนเนอร์ (mPDF: ตาราง + CSS พื้นฐาน ฟอนต์ TH Sarabun) --}}
@php($paid = $status === \App\Enums\EarningStatus::Paid)
@php($bank = $trainer->bank())
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<style>
    body { font-family: sarabun; font-size: 14pt; color: #1c2f3a; line-height: 1.3; }
    h1 { font-size: 22pt; color: #00334a; margin: 0; }
    h2 { font-size: 15pt; color: #007595; margin: 14pt 0 4pt; border-bottom: 1pt solid #2bbbd7; padding-bottom: 2pt; }
    p { margin: 0 0 3pt; }
    table { border-collapse: collapse; width: 100%; }
    .muted { color: #5b676c; }
    .small { font-size: 11.5pt; }
    .right { text-align: right; }
    .center { text-align: center; }
    .head td { vertical-align: top; }
    .badge { display: inline-block; border-radius: 8pt; padding: 1pt 10pt; font-size: 12pt; font-weight: bold; color: #fff; background: {{ $paid ? '#059669' : '#d97706' }}; }
    .info td { padding: 2pt 6pt; vertical-align: top; }
    .info td.k { width: 22%; color: #5b676c; }
    .box { border: 0.6pt solid #d6dcde; border-radius: 5pt; padding: 6pt 8pt; }
    .bank { border: 1pt solid #007595; background: #eaf5f8; border-radius: 5pt; padding: 7pt 10pt; }
    .bank .acc { font-size: 19pt; font-weight: bold; letter-spacing: 1pt; color: #00334a; }
    .grid th { padding: 4pt 5pt; border: 0.5pt solid #b9c4c9; background: #e8eef1; color: #00334a; font-size: 12.5pt; text-align: center; }
    .grid td { padding: 3pt 5pt; border: 0.5pt solid #d6dcde; vertical-align: top; font-size: 12.5pt; }
    .grid tfoot td { background: #f1f5f7; font-weight: bold; }
    .sign td { width: 33%; text-align: center; padding-top: 30pt; font-size: 12.5pt; }
    .sign .line { border-top: 0.6pt dotted #5b676c; margin: 0 14pt; padding-top: 3pt; }
    .total { font-size: 18pt; font-weight: bold; color: #00334a; }
</style>
</head>
<body>

<table class="head"><tr>
    <td width="60%">
        <h1>{{ $paid ? 'ใบสรุปจ่ายส่วนแบ่งเทรนเนอร์' : 'ใบแจ้งยอดส่วนแบ่งรอจ่าย' }}</h1>
        <p class="muted">{{ config('app.name') }}@if ($branch) · {{ $branch->name }}@endif</p>
        @if ($branch?->address)<p class="muted small">{{ $branch->address }}@if ($branch->phone) · โทร {{ \App\Rules\ThaiPhone::format($branch->phone) }}@endif</p>@endif
    </td>
    <td width="40%" class="right">
        <img src="{{ public_path('img/brand.png') }}" style="width: 110pt;"><br>
        <span class="badge">{{ $paid ? 'จ่ายแล้ว' : 'รอจ่าย (ยังไม่โอน)' }}</span>
    </td>
</tr></table>

<table class="info" style="margin-top: 10pt;">
    <tr><td class="k">เลขที่เอกสาร</td><td><strong>{{ $number }}</strong></td><td class="k">รอบ</td><td><strong>{{ $month->locale('th')->isoFormat('MMMM YYYY') }}</strong> ({{ $month->format('d/m/Y') }} – {{ $month->endOfMonth()->format('d/m/Y') }})</td></tr>
    <tr><td class="k">เทรนเนอร์</td><td><strong>{{ $trainer->user?->name }}</strong> <span class="muted">({{ $trainer->code }})</span></td><td class="k">ติดต่อ</td><td>{{ implode(' · ', array_filter([\App\Rules\ThaiPhone::format($trainer->user?->phone), $trainer->user?->email])) ?: '-' }}</td></tr>
    <tr><td class="k">ประเภท</td><td>{{ $trainer->type?->label() }}</td><td class="k">วันที่ออกเอกสาร</td><td>{{ now()->locale('th')->isoFormat('D MMMM YYYY HH:mm') }} น.</td></tr>
</table>

<h2>บัญชีรับเงิน</h2>
@if ($trainer->hasBankAccount() || $trainer->promptpay_id)
    <div class="bank">
        <table><tr>
            <td width="62%">
                @if ($bank)<p class="muted small">ธนาคาร{{ $bank->label() }} ({{ $bank->value }})</p><p class="acc">{{ \App\Enums\ThaiBank::formatAccount($trainer->bank_account_number) }}</p>@endif
                <p>ชื่อบัญชี: <strong>{{ $trainer->bank_account_name ?: '-' }}</strong></p>
            </td>
            <td width="38%">
                @if ($trainer->promptpay_id)<p>พร้อมเพย์: <strong>{{ $trainer->promptpay_id }}</strong></p>@endif
                @if ($trainer->bank_updated_at)<p class="muted small">บัญชีอัปเดตล่าสุด {{ $trainer->bank_updated_at->format('d/m/Y') }}</p>@endif
            </td>
        </tr></table>
    </div>
@else
    <div class="box" style="color: #b45309;">ยังไม่ได้กรอกบัญชีรับเงิน จ่ายไม่ได้จนกว่าจะกรอก</div>
@endif

<h2>รายการ{{ $paid ? 'ที่จ่าย' : 'รอจ่าย' }} ({{ $rows->count() }} งาน)</h2>
<table class="grid">
    <thead><tr>
        <th width="4%">#</th><th width="14%">วันที่ใช้งาน</th><th width="11%">เวลา</th><th width="17%">เลขอ้างอิง</th><th>ผู้ชำระ / ผู้เข้าร่วม</th>
        <th width="5%">คน</th><th width="5%">ชม.</th><th width="9%">฿/ชม.</th><th width="11%">ส่วนแบ่ง</th>
    </tr></thead>
    <tbody>
        @forelse ($rows as $i => $e)
            @php($r = $e->reservation)
            <tr>
                <td class="center">{{ $i + 1 }}</td>
                <td>{{ $e->earned_at->locale('th')->isoFormat('ddd D MMM YY') }}</td>
                <td class="center">{{ $r?->timeLabel() }}</td>
                <td class="center" style="white-space: nowrap; font-size: 11.5pt;">{{ $r?->reference }}</td>
                <td>{{ $r?->payer?->user?->name ?? '-' }}@if ($r && $r->participants->count() > 1)<span class="muted small"> · {{ $r->participants->map(fn ($m) => $m->user?->nickname ?: $m->user?->first_name)->implode(', ') }}</span>@endif@if ($r?->guest_count)<span class="muted small"> +ผู้ติดตาม {{ collect($r->guestList())->pluck('name')->implode(', ') ?: $r->guest_count.' คน' }}</span>@endif</td>
                <td class="center">{{ $e->people }}</td>
                <td class="center">{{ $e->hours }}</td>
                <td class="right">{{ number_format((float) $e->per_hour, 2) }}</td>
                <td class="right"><strong>{{ number_format((float) $e->amount, 2) }}</strong></td>
            </tr>
        @empty
            <tr><td colspan="9" class="center muted">ไม่มีรายการ</td></tr>
        @endforelse
    </tbody>
    <tfoot>
        <tr><td colspan="5" class="right">รวม {{ $summary['jobs'] }} งาน</td><td class="center">{{ $summary['jobs'] }}</td><td class="center">{{ $summary['hours'] }}</td><td></td><td class="right">{{ number_format($summary['amount'], 2) }}</td></tr>
    </tfoot>
</table>

<table style="margin-top: 10pt;"><tr>
    <td width="58%" class="small muted">
        ส่วนแบ่ง = ค่า Trainer ต่อชั่วโมงตามจำนวนคน × จำนวนชั่วโมง ตามตารางของสาขา<br>
        ลูกค้าจ่ายรวม {{ number_format($summary['customer'], 2) }} บาท · ส่วนของยิม (Facility) {{ number_format($summary['facility'], 2) }} บาท<br>
        @if ($paid)
            บันทึกการจ่าย: {{ $paidAt ? $paidAt->locale('th')->isoFormat('D MMM YYYY HH:mm') . ' น.' : '-' }}@if ($paidBy) โดย {{ $paidBy->name }}@endif@if ($note) · {{ $note }}@endif
        @else
            เอกสารนี้เป็นใบแจ้งยอดก่อนโอน เมื่อกด "จ่ายรอบนี้" ในระบบแล้วจะออกใบสรุปจ่ายเลขที่ PS-{{ $month->format('Ym') }}-{{ $trainer->code }}
        @endif
    </td>
    <td width="42%" class="right">
        <p class="muted">ยอด{{ $paid ? 'ที่จ่าย' : 'ที่ต้องจ่าย' }}</p>
        <p class="total">฿{{ number_format($summary['amount'], 2) }}</p>
        <p class="small muted">({{ \App\Support\ThaiBaht::text($summary['amount']) }})</p>
    </td>
</tr></table>

<table class="sign">
    <tr>
        <td><div class="line">ผู้จัดทำ</div><span class="muted small">{{ $paidBy?->name ?? auth()->user()?->name ?? '' }}</span></td>
        <td><div class="line">ผู้อนุมัติจ่าย</div><span class="muted small">วันที่ ______ / ______ / ______</span></td>
        <td><div class="line">ผู้รับเงิน (เทรนเนอร์)</div><span class="muted small">{{ $trainer->user?->name }}</span></td>
    </tr>
</table>

</body>
</html>
