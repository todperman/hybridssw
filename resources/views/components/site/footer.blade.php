{{-- ท้ายหน้าเต็ม: ข้อมูลติดต่อของผู้ให้บริการ ลิงก์นโยบาย และช่องทางชำระ (หน้าสาธารณะ) --}}
@php($c = \App\Support\SiteInfo::contact())
@php($methods = \App\Support\SiteInfo::paymentMethods())
<footer class="border-t border-line bg-white/70">
    <div class="mx-auto grid max-w-6xl gap-8 px-4 py-10 sm:px-6 md:grid-cols-[1.3fr_1fr_1fr]">
        <div>
            <img src="{{ asset('img/brand.png') }}" alt="{{ $c['business_name'] }}" class="h-9 w-auto">
            <p class="mt-3 font-display text-[15px] font-bold text-ink">{{ $c['business_name'] }}</p>
            @if ($c['legal_name'])<p class="text-[13px] text-muted">ดำเนินการโดย {{ $c['legal_name'] }}{{ $c['tax_id'] ? ' · เลขประจำตัวผู้เสียภาษี '.$c['tax_id'] : '' }}</p>@endif
            <ul class="mt-3 space-y-1.5 text-[13.5px] text-muted">
                @if ($c['address'])<li class="flex gap-2">@svg('lucide-map-pin', 'mt-0.5 h-4 w-4 shrink-0 text-brand-deep') <span>{!! nl2br(e($c['address'])) !!}</span></li>@endif
                @if ($phones = \App\Support\SiteInfo::phones())
                    <li class="flex gap-2">@svg('lucide-phone', 'mt-0.5 h-4 w-4 shrink-0 text-brand-deep')
                        <span>@foreach ($phones as $i => $p)@if ($i) <span class="text-muted/70">หรือ</span> @endif<a href="tel:{{ $p['tel'] }}" class="hover:text-brand-deep">{{ $p['label'] }}</a>@endforeach</span>
                    </li>
                @endif
                @if ($c['email'])<li class="flex gap-2">@svg('lucide-mail', 'mt-0.5 h-4 w-4 shrink-0 text-brand-deep') <a href="mailto:{{ $c['email'] }}" class="hover:text-brand-deep">{{ $c['email'] }}</a></li>@endif
                @if ($c['line_id'])<li class="flex gap-2">@svg('lucide-message-circle', 'mt-0.5 h-4 w-4 shrink-0 text-brand-deep') <span>LINE {{ $c['line_id'] }}</span></li>@endif
            </ul>
        </div>
        <div>
            <p class="text-[12px] font-semibold uppercase tracking-wide text-muted">ข้อมูลและนโยบาย</p>
            <x-site.policy-links class="mt-3 flex-col !items-start text-[13.5px] text-ink" />
        </div>
        <div>
            <p class="text-[12px] font-semibold uppercase tracking-wide text-muted">ชำระเงินอย่างปลอดภัย</p>
            @if ($methods)
                <div class="mt-3 flex flex-wrap gap-1.5">
                    @foreach ($methods as $m)
                        @foreach (array_slice($m['logos'], 0, 3) as $logo)
                            <img src="{{ \App\Services\Payments\Omise\PaymentMethods::logoUrl($logo) }}" alt="{{ $m['label'] }}" class="h-8 w-12 rounded-md border border-line bg-white object-contain p-1">
                        @endforeach
                    @endforeach
                </div>
                <p class="mt-2 text-[12px] text-muted">ประมวลผลการชำระเงินโดย Omise ข้อมูลบัตรไม่ผ่านเซิร์ฟเวอร์ของเรา ราคาทั้งหมดเป็นสกุลเงินบาท (THB)</p>
            @else
                <p class="mt-3 text-[13px] text-muted">โอนเงินผ่านบัญชีธนาคารตามที่แจ้งในหน้าการจอง ราคาทั้งหมดเป็นสกุลเงินบาท (THB)</p>
            @endif
        </div>
    </div>
    <div class="border-t border-line/70 py-4 text-center text-[12px] text-muted">© {{ now()->year }} {{ $c['legal_name'] ?: $c['business_name'] }} สงวนลิขสิทธิ์</div>
</footer>
