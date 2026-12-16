{{-- หน้าใบสมัครช่างภาพ/ร้านค้าของผู้สมัคร: สถานะ ชำระ และบัตร --}}
@php
    $a = $this->application;
    $race = $a->race;
    $kind = $a->kind;
    $vendor = $kind === \App\Enums\RaceApplicationKind::Vendor;
    $S = \App\Enums\RaceApplicationStatus::class;
    $payNow = $a->canPayNow();
    $paid = $a->paidPayment();
    $chip = match ($a->status->color()) {
        'success' => 'bg-emerald-50 text-emerald-700',
        'warning', 'primary' => 'bg-accent-light text-accent-ink',
        'info' => 'bg-brand-light/20 text-brand-dark',
        'danger' => 'bg-red-50 text-red-700',
        default => 'bg-mist text-muted',
    };
    $roles = ['photo' => 'ภาพนิ่ง', 'video' => 'วิดีโอ', 'both' => 'ภาพนิ่งและวิดีโอ'];
    $sale = ['free' => 'แจกฟรีให้นักกีฬา', 'sell' => 'ขายภาพ', 'both' => 'แจกและขาย'];
@endphp
<div @if ($a->status === $S::Approved) wire:poll.5s="refreshStatus" @endif>
    <section class="race-night text-white">
        <div class="mx-auto max-w-3xl px-4 pb-8 pt-8 sm:px-6">
            <a href="{{ route('race.my') }}" class="inline-flex items-center gap-1.5 text-[13.5px] text-white/70 hover:text-white">@svg('lucide-arrow-left', 'h-4 w-4') งานแข่งของฉัน</a>
            <div class="mt-4 flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="race-kicker text-brand-light">ใบสมัคร{{ $kind->label() }} · {{ $race->title() }}</p>
                    <h1 class="mt-2 font-display text-[28px] font-extrabold leading-tight heading-th sm:text-[32px]">{{ $a->displayName() }}</h1>
                    <p class="mt-1 text-[14px] text-white/65"><span class="font-mono font-semibold text-white/85">{{ $a->reference }}</span> · ส่งเมื่อ {{ \App\Support\ThaiDate::shortTime($a->created_at) }}</p>
                </div>
                <span class="chip shrink-0 {{ $chip }}">{{ $a->status->label() }}</span>
            </div>

            <ol class="mt-6 grid gap-2" style="grid-template-columns: repeat({{ count($a->progress()) }}, minmax(0, 1fr))" aria-label="ขั้นตอน">
                @foreach ($a->progress() as $step)
                    <li>
                        <span class="block h-1.5 rounded-full {{ $step['state'] === 'done' ? 'bg-accent' : ($step['state'] === 'now' ? 'bg-accent/50' : 'bg-white/15') }}"></span>
                        <span class="mt-2 flex items-center gap-1 text-[12.5px] leading-tight {{ $step['state'] === 'now' ? 'font-semibold text-white' : 'text-white/60' }}">
                            {{ $step['label'] }} @if ($step['state'] === 'done') @svg('lucide-check', 'h-3.5 w-3.5 shrink-0 text-accent') @endif
                        </span>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    <div class="mx-auto max-w-3xl space-y-5 px-4 py-8 sm:px-6">
        @foreach (['race_success' => 'border-emerald-200 bg-emerald-50 text-emerald-800', 'race_info' => 'border-brand-light/40 bg-brand-light/10 text-brand-dark', 'race_error' => 'border-red-200 bg-red-50 text-red-800'] as $key => $tone)
            @if (session($key))
                <div class="flex items-start gap-2.5 rounded-2xl border px-4 py-3 text-[14.5px] {{ $tone }}" role="status">@svg($key === 'race_error' ? 'lucide-circle-alert' : 'lucide-circle-check-big', 'mt-0.5 h-5 w-5 shrink-0') <span>{{ session($key) }}</span></div>
            @endif
        @endforeach
        @if ($error)
            <div class="flex items-start gap-2.5 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-[14.5px] text-red-800" role="alert">@svg('lucide-circle-alert', 'mt-0.5 h-5 w-5 shrink-0') <span>{{ $error }}</span></div>
        @endif

        @if (filled($a->message))
            <section class="flex items-start gap-3 rounded-[22px] border border-line bg-white/85 p-5">
                <span class="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-[#041c28] text-accent">@svg('lucide-message-square-text', 'h-5 w-5')</span>
                <div>
                    <p class="text-[13px] font-semibold text-muted">ข้อความจากทีมงาน</p>
                    <p class="mt-0.5 text-[15px] leading-relaxed text-ink">{!! nl2br(e($a->message)) !!}</p>
                </div>
            </section>
        @endif

        {{-- สถานะ --}}
        @if ($a->status === $S::Submitted)
            <section class="card p-6">
                <p class="font-display text-[18px] font-bold text-ink">ทีมงานกำลังพิจารณา</p>
                <p class="mt-1 text-[14.5px] leading-relaxed text-muted">ผลจะส่งไปที่ {{ $a->email }} และแสดงที่หน้านี้{{ $a->isFree() ? '' : ($a->showsAmount() ? ' ผ่านการพิจารณาแล้วชำระ'.$kind->feeName().' ฿'.number_format((float) $a->amount, 2).' ออนไลน์' : ' ผ่านการพิจารณาแล้วทีมงานแจ้ง'.$kind->feeName().'และชำระออนไลน์') }}</p>
            </section>
        @elseif ($a->status === $S::Waitlisted)
            <section class="card p-6">
                <p class="font-display text-[18px] font-bold text-ink">อยู่ในรายชื่อสำรอง</p>
                <p class="mt-1 text-[14.5px] leading-relaxed text-muted">ถ้ามีที่ว่าง ทีมงานจะอนุมัติและแจ้งทางอีเมลทันที ไม่ต้องสมัครใหม่</p>
            </section>
        @elseif ($payNow)
            <section class="card overflow-hidden">
                <div class="card-head flex items-center justify-between gap-3">
                    <h2 class="font-display text-[17px] font-bold text-grad">ชำระ{{ $kind->feeName() }}เพื่อยืนยัน</h2>
                    <span class="chip bg-accent-light text-accent-ink">ภายใน {{ \App\Support\ThaiDate::shortTime($a->pay_by) }}</span>
                </div>
                <div class="space-y-4 p-4 sm:p-5">
                    <div class="flex items-baseline justify-between">
                        <span class="text-sm text-muted">ยอดชำระ{{ $a->packageLabel() ? ' ('.$a->packageLabel().')' : '' }}</span>
                        <span class="font-display text-2xl font-bold text-ink">฿{{ number_format((float) $a->amount, 2) }}</span>
                    </div>
                    @include('race.partials.pay-methods', ['amount' => $a->amount, 'reference' => $a->reference, 'race' => $race, 'frameDescription' => $kind->feeName().' '.$a->reference])
                </div>
            </section>
        @elseif ($a->hasPass())
            {{-- บัตรช่างภาพ / บัตรร้านค้า --}}
            <section class="race-ticket shadow-lift">
                <div class="race-night relative p-6 sm:p-7">
                    <div class="absolute inset-0 grid-lines opacity-[0.12]"></div>
                    <div class="relative flex items-start justify-between gap-4">
                        <div>
                            <p class="race-kicker text-brand-light">{{ $kind->passName() }} · ครั้งที่ {{ $race->edition }}</p>
                            <p class="race-wordmark mt-3 text-[28px] sm:text-[34px]">{{ $vendor ? 'Vendor' : 'Photo' }} <span class="race-stroke">{{ $vendor ? 'Pass' : 'Crew' }}</span></p>
                        </div>
                        @if ($a->slot_label)
                            <div class="rounded-2xl bg-accent px-4 py-2 text-center text-ink">
                                <p class="text-[11px] font-semibold">{{ $kind->slotName() }}</p>
                                <p class="font-display text-[24px] font-extrabold leading-none">{{ $a->slot_label }}</p>
                            </div>
                        @endif
                    </div>
                    <div class="relative mt-6 flex items-center gap-4">
                        @if ($a->photoUrl())
                            <img src="{{ $a->photoUrl() }}" alt="" class="h-20 w-20 shrink-0 rounded-{{ $vendor ? '2xl' : 'full' }} object-cover ring-2 ring-white/30">
                        @endif
                        <div class="min-w-0">
                            <p class="font-display text-[20px] font-bold leading-tight">{{ $a->displayName() }}</p>
                            <p class="text-[14px] text-white/70">{{ $vendor ? $a->fullName().' · '.$a->packageLabel() : ($a->business_name ?: ($roles[$a->detail('role')] ?? '')) }}</p>
                        </div>
                    </div>
                    <dl class="relative mt-5 grid grid-cols-2 gap-x-4 gap-y-3 text-[14px]">
                        @if ($race->event_starts_at)
                            <div><dt class="text-white/55">วันงาน</dt><dd class="mt-0.5 font-semibold">{{ \App\Support\ThaiDate::long($race->event_starts_at) }}</dd></div>
                        @endif
                        @if ($race->venue_name)
                            <div><dt class="text-white/55">สถานที่</dt><dd class="mt-0.5 font-semibold">{{ $race->venue_name }}</dd></div>
                        @endif
                        @if ($vendor)
                            <div><dt class="text-white/55">คนในร้าน</dt><dd class="mt-0.5 font-semibold">{{ $a->detail('staff_count') }} คน</dd></div>
                        @endif
                    </dl>
                </div>
                <div class="relative">
                    <div class="race-ticket-cut -top-3.5"></div>
                    <div class="border-t-2 border-dashed border-white/15"></div>
                </div>
                <div class="flex flex-col items-center gap-5 bg-[#041c28] p-6 sm:flex-row sm:items-center">
                    <div class="rounded-2xl bg-white p-2.5">{!! \App\Support\QrCode::svg($a->reference, 132, '#041c28', '#ffffff') !!}</div>
                    <div class="text-center sm:text-start">
                        <p class="font-mono text-[22px] font-bold tracking-wider text-white">{{ $a->reference }}</p>
                        <p class="mt-1 text-[13.5px] leading-relaxed text-white/65">
                            {{ $vendor ? 'แสดง QR นี้ที่จุดลงทะเบียนร้านค้าเพื่อรับสายรัดข้อมือและเข้าพื้นที่ตั้งร้าน' : 'แสดง QR นี้พร้อมบัตรประชาชนที่จุดลงทะเบียน เพื่อรับบัตรช่างภาพ' }}
                            {{ $a->slot_label ? '' : ' · ทีมงานจะแจ้ง'.$kind->slotName().'ก่อนวันงาน' }}
                        </p>
                    </div>
                </div>
            </section>
        @else
            <section class="card p-6">
                <p class="font-display text-[18px] font-bold text-ink">
                    {{ match ($a->status) { $S::Expired => 'เลยกำหนดชำระแล้ว', $S::Rejected => 'ใบสมัครยังไม่ผ่านการพิจารณา', $S::Withdrawn => 'คุณยกเลิกใบสมัครนี้แล้ว', $S::Cancelled => 'ทีมงานยกเลิกใบสมัครนี้', default => $a->status->label() } }}
                </p>
                <p class="mt-1 text-[14.5px] leading-relaxed text-muted">
                    {{ match ($a->status) {
                        $S::Expired => 'ที่ถูกปล่อยให้รายชื่อสำรองแล้ว ถ้าชำระไปแล้วไม่ต้องกังวล ทีมงานจะตรวจและติดต่อกลับ',
                        $S::Rejected => 'ขอบคุณที่สนใจร่วมงาน ไม่มีการเก็บเงินใด ๆ',
                        $S::Cancelled => $a->close_reason ? 'เหตุผล: '.$a->close_reason : '',
                        default => '',
                    } }}
                </p>
                @if (in_array($a->status, [$S::Withdrawn, $S::Expired, $S::Rejected], true) && $race->acceptsApplications($kind))
                    <a href="{{ $race->applicationUrl($kind) }}" class="btn-ghost mt-4">สมัครใหม่</a>
                @endif
            </section>
        @endif

        {{-- ข้อมูลที่ส่ง --}}
        <section class="card overflow-hidden">
            <div class="card-head"><h2 class="font-display text-[17px] font-bold text-grad">ข้อมูลในใบสมัคร</h2></div>
            <dl class="divide-y divide-line text-[14.5px]">
                @php
                    $rows = $vendor ? [
                        'ร้าน' => $a->business_name,
                        'ประเภทสินค้า' => $a->detail('category'),
                        'สินค้า' => $a->detail('products'),
                        'ช่วงราคา' => $a->detail('price_range'),
                        'แบบบูธ' => $a->packageLabel(),
                        $kind->feeName() => ! $a->showsAmount() ? 'แจ้งพร้อมผลพิจารณา' : ($a->isFree() ? 'ไม่มีค่าใช้จ่าย' : '฿'.number_format((float) $a->amount, 2).($paid ? ' · ชำระแล้ว '.$paid->methodLabel() : '')),
                        'คนในร้าน' => $a->detail('staff_count') ? $a->detail('staff_count').' คน' : null,
                        'ไฟฟ้า' => $a->detail('power_note'),
                        'ประกอบอาหาร/ใช้แก๊ส' => $a->detail('cooking') ? 'ใช่' : null,
                        'เพจร้าน' => $a->detail('social_url'),
                        'ใบเสร็จในนาม' => $a->detail('invoice_to'),
                    ] : [
                        'ถ่าย' => $roles[$a->detail('role')] ?? null,
                        'เพจ/สังกัด' => $a->business_name,
                        'ผลงาน' => $a->detail('portfolio_url'),
                        'ภาพที่ถ่าย' => ($sale[$a->detail('sale_mode')] ?? null).($a->detail('sale_platform') ? ' · '.$a->detail('sale_platform') : ''),
                        'อุปกรณ์' => $a->detail('equipment'),
                        'โดรน' => $a->detail('drone') ? 'บิน · ทะเบียน '.$a->detail('drone_reg') : null,
                        'ประสบการณ์' => $a->detail('experience'),
                        $kind->feeName() => $a->isFree() ? 'ไม่มีค่าใช้จ่าย' : '฿'.number_format((float) $a->amount, 2).($paid ? ' · ชำระแล้ว '.$paid->methodLabel() : ''),
                    ];
                    $rows += [
                        'ผู้ติดต่อ' => $a->fullName().($a->nickname ? ' ('.$a->nickname.')' : ''),
                        'เบอร์มือถือ' => \App\Rules\ThaiPhone::format($a->phone),
                        'อีเมล' => $a->email,
                        'LINE' => $a->line_id,
                    ];
                @endphp
                @foreach (array_filter($rows, fn ($v) => filled($v)) as $label => $value)
                    <div class="grid gap-1 px-4 py-3 sm:grid-cols-[150px_1fr] sm:px-5">
                        <dt class="text-muted">{{ $label }}</dt>
                        <dd class="min-w-0 break-words text-ink">
                            @if (str_starts_with((string) $value, 'http'))
                                <a href="{{ $value }}" target="_blank" rel="noopener nofollow" class="text-brand-deep underline">{{ $value }}</a>
                            @else
                                {!! nl2br(e($value)) !!}
                            @endif
                        </dd>
                    </div>
                @endforeach
            </dl>
            @if ($a->photoUrl() || $a->galleryUrls())
                <div class="flex flex-wrap items-start gap-2 border-t border-line p-4 sm:px-5">
                    @if ($a->photoUrl())
                        <figure class="w-24">
                            <img src="{{ $a->photoUrl() }}" alt="{{ $vendor ? 'โลโก้ร้าน' : 'รูปสำหรับบัตร' }}" class="h-24 w-24 {{ $vendor ? 'rounded-2xl' : 'rounded-full' }} object-cover ring-1 ring-line" loading="lazy">
                            <figcaption class="mt-1 text-center text-[12px] text-muted">{{ $vendor ? 'โลโก้ร้าน' : 'รูปบนบัตร' }}</figcaption>
                        </figure>
                    @endif
                    @foreach ($a->galleryUrls() as $i => $url)
                        <img src="{{ $url }}" alt="รูปสินค้า {{ $i + 1 }}" class="h-24 w-24 rounded-2xl object-cover ring-1 ring-line" loading="lazy">
                    @endforeach
                </div>
            @endif
        </section>

        <details class="group rounded-[22px] border border-line bg-white/80 px-5 py-4 [&_summary::-webkit-details-marker]:hidden">
            <summary class="flex cursor-pointer list-none items-center justify-between gap-4 text-[15px] font-semibold text-ink">
                ข้อตกลง{{ $vendor ? 'ร้านค้า' : 'ช่างภาพ' }}ที่ยอมรับ{{ $a->accepted_terms_at ? ' เมื่อ '.\App\Support\ThaiDate::shortTime($a->accepted_terms_at) : '' }}
                <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-mist transition group-open:rotate-180">@svg('lucide-chevron-down', 'h-4 w-4')</span>
            </summary>
            <div class="policy-prose mt-3 text-[14.5px] leading-relaxed">{!! $race->applicationTermsHtml($kind) !!}</div>
        </details>

        @if ($a->status->withdrawable() && ! $paid)
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-4 text-[13.5px] text-muted">
                <span>ไม่สะดวกร่วมงานแล้ว ยกเลิกเพื่อให้ที่กับรายชื่อสำรอง</span>
                <button type="button" wire:click="withdraw" wire:confirm="ยกเลิกใบสมัคร {{ $a->reference }}? ยกเลิกแล้วต้องสมัครใหม่" class="font-semibold text-red-700 hover:underline">ยกเลิกใบสมัคร</button>
            </div>
        @endif
    </div>
</div>
