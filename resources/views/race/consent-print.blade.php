{{--
    แบบรับทราบความเสี่ยงที่เซ็นแล้ว หน้าละหนึ่งคน ขนาด A4 พิมพ์หรือบันทึกเป็น PDF จากเบราว์เซอร์
    แสดงจากข้อความที่เก็บไว้ตอนเซ็น (RaceConsent::documentBlocks()) ไม่ใช่ข้อความปัจจุบันในหลังบ้าน
    $staff: ทีมงานหลังบ้านเห็นเบอร์ผู้ปกครองและ IP เต็ม คนอื่นเห็นแบบปิดบางส่วน
--}}
<!DOCTYPE html>
<html lang="th">
    <head>
        @include('partials.head', ['title' => 'แบบรับทราบความเสี่ยง · '.$entry->reference])
        <meta name="robots" content="noindex">
        <style>
            @page { size: A4; margin: 14mm 16mm; }
            @media print {
                html, body { background: #fff !important; }
                .sheet { box-shadow: none !important; border: 0 !important; margin: 0 !important; padding: 0 !important; max-width: none !important; }
                .sheet + .sheet { break-before: page; }
            }
        </style>
    </head>
    <body class="bg-mist/60 font-sans text-ink antialiased">
        <div class="sticky top-0 z-10 border-b border-line bg-white/90 backdrop-blur print:hidden">
            <div class="mx-auto flex max-w-[210mm] flex-wrap items-center justify-between gap-3 px-4 py-3">
                <a href="{{ $entry->url() }}" class="inline-flex items-center gap-1.5 text-[14px] font-medium text-brand-deep hover:underline">@svg('lucide-arrow-left', 'h-4 w-4') ใบสมัคร {{ $entry->reference }}</a>
                <div class="flex items-center gap-3">
                    <span class="text-[13px] text-muted">{{ $consents->count() }} แบบ</span>
                    <button type="button" onclick="window.print()" class="btn-primary inline-flex items-center gap-2">@svg('lucide-printer', 'h-4 w-4') พิมพ์หรือบันทึก PDF</button>
                </div>
            </div>
        </div>

        @foreach ($consents as $c)
            @php($doc = $c->documentBlocks())
            <article class="sheet relative mx-auto my-6 max-w-[210mm] rounded-2xl border border-line bg-white px-[16mm] py-[14mm] shadow-soft">
                @if (! $c->isActive())
                    <div class="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-2.5 text-[13.5px] text-red-800">
                        แบบนี้ถูกยกเลิกแล้ว {{ \App\Support\ThaiDate::shortTime($c->revoked_at) }}{{ $c->revoke_reason ? ' · '.$c->revoke_reason : '' }} ใช้แทนแบบที่เซ็นใหม่
                    </div>
                @endif

                <header class="flex items-start justify-between gap-6 border-b border-ink/80 pb-3">
                    <div class="text-[12px] leading-snug text-muted">
                        <p class="font-semibold text-ink">{{ $race->title() }}</p>
                        <p>ใบสมัคร {{ $entry->reference }}</p>
                    </div>
                    <div class="text-end text-[12px] leading-snug text-muted">
                        <p>เลขที่แบบ</p>
                        <p class="font-mono text-[14px] font-bold tracking-wide text-ink">{{ $c->reference }}</p>
                    </div>
                </header>

                <div class="mt-6 text-center">
                    <h1 class="font-display text-[19px] font-extrabold leading-snug">{{ $doc['title'] }}</h1>
                    <p class="mt-1 text-[13px] text-muted">{{ $doc['heading'] }}</p>
                </div>

                <dl class="mt-5 grid grid-cols-[auto_1fr] gap-x-5 gap-y-1.5 text-[14px]">
                    @foreach ($doc['fields'] as $label => $value)
                        <dt class="text-muted">{{ $label }}</dt>
                        <dd class="border-b border-dotted border-ink/40 font-semibold">{{ $value }}</dd>
                    @endforeach
                </dl>

                <div class="mt-5 space-y-3 text-[14px] leading-[1.85]">
                    @foreach ($doc['paragraphs'] as $p)
                        <p class="indent-8">{{ $p }}</p>
                    @endforeach
                </div>

                @if ($c->isPaper())
                    <p class="mt-6 rounded-xl bg-mist/70 px-4 py-3 text-[13.5px]">
                        ทีมงานรับแบบกระดาษที่เซ็นแล้ว {{ \App\Support\ThaiDate::longTime($c->signed_at) }}{{ $c->note ? ' · '.$c->note : '' }}
                    </p>
                @endif

                @if ($doc['statement'] && ! $c->isPaper())
                    <p class="mt-5 flex items-start gap-2.5 text-[14px] leading-relaxed">
                        <span class="mt-0.5 grid h-[18px] w-[18px] shrink-0 place-items-center rounded-[4px] border-[1.5px] border-ink text-[12px] font-bold leading-none">✓</span>
                        <span>{{ $doc['statement'] }}</span>
                    </p>
                    <div class="mt-5 grid grid-cols-2 gap-8 text-[13px]">
                        <div>
                            @if ($c->signature)
                                <img src="{{ $c->signature }}" alt="ลายเซ็นของ {{ $c->signer_name }}" class="h-[22mm] w-auto max-w-full object-contain">
                            @endif
                            <p class="border-t border-ink/70 pt-1.5">ลงชื่อผู้เข้าแข่งขัน</p>
                            <p class="font-semibold">( {{ $c->signer_name }} )</p>
                        </div>
                        <div class="self-end">
                            <p class="text-muted">วันที่และเวลา</p>
                            <p class="font-semibold">{{ \App\Support\ThaiDate::longTime($c->signed_at) }}</p>
                        </div>
                    </div>
                @endif

                @if ($doc['guardian'] && ! $c->isPaper())
                    <section class="mt-7 border-t border-line pt-5">
                        <h2 class="font-display text-[15px] font-bold">สำหรับผู้สมัครที่ยังเป็นผู้เยาว์</h2>
                        <p class="mt-2 text-[14px] leading-[1.85]">{{ $doc['guardian']['text'] }}</p>
                        @if ($doc['guardian']['statement'])
                            <p class="mt-3 flex items-start gap-2.5 text-[14px] leading-relaxed">
                                <span class="mt-0.5 grid h-[18px] w-[18px] shrink-0 place-items-center rounded-[4px] border-[1.5px] border-ink text-[12px] font-bold leading-none">✓</span>
                                <span>{{ $doc['guardian']['statement'] }}</span>
                            </p>
                        @endif
                        <div class="mt-5 grid grid-cols-2 gap-8 text-[13px]">
                            <div>
                                @if ($c->guardian_signature)
                                    <img src="{{ $c->guardian_signature }}" alt="ลายเซ็นของ {{ $c->guardian_name }}" class="h-[22mm] w-auto max-w-full object-contain">
                                @endif
                                <p class="border-t border-ink/70 pt-1.5">ลงชื่อผู้ใช้อำนาจปกครองหรือผู้แทนโดยชอบธรรม</p>
                                <p class="font-semibold">( {{ $c->guardian_name }} )</p>
                                <p class="text-muted">{{ $c->relationshipLabel() }}{{ $c->guardian_phone ? ' · '.($staff ? $c->guardian_phone : $c->maskedGuardianPhone()) : '' }}</p>
                            </div>
                            <div class="self-end">
                                <p class="text-muted">วันที่และเวลา</p>
                                <p class="font-semibold">{{ \App\Support\ThaiDate::longTime($c->signed_at) }}</p>
                            </div>
                        </div>
                    </section>
                @endif

                <footer class="mt-8 border-t border-line pt-3 text-[10.5px] leading-relaxed text-muted">
                    <p>
                        {{ $doc['version'] ?? 'ฉบับที่ '.$c->version }} ·
                        {{ $c->isPaper() ? 'แบบกระดาษ บันทึกโดยทีมงาน' : $c->methodLabel() }} {{ \App\Support\ThaiDate::longTime($c->signed_at) }}
                        @if ($c->ip) · IP {{ $staff ? $c->ip : preg_replace('/(\d+)$/', 'x', $c->ip) }} @endif
                        @if ($c->read_at) · เลื่อนอ่านจนจบก่อนเซ็น @endif
                    </p>
                    <p class="break-all font-mono">SHA-256 {{ $c->document_hash }}</p>
                    @if ($staff && $c->user_agent)<p class="break-all">{{ $c->user_agent }}</p>@endif
                </footer>
            </article>
        @endforeach
    </body>
</html>
