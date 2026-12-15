{{--
    กติกาการแข่งขัน ข้อรับรองของผู้แข่ง และนโยบายคืนเงิน ในกล่องที่ต้องเลื่อนอ่านจนจบก่อนติ๊กยอมรับ
    $readModel (ค่าเริ่ม rulesRead) $acceptModel (ค่าเริ่ม acceptRules) $acceptLabel ข้อความข้างช่องติ๊ก
--}}
<section class="card overflow-hidden" x-data="readGate(@js($readModel ?? 'rulesRead'))">
    <header class="card-head flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5">
        <div>
            <h2 class="font-display text-[17px] font-bold text-grad">กติกาการแข่งขันและเงื่อนไข</h2>
            <p class="text-[13px] text-muted">ฉบับที่ {{ $race->rules_version }} · อ่านให้จบก่อนยอมรับ</p>
        </div>
        <span class="chip shrink-0" :class="done ? 'bg-emerald-50 text-emerald-700' : 'bg-accent-light text-accent-ink'">
            <span x-show="done" x-cloak class="inline-flex items-center gap-1">@svg('lucide-check', 'h-3.5 w-3.5') อ่านจบแล้ว</span>
            <span x-show="! done">อ่านแล้ว <span x-text="pct + '%'"></span></span>
        </span>
    </header>
    <div class="relative">
        <div x-ref="box" @scroll.passive="check()" tabindex="0" aria-label="กติกาการแข่งขัน เลื่อนอ่านให้จบ"
             class="max-h-[22rem] overflow-y-auto bg-mist/45 px-5 py-5 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-deep/40 sm:px-8">
            <div class="race-prose text-[14px]">{!! $race->rulesHtml() !!}</div>
            @if (filled($race->waiver))
                <h3 class="mt-7 font-display text-[16px] font-extrabold text-ink">ข้อรับรองของผู้แข่ง</h3>
                <p class="mt-1 text-[13px] text-muted">สุขภาพ การรักษาพยาบาล ภาพถ่าย และข้อมูลส่วนบุคคล ผู้แข่งทุกคนรับรองของตัวเอง ประเภทเด็กผู้ปกครองรับรองแทน</p>
                <div class="race-prose mt-2 text-[14px]">{!! $race->waiverHtml() !!}</div>
            @endif
            @if (filled($race->refund_policy))
                <h3 class="mt-7 font-display text-[16px] font-extrabold text-ink">การยกเลิกและคืนเงิน</h3>
                <div class="race-prose text-[14px]">{!! $race->refundHtml() !!}</div>
            @endif
            <p class="mt-6 text-center text-[12.5px] text-muted">จบข้อความ</p>
        </div>
        <div x-show="! done" class="pointer-events-none absolute inset-x-0 bottom-0 h-14 bg-gradient-to-t from-white/95 to-transparent"></div>
    </div>
    <div class="h-1 bg-line/70" aria-hidden="true"><div class="h-full bg-brand-deep transition-[width] duration-200" :style="`width: ${pct}%`"></div></div>
    <p x-show="! done" class="flex items-center gap-2 px-5 pt-3.5 text-[13.5px] font-medium text-amber-800">
        @svg('lucide-scroll-text', 'h-4 w-4 shrink-0') เลื่อนอ่านกติกาให้จบ จึงจะติ๊กยอมรับได้
    </p>
    <div class="p-5 transition-opacity" :class="done ? '' : 'pointer-events-none select-none opacity-45'" :inert="! done">
        <label class="flex cursor-pointer items-start gap-3 text-[14.5px] leading-relaxed text-ink">
            <input type="checkbox" wire:model="{{ $acceptModel ?? 'acceptRules' }}" class="mt-1 h-5 w-5 shrink-0 rounded border-line text-brand-deep focus:ring-brand-deep/30">
            <span>{{ $acceptLabel }}</span>
        </label>
    </div>
    @error($readModel ?? 'rulesRead') <p class="field-error px-5 pb-4">{{ $message }}</p> @enderror
    @error($acceptModel ?? 'acceptRules') <p class="field-error px-5 pb-4">{{ $message }}</p> @enderror
</section>
