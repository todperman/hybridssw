<x-layouts.public-page title="ติดต่อเรา" description="ข้อมูลติดต่อ ที่อยู่ เบอร์โทร และอีเมลของผู้ให้บริการ">
    @php($c = $contact)
    <div class="mx-auto max-w-5xl px-4 py-12 sm:px-6">
        <h1 class="font-display text-3xl font-extrabold text-ink heading-th">ติดต่อเรา</h1>
        <p class="mt-2 text-[15px] text-muted">สอบถามการจอง การชำระเงิน หรือขอยกเลิกและคืนเงิน แจ้งเลขอ้างอิงการจอง (ขึ้นต้นด้วย HS) เพื่อให้ตรวจสอบได้เร็วขึ้น</p>

        <div class="mt-8 grid gap-4 md:grid-cols-[1.2fr_1fr]">
            <section class="card p-6">
                <p class="font-display text-[19px] font-bold text-ink">{{ $c['business_name'] }}</p>
                @if ($c['legal_name'])<p class="text-[14px] text-muted">ดำเนินการโดย {{ $c['legal_name'] }}</p>@endif
                @if ($c['tax_id'])<p class="text-[13px] text-muted">เลขประจำตัวผู้เสียภาษี {{ $c['tax_id'] }}</p>@endif

                <dl class="mt-5 space-y-4 text-[15px]">
                    <div class="flex gap-3">
                        <dt class="mt-0.5">@svg('lucide-map-pin', 'h-5 w-5 text-brand-deep')<span class="sr-only">ที่อยู่</span></dt>
                        <dd class="text-ink">{{ $c['address'] ?: 'ยังไม่ได้ระบุ' }}@if ($c['address'])<br><a href="{{ $c['map_url'] ?: 'https://www.google.com/maps/search/?api=1&query='.urlencode($c['address']) }}" target="_blank" rel="noopener" class="text-[13.5px] font-medium text-brand-deep">ดูแผนที่ →</a>@endif</dd>
                    </div>
                    <div class="flex gap-3">
                        <dt class="mt-0.5">@svg('lucide-phone', 'h-5 w-5 text-brand-deep')<span class="sr-only">โทรศัพท์</span></dt>
                        <dd>@if ($c['phone'])<a href="tel:{{ preg_replace('/\D+/', '', $c['phone']) }}" class="font-display text-[17px] font-bold text-ink">{{ \App\Rules\ThaiPhone::format($c['phone']) }}</a>@else<span class="text-muted">ยังไม่ได้ระบุ</span>@endif</dd>
                    </div>
                    <div class="flex gap-3">
                        <dt class="mt-0.5">@svg('lucide-mail', 'h-5 w-5 text-brand-deep')<span class="sr-only">อีเมล</span></dt>
                        <dd>@if ($c['email'])<a href="mailto:{{ $c['email'] }}" class="text-ink hover:text-brand-deep">{{ $c['email'] }}</a>@else<span class="text-muted">ยังไม่ได้ระบุ</span>@endif</dd>
                    </div>
                    @if ($c['line_id'])
                        <div class="flex gap-3"><dt class="mt-0.5">@svg('lucide-message-circle', 'h-5 w-5 text-brand-deep')<span class="sr-only">LINE</span></dt><dd class="text-ink">LINE {{ $c['line_id'] }}</dd></div>
                    @endif
                </dl>
            </section>

            <section class="card overflow-hidden">
                <div class="card-head"><h2 class="font-display text-[17px] font-bold text-grad">เวลาเปิดให้บริการ</h2></div>
                <ul class="divide-y divide-line text-[14px]">
                    @foreach ($hours as $h)
                        <li class="flex justify-between px-5 py-2.5"><span class="text-ink">{{ $h['day'] }}</span><span class="{{ $h['ranges'] ? 'text-ink' : 'text-muted' }}">{{ $h['ranges'] ? implode(', ', $h['ranges']) : 'ปิด' }}</span></li>
                    @endforeach
                </ul>
                @if ($c['hours_note'])<p class="border-t border-line px-5 py-3 text-[13px] text-muted">{{ $c['hours_note'] }}</p>@endif
            </section>
        </div>
    </div>
</x-layouts.public-page>
