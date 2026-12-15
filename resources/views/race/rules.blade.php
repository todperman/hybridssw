<x-layouts.race-page :race="$race" :title="'กติกา · '.$race->title()" :description="'กติกาการแข่งขัน '.$race->title()" :noindex="$race->status === \App\Enums\RaceStatus::Draft">
    <section class="race-night text-white">
        <div class="mx-auto max-w-4xl px-4 pb-12 pt-12 sm:px-6">
            <a href="{{ $race->url() }}" class="inline-flex items-center gap-1.5 text-[13.5px] text-white/70 hover:text-white">@svg('lucide-arrow-left', 'h-4 w-4') {{ $race->title() }}</a>
            <h1 class="mt-4 font-display text-[34px] font-extrabold heading-th sm:text-[42px]">กติกาการแข่งขัน</h1>
            <p class="mt-2 text-[14.5px] text-white/70">ฉบับที่ {{ $race->rules_version }} · ปรับปรุงล่าสุด {{ \App\Support\ThaiDate::long($race->updated_at, false) }}</p>
        </div>
    </section>

    <div class="mx-auto max-w-4xl space-y-8 px-4 py-10 sm:px-6">
        <nav class="flex flex-wrap gap-2 text-[13.5px]" aria-label="ในหน้านี้">
            @foreach ([['#rules', 'กติกา'], ['#weights', 'น้ำหนักอุปกรณ์'], ['#waiver', 'การรับรองสุขภาพ'], ['#refund', 'การยกเลิกและคืนเงิน']] as [$hash, $label])
                <a href="{{ $hash }}" class="rounded-full border border-line bg-white px-3.5 py-1.5 font-medium text-ink hover:border-brand/50">{{ $label }}</a>
            @endforeach
        </nav>

        <section id="rules" class="card scroll-mt-24 p-6 sm:p-8">
            <div class="race-prose">{!! $race->rulesHtml() !!}</div>
        </section>

        @if ($weightColumns)
            <section id="weights" class="card scroll-mt-24 overflow-hidden">
                <div class="card-head"><h2 class="font-display text-[17px] font-bold text-grad">น้ำหนักอุปกรณ์ตามประเภท</h2></div>
                <div class="overflow-x-auto">@include('race.partials.weights', ['race' => $race, 'columns' => $weightColumns])</div>
            </section>
        @endif

        @if (filled($race->waiver))
            <section id="waiver" class="card scroll-mt-24 p-6 sm:p-8">
                <h2 class="font-display text-[19px] font-extrabold text-ink">การรับรองสุขภาพและความเสี่ยง</h2>
                <p class="mt-1 text-[13.5px] text-muted">ผู้แข่งทุกคนยอมรับข้อความนี้ตอนสมัคร (ประเภทคู่ คู่ยืนยันเองผ่านลิงก์ที่ได้รับ)</p>
                <div class="race-prose mt-4">{!! $race->waiverHtml() !!}</div>
            </section>
        @endif

        @if (filled($race->refund_policy))
            <section id="refund" class="card scroll-mt-24 p-6 sm:p-8">
                <h2 class="font-display text-[19px] font-extrabold text-ink">การยกเลิก เปลี่ยนตัว และคืนเงิน</h2>
                <div class="race-prose mt-4">{!! $race->refundHtml() !!}</div>
            </section>
        @endif

        @if ($race->isOpen())
            <div class="flex justify-center pt-2">
                <a href="{{ route('race.register', $race->slug) }}" class="race-cta">สมัครแข่ง @svg('lucide-arrow-right', 'h-5 w-5')</a>
            </div>
        @endif
    </div>
</x-layouts.race-page>
