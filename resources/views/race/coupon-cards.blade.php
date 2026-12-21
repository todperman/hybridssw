{{-- บัตรโค้ดสำหรับพิมพ์แจก: A4 หน้าละ 10 ใบ ขนาดนามบัตร 90 × 54 มม. ตัดตามเส้นประ --}}
@php($free = $batch->type === \App\Models\RaceCoupon::TYPE_PERCENT && (float) $batch->value >= 100)
@php($headline = $free ? 'สิทธิ์สมัครฟรี' : $batch->discountLabel())
@php($scope = blank($batch->category_ids) ? 'เดี่ยวหรือคู่ ประเภทไหนก็ได้' : $categories)
@php($deadline = $batch->expires_at ? 'ใช้ได้ถึง '.\App\Support\ThaiDate::shortTime($batch->expires_at) : 'ใช้ได้จน'.$until)
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>บัตรโค้ด {{ $batch->name }} · {{ $race->title() }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Thai:wght@400;500;600;700&family=IBM+Plex+Mono:wght@600&display=swap">
    <style>
        @page { size: A4 portrait; margin: 0; }
        * { box-sizing: border-box; }
        html, body { margin: 0; }
        body {
            font-family: 'IBM Plex Sans Thai', system-ui, sans-serif;
            color: #1c2f3a;
            background: #e8eef1;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        /* แถบคำสั่งบนจอ ไม่พิมพ์ */
        .bar {
            position: sticky; top: 0; z-index: 2;
            display: flex; flex-wrap: wrap; align-items: center; gap: 12px 20px;
            padding: 14px 24px; background: #041c28; color: #fff;
        }
        .bar h1 { margin: 0; font-size: 17px; font-weight: 700; }
        .bar p { margin: 2px 0 0; font-size: 13px; color: rgba(255, 255, 255, .7); }
        .bar .grow { flex: 1 1 320px; }
        .bar a, .bar button {
            font: inherit; font-size: 14px; font-weight: 600; text-decoration: none; cursor: pointer;
            border-radius: 999px; padding: 9px 18px; border: 1px solid rgba(255, 255, 255, .25); color: #fff; background: transparent;
        }
        .bar button.print { background: #ffd758; color: #1c2f3a; border-color: #ffd758; }
        .bar a:focus-visible, .bar button:focus-visible { outline: 3px solid #2bbbd7; outline-offset: 2px; }
        .empty { margin: 48px auto; max-width: 480px; text-align: center; font-size: 15px; color: #5b676c; }

        /* แผ่น A4: 2 × 5 ใบ ขอบกระดาษซ้ายขวา 15 มม. บนล่าง 13.5 มม. */
        .sheet {
            width: 210mm; height: 297mm; margin: 24px auto; padding: 13.5mm 15mm;
            background: #fff; box-shadow: 0 2px 14px rgba(4, 28, 40, .12);
            display: grid; grid-template-columns: repeat(2, 90mm); grid-auto-rows: 54mm;
            page-break-after: always; break-after: page;
        }
        .sheet:last-of-type { page-break-after: auto; break-after: auto; }

        .card {
            position: relative; overflow: hidden;
            display: grid; grid-template-columns: 1fr 27mm; grid-template-rows: 8.5mm 1fr;
            outline: .2mm dashed #b9c3c7; outline-offset: -.1mm;
        }
        .card__top {
            grid-column: 1 / -1;
            display: flex; align-items: center; gap: 2.2mm; padding: 0 3.6mm;
            background: #041c28; color: #fff;
        }
        .card__top img { height: 4.4mm; width: auto; }
        .card__top .rule { width: .2mm; height: 3.4mm; background: rgba(255, 255, 255, .3); }
        .card__top .event { font-size: 2.35mm; font-weight: 600; letter-spacing: .02em; white-space: nowrap; }
        .card__top .date { margin-left: auto; font-size: 2.2mm; color: rgba(255, 255, 255, .75); white-space: nowrap; }

        .card__body { padding: 2.6mm 0 2.4mm 3.6mm; display: flex; flex-direction: column; min-width: 0; }
        .headline { font-size: 5.6mm; line-height: 1.05; font-weight: 700; letter-spacing: -.01em; }
        .headline .mark { display: inline-block; width: 1.6mm; height: 4.6mm; margin-right: 1.6mm; vertical-align: -.5mm; background: #ffd758; }
        .scope { margin-top: 1mm; font-size: 2.45mm; color: #5b676c; line-height: 1.3; }
        .code {
            margin-top: auto; padding: 1.5mm 2.2mm; border-radius: 1.6mm; background: #e8eef1;
            font-family: 'IBM Plex Mono', ui-monospace, monospace; font-weight: 600; font-size: 4.5mm; letter-spacing: .06em; white-space: nowrap;
        }
        .fine { margin-top: 1.3mm; font-size: 2.05mm; line-height: 1.35; color: #5b676c; }

        .card__qr { display: flex; flex-direction: column; align-items: center; padding: 2.2mm 3mm 2.2mm 1.6mm; }
        .card__qr svg { width: 22.4mm; height: 22.4mm; display: block; }
        .card__qr .scan { margin-top: .8mm; font-size: 2.15mm; font-weight: 600; text-align: center; line-height: 1.25; }
        .card__qr .serial { margin-top: auto; font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 2.05mm; color: #5b676c; }

        @media print {
            body { background: #fff; }
            .bar, .empty { display: none; }
            .sheet { margin: 0; box-shadow: none; }
        }
    </style>
</head>
<body>
    <div class="bar">
        <div class="grow">
            <h1>{{ $batch->name }} · {{ number_format($codes->count()) }} ใบ{{ $unused ? ' (เฉพาะที่ยังไม่ใช้)' : '' }}</h1>
            <p>A4 หน้าละ 10 ใบ ขนาด 90 × 54 มม. ตอนสั่งพิมพ์ให้เลือกขนาดจริง (100%) ไม่ใส่หัวและท้ายกระดาษ และเปิดพิมพ์ภาพพื้นหลัง แล้วตัดตามเส้นประ</p>
        </div>
        @if ($unused)
            <a href="{{ route('race-coupon-cards', $batch) }}">แสดงทุกโค้ด ({{ number_format($total) }})</a>
        @else
            <a href="{{ route('race-coupon-cards', ['batch' => $batch, 'unused' => 1]) }}">เฉพาะโค้ดที่ยังไม่ใช้</a>
        @endif
        <button type="button" class="print" onclick="window.print()">พิมพ์หรือบันทึก PDF</button>
    </div>

    @if ($codes->isEmpty())
        <p class="empty">ไม่มีโค้ดที่ยังไม่ใช้ในชุดนี้</p>
    @endif

    @foreach ($codes->chunk(10) as $page)
        <section class="sheet">
            @foreach ($page as $code)
                <article class="card">
                    <header class="card__top">
                        <img src="{{ asset('img/brand-light.png') }}" alt="Hybrid SSW">
                        <span class="rule"></span>
                        <span class="event">{{ $race->name }} · ครั้งที่ {{ $race->edition }}</span>
                        @if ($race->event_starts_at)
                            <span class="date">{{ \App\Support\ThaiDate::short($race->event_starts_at) }}</span>
                        @endif
                    </header>

                    <div class="card__body">
                        <div class="headline"><span class="mark"></span>{{ $headline }}</div>
                        <div class="scope">1 ใบสมัคร · {{ $scope }}</div>
                        <div class="code">{{ $code->code }}</div>
                        <div class="fine">ใช้ได้ครั้งเดียว · {{ $deadline }}<br>หรือใส่โค้ดตอนสมัครที่ {{ $host }}/race</div>
                    </div>

                    <div class="card__qr">
                        {!! \App\Support\QrCode::svg($code->signupUrl(), 240, '#041c28') !!}
                        <div class="scan">สแกนสมัคร<br>ใส่โค้ดให้แล้ว</div>
                        <div class="serial">No. {{ str_pad((string) $code->serial, 3, '0', STR_PAD_LEFT) }}/{{ str_pad((string) $total, 3, '0', STR_PAD_LEFT) }}</div>
                    </div>
                </article>
            @endforeach
        </section>
    @endforeach
</body>
</html>
