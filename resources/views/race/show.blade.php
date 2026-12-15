<x-layouts.race-page :race="$race" :title="$race->title()"
    :description="$race->tagline ?: $race->intro"
    :og-image="\App\Models\Race::imageUrl($race->share_image ?: $race->hero_image) ?? asset('images/race/scenes/og.jpg')"
    :noindex="$race->status === \App\Enums\RaceStatus::Draft">
    @php($state = $race->registrationState())
    @php($slides = $race->heroSlides())
    @php($poster = \App\Models\Race::imageUrl($race->poster_image))
    @php($icons = \App\Support\RaceDefaults::ICONS)

    @if ($race->status === \App\Enums\RaceStatus::Draft)
        <div class="bg-accent px-4 py-2 text-center text-[13px] font-semibold text-ink">ตัวอย่างก่อนประกาศ · หน้านี้ยังเป็นร่าง คนทั่วไปยังเปิดไม่ได้</div>
    @endif

    {{-- ส่วนหัว: ภาพเต็มจอสลับกันทุก 6.5 วินาที (หรือรูปที่ทีมงานอัปโหลดเอง) ผู้ที่ตั้งลดการเคลื่อนไหวไว้จะไม่เลื่อนเอง --}}
    <section class="race-night relative isolate flex flex-col overflow-hidden text-white lg:min-h-[min(92vh,880px)]"
             x-data="{
                i: 0,
                n: {{ count($slides) }},
                labels: @js(collect($slides)->map(fn ($s) => $s['label'] ? 'สถานี '.$s['number'].' · '.$s['label'] : '')->all()),
                timer: null,
                still: window.matchMedia('(prefers-reduced-motion: reduce)').matches,
                start() { clearInterval(this.timer); if (this.n > 1 && ! this.still) this.timer = setInterval(() => this.i = (this.i + 1) % this.n, 6500) },
                go(k) { this.i = k; this.start() },
             }"
             x-init="$refs.slides.classList.add('is-live'); start()">
        <div x-ref="slides" class="race-slides absolute inset-0 -z-10" aria-hidden="true">
            @foreach ($slides as $k => $s)
                <img src="{{ $s['src'] }}" @if ($s['srcset']) srcset="{{ $s['srcset'] }}" sizes="100vw" @endif alt=""
                     class="race-slide absolute inset-0 h-full w-full object-cover" style="object-position: {{ $s['focus'] }}"
                     :class="{ 'is-active': i === {{ $k }} }" decoding="async" @if ($k === 0) fetchpriority="high" @endif>
            @endforeach
            <div class="race-hero-shade absolute inset-0"></div>
            <div class="hero-grain absolute inset-0"></div>
        </div>

        <div class="relative mx-auto grid w-full max-w-6xl flex-1 gap-10 px-4 pb-14 pt-16 sm:px-6 sm:pt-24 lg:grid-cols-[1.25fr_1fr] lg:items-end lg:pb-20">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="race-kicker rounded-full bg-white/10 px-3 py-1.5 text-white/90 ring-1 ring-white/15">ครั้งที่ {{ $race->edition }}</span>
                    <span @class([
                        'rounded-full px-3 py-1.5 text-[12.5px] font-semibold',
                        'bg-accent text-ink' => $state === 'open',
                        'bg-white/10 text-white/85 ring-1 ring-white/15' => $state !== 'open',
                    ])>{{ $race->stateLabel() }}</span>
                </div>

                <h1 class="race-wordmark mt-6 text-[44px] sm:text-[72px] lg:text-[86px]">
                    <span class="block text-[0.42em] tracking-[0.2em] text-brand-light">Srisawan</span>
                    <span class="block">Hybrid</span>
                    <span class="race-stroke block">Race</span>
                </h1>

                @if ($race->tagline)
                    <p class="mt-6 max-w-xl text-[18px] font-medium leading-relaxed text-white/90 sm:text-[20px]">{{ $race->tagline }}</p>
                @endif

                <dl class="mt-7 flex flex-wrap gap-x-7 gap-y-3 text-[15px] text-white/85">
                    @if ($race->event_starts_at)
                        <div class="flex items-center gap-2">
                            @svg('lucide-calendar-days', 'h-5 w-5 text-accent')
                            <dt class="sr-only">วันแข่ง</dt>
                            <dd>{{ \App\Support\ThaiDate::long($race->event_starts_at) }}</dd>
                        </div>
                    @endif
                    @if ($race->venue_name)
                        <div class="flex items-center gap-2">
                            @svg('lucide-map-pin', 'h-5 w-5 text-accent')
                            <dt class="sr-only">สถานที่</dt>
                            <dd>{{ $race->venue_name }}</dd>
                        </div>
                    @endif
                    <div class="flex items-center gap-2">
                        @svg('lucide-users', 'h-5 w-5 text-accent')
                        <dt class="sr-only">ประเภท</dt>
                        <dd>{{ $cards->map(fn ($c) => $c['category']->formatLabel())->unique()->implode(' · ') }}</dd>
                    </div>
                </dl>

                <div class="mt-9 flex flex-wrap items-center gap-3">
                    @if ($myEntry)
                        <a href="{{ $myEntry->url() }}" class="race-cta">@svg('lucide-ticket', 'h-5 w-5') ดูใบสมัครของฉัน</a>
                        @if ($state === 'open')
                            <a href="{{ route('race.register', $race->slug) }}" class="race-ghost">@svg('lucide-user-plus', 'h-5 w-5') สมัครให้คนอื่น</a>
                        @endif
                    @elseif ($state === 'open')
                        <a href="{{ route('race.register', $race->slug) }}" class="race-cta">สมัครแข่ง @svg('lucide-arrow-right', 'h-5 w-5')</a>
                    @elseif ($state === 'soon' && $race->registration_opens_at)
                        <span class="race-cta is-disabled">เปิดรับสมัคร {{ \App\Support\ThaiDate::shortTime($race->registration_opens_at) }}</span>
                    @endif
                    <a href="#categories" class="race-ghost">ดูประเภทและราคา</a>
                </div>
                @if ($state === 'open' && $fromPrice !== null)
                    <p class="mt-4 text-[13.5px] text-white/65">
                        ค่าสมัครเริ่ม ฿{{ number_format($fromPrice) }}{{ $freeLabel ? ' · '.$freeLabel : '' }}
                        @if ($race->registration_closes_at) · ปิดรับสมัคร {{ \App\Support\ThaiDate::shortTime($race->registration_closes_at) }} @endif
                    </p>
                @endif
                {{-- สนับสนุนโดย: โลโก้บนพื้นขาว อ่านชัดบนภาพส่วนหัว --}}
                @php($heroSponsors = collect($race->sponsors ?? [])->filter(fn ($sp) => filled($sp['logo'] ?? null))->take(3))
                @if ($heroSponsors->isNotEmpty())
                    <div class="mt-7 inline-flex items-center gap-4 rounded-2xl bg-white px-4 py-2.5 shadow-xl ring-1 ring-black/5">
                        <span class="text-[11.5px] font-semibold uppercase tracking-[0.14em] text-muted">สนับสนุนโดย</span>
                        <span class="h-6 w-px bg-line"></span>
                        @foreach ($heroSponsors as $sp)
                            <img src="{{ \App\Models\Race::imageUrl($sp['logo']) }}" alt="{{ $sp['name'] ?? '' }}" class="h-8 w-auto max-w-[150px] object-contain">
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="flex flex-col gap-4 lg:items-end">
                @if ($poster)
                    <img src="{{ $poster }}" alt="โปสเตอร์ {{ $race->title() }}" class="w-full max-w-sm rounded-[28px] object-cover shadow-2xl ring-1 ring-white/15 lg:rotate-[1.5deg]" loading="lazy">
                @endif

                @if ($race->event_starts_at && $race->event_starts_at->isFuture())
                    <div class="race-tile w-full max-w-sm p-5 backdrop-blur-sm"
                         x-data="{
                            end: {{ $race->event_starts_at->getTimestampMs() }},
                            d: '--', h: '--', m: '--', s: '--',
                            tick() {
                                let t = Math.max(0, Math.floor((this.end - Date.now()) / 1000));
                                this.d = Math.floor(t / 86400); t %= 86400;
                                this.h = String(Math.floor(t / 3600)).padStart(2, '0'); t %= 3600;
                                this.m = String(Math.floor(t / 60)).padStart(2, '0');
                                this.s = String(t % 60).padStart(2, '0');
                            },
                         }"
                         x-init="tick(); setInterval(() => tick(), 1000)">
                        <p class="race-kicker text-white/60">นับถอยหลังสู่วันแข่ง</p>
                        <div class="mt-3 grid grid-cols-4 gap-2 text-center">
                            @foreach ([['d', 'วัน'], ['h', 'ชั่วโมง'], ['m', 'นาที'], ['s', 'วินาที']] as [$k, $label])
                                <div class="rounded-2xl bg-white/[0.06] py-3">
                                    <span class="block font-display text-[30px] font-extrabold tabular-nums leading-none" x-text="{{ $k }}">--</span>
                                    <span class="mt-1.5 block text-[11.5px] text-white/60">{{ $label }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if (count($slides) > 1)
                    <div class="w-full max-w-sm">
                        <div class="flex items-center justify-end gap-3 text-[12.5px]">
                            <span class="truncate font-medium text-white/80" x-text="labels[i]">{{ $slides[0]['label'] ? 'สถานี '.$slides[0]['number'].' · '.$slides[0]['label'] : '' }}</span>
                        </div>
                        <div class="mt-2.5 flex gap-1.5">
                            @foreach ($slides as $k => $s)
                                <button type="button" @click="go({{ $k }})" aria-label="ภาพที่ {{ $k + 1 }}"
                                        class="race-seg h-1 flex-1 overflow-hidden rounded-full bg-white/20 transition hover:bg-white/35"
                                        :class="{ 'is-active': i === {{ $k }}, 'is-done': i > {{ $k }} }"><span></span></button>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        </div>

        {{-- ตัวเลขสั้น ๆ ของงาน --}}
        <div class="relative border-t border-white/10 bg-[#041c28]/70 backdrop-blur-md">
            <div class="mx-auto grid max-w-6xl grid-cols-2 divide-white/10 px-4 sm:px-6 md:grid-cols-4 md:divide-x">
                @foreach ([
                    [$race->totalRunKm(), 'กม.', 'วิ่งรวม แบ่ง '.count($race->stationList()).' ช่วง'],
                    [count($race->stationList()), 'สถานี', 'วิ่ง '.$race->runLabel().' ก่อนเข้าทุกสถานี'],
                    [$cards->count(), 'ประเภท', $cards->map(fn ($c) => $c['category']->formatLabel())->unique()->implode(' และ ')],
                    [$capacity ? number_format($capacity) : '-', 'ที่', 'รับรวมทั้งงาน ทีมคู่นับเป็น 1 ที่'],
                ] as [$num, $unit, $label])
                    <div class="px-2 py-5 md:px-6">
                        <p class="font-display text-[28px] font-extrabold leading-none text-white">{{ $num }} <span class="text-[14px] font-semibold text-brand-light">{{ $unit }}</span></p>
                        <p class="mt-1.5 text-[13px] text-white/60">{{ $label }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    <div class="mx-auto max-w-6xl space-y-20 px-4 py-16 sm:px-6 sm:py-20">

        {{-- แนะนำงาน: ภาพชุด + เนื้อหา + สิ่งที่ได้รับ (ภาพใช้แกลเลอรีที่อัปโหลดช่อง 2–4 ถ้ามี) --}}
        @php($story = collect(\App\Support\RaceDefaults::STORY_SCENES)->map(fn ($key, $n) => $race->featurePhoto($n + 1, $key))->values())
        <section class="grid gap-12 lg:grid-cols-2 lg:items-center lg:gap-16">
            <div class="relative grid h-[360px] grid-cols-5 grid-rows-2 gap-3 sm:h-[500px]">
                @foreach ($story as $n => $p)
                    <figure @class(['race-photo m-0', 'col-span-3 row-span-2' => $n === 0, 'col-span-2' => $n > 0])>
                        <img src="{{ $p['src'] }}" @if ($p['srcset']) srcset="{{ $p['srcset'] }}" sizes="(min-width: 1024px) 34vw, 60vw" @endif
                             alt="{{ $p['alt'] }}" loading="lazy" decoding="async" class="h-full w-full object-cover" style="object-position: {{ $p['focus'] }}">
                        <div class="pointer-events-none absolute inset-0 bg-gradient-to-t from-[#041c28]/45 via-transparent to-transparent"></div>
                        @if ($p['label'])
                            <figcaption class="absolute left-3 top-3 rounded-full bg-black/45 px-2.5 py-1 text-[11.5px] font-semibold text-white/90 backdrop-blur-sm">{{ $p['number'] }} · {{ $p['label'] }}</figcaption>
                        @endif
                    </figure>
                @endforeach
                <div class="absolute -bottom-6 left-4 rounded-2xl bg-[#041c28] px-5 py-4 text-white shadow-2xl ring-1 ring-white/10 sm:left-8">
                    <p class="font-display text-[24px] font-extrabold leading-none">{{ $race->totalRunKm() }}<span class="ml-1 text-[13px] font-semibold text-brand-light">กม.</span> <span class="mx-1.5 text-white/30">/</span> {{ count($race->stationList()) }}<span class="ml-1 text-[13px] font-semibold text-brand-light">สถานี</span></p>
                    <p class="mt-1.5 text-[12.5px] text-white/60">วิ่งสลับสถานี จับเวลาต่อเนื่องถึงเส้นชัย</p>
                </div>
            </div>

            <div>
                <p class="race-kicker text-brand-deep">เกี่ยวกับงาน</p>
                <h2 class="mt-3 font-display text-[30px] font-extrabold leading-tight text-ink sm:text-[40px]">วัดทั้งหัวใจ<br><span class="text-brand-deep">และแรงขา</span></h2>
                @if ($race->intro)
                    <p class="mt-4 text-[16px] leading-relaxed text-muted">{!! nl2br(e($race->intro)) !!}</p>
                @endif
                @if ($race->highlights)
                    <ul class="mt-8 grid gap-x-6 gap-y-6 sm:grid-cols-2">
                        @foreach (collect($race->highlights)->reject(fn ($h) => ! $race->givesShirt() && ($h['icon'] ?? null) === 'shirt') as $h)
                            <li class="flex gap-3.5">
                                <span class="grid h-11 w-11 shrink-0 place-items-center rounded-2xl bg-accent-light/70 text-accent-ink">@svg('lucide-'.(in_array($h['icon'] ?? '', array_keys($icons), true) ? $h['icon'] : 'sparkles'), 'h-5 w-5', ['stroke-width' => '1.9'])</span>
                                <div>
                                    <p class="font-display text-[15.5px] font-bold text-ink">{{ $h['title'] ?? '' }}</p>
                                    <p class="mt-0.5 text-[13.5px] leading-relaxed text-muted">{{ $h['text'] ?? '' }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>

        {{-- ประเภทและราคา --}}
        <section id="categories" class="scroll-mt-24">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p class="race-kicker text-brand-deep">ประเภทและราคา</p>
                    <h2 class="mt-3 font-display text-[30px] font-extrabold text-ink sm:text-[36px]">เลือกแข่งแบบที่ใช่</h2>
                    <p class="mt-2 text-[15px] text-muted">ราคาเป็นบาท (THB) ต่อคน · ประเภทคู่ชำระรวมทั้งทีมครั้งเดียว · สมัครให้เพื่อนหรือครอบครัวได้</p>
                </div>
                <div class="flex flex-col items-start gap-2 sm:items-end">
                    @if ($race->registration_closes_at && $state === 'open')
                        <span class="chip bg-mist px-3 py-1.5 text-[13px] text-ink">ปิดรับสมัคร {{ \App\Support\ThaiDate::shortTime($race->registration_closes_at) }}</span>
                    @endif
                    {{-- ที่ว่างรวมทั้งงาน หนึ่งใบสมัครนับหนึ่งที่ --}}
                    @if ($race->capacity)
                        <div class="w-56">
                            <div class="flex justify-between text-[12.5px] text-muted">
                                <span>{{ $raceLeft > 0 ? 'เหลือ '.number_format($raceLeft).' ที่' : 'รับครบแล้ว' }}</span>
                                <span>รับรวม {{ number_format($race->capacity) }}</span>
                            </div>
                            <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-track">
                                <div class="h-full rounded-full bg-gradient-to-r from-brand-dark to-brand-light" style="width: {{ min(100, round(($race->capacity - $raceLeft) / $race->capacity * 100)) }}%"></div>
                            </div>
                        </div>
                    @endif
                </div>
            </div>

            {{-- เงินรางวัล overall ของแต่ละประเภท --}}
            @php($prizes = $race->prizeList())
            @if ($prizes && $cards->contains(fn ($c) => $c['category']->awards_prizes))
                @php($noPrize = $cards->reject(fn ($c) => $c['category']->awards_prizes)->map(fn ($c) => $c['category']->name))
                <div class="mt-7 grid gap-4 rounded-[24px] border border-line bg-white/85 p-4 shadow-soft sm:grid-cols-[minmax(0,15rem)_1fr] sm:items-center sm:p-5">
                    <div class="flex items-center gap-3.5 px-1">
                        <span class="grid h-11 w-11 shrink-0 place-items-center rounded-2xl bg-accent text-ink">@svg('lucide-medal', 'h-5 w-5', ['stroke-width' => '1.9'])</span>
                        <div>
                            <p class="font-display text-[16px] font-bold text-ink">เงินรางวัล Overall</p>
                            <p class="mt-0.5 text-[13.5px] text-muted">{{ $noPrize->isEmpty() ? 'ทุกประเภท' : 'ทุกประเภท ยกเว้น '.$noPrize->implode(', ') }}</p>
                        </div>
                    </div>
                    <ol class="grid gap-2 sm:gap-3 [grid-template-columns:repeat(auto-fit,minmax(92px,1fr))]">
                        @foreach ($prizes as $place => $amount)
                            <li class="rounded-2xl px-3 py-3 text-center {{ match ($place) { 1 => 'bg-gradient-to-b from-[#ffe38a] to-accent', 2 => 'bg-gradient-to-b from-white to-[#e3e9ee]', 3 => 'bg-gradient-to-b from-[#fff1e4] to-[#f3d6bd]', default => 'bg-mist' } }} ring-1 ring-black/5">
                                <p class="text-[12.5px] font-semibold text-ink/70">อันดับ {{ $place }}</p>
                                <p class="mt-0.5 font-display text-[22px] font-extrabold leading-none tabular-nums text-ink sm:text-[26px]">฿{{ number_format($amount) }}</p>
                            </li>
                        @endforeach
                    </ol>
                </div>
            @endif

            {{-- กลุ่มอายุ: จัดอันดับแยกในแต่ละประเภท ผู้แข่งไม่ต้องเลือกเอง --}}
            @if ($race->ageGroupList() && $cards->contains(fn ($c) => $c['category']->age_grouped))
                <div class="race-night mt-4 flex flex-col gap-4 rounded-[24px] px-5 py-5 text-white lg:flex-row lg:items-center lg:justify-between sm:px-6">
                    <div class="flex items-center gap-3.5">
                        <span class="grid h-11 w-11 shrink-0 place-items-center rounded-2xl bg-white/10 text-accent ring-1 ring-white/15">@svg('lucide-trophy', 'h-5 w-5', ['stroke-width' => '1.9'])</span>
                        <div>
                            @php($ungrouped = $cards->reject(fn ($c) => $c['category']->age_grouped)->map(fn ($c) => $c['category']->name))
                            <p class="font-display text-[16px] font-bold">จัดอันดับแยกตามกลุ่มอายุ{{ $ungrouped->isEmpty() ? 'ในทุกประเภท' : '' }}</p>
                            @if ($ungrouped->isNotEmpty())
                                <p class="mt-0.5 text-[13.5px] leading-relaxed text-white/65">ยกเว้น {{ $ungrouped->implode(', ') }}</p>
                            @endif
                        </div>
                    </div>
                    <ul class="flex flex-wrap gap-2">
                        @foreach ($race->ageGroupList() as $g)
                            <li class="rounded-full bg-white/[0.08] px-3.5 py-1.5 font-display text-[14px] font-bold tabular-nums ring-1 ring-white/15">{{ \App\Models\Race::ageGroupText($g['label']) }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @foreach ($cards->groupBy(fn ($c) => $c['category']->requiresGuardian() ? 'youth' : 'adult-'.$c['category']->team_size) as $key => $group)
                @php($head = $group->first()['category'])
                @php($size = $head->team_size)
                <div class="mt-8">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span class="grid h-9 w-9 place-items-center rounded-xl {{ $head->requiresGuardian() ? 'bg-accent text-ink' : 'bg-[#041c28] text-white' }}">@svg($head->requiresGuardian() ? 'lucide-baby' : ($size > 1 ? 'lucide-users' : 'lucide-user'), 'h-4.5 w-4.5', ['style' => 'width:18px;height:18px'])</span>
                        <h3 class="font-display text-[20px] font-extrabold text-ink">{{ $head->requiresGuardian() ? 'เด็ก' : $head->formatLabel() }}</h3>
                        <span class="text-[14px] text-muted">
                            @if ($head->requiresGuardian())
                                {{ $group->map(fn ($c) => $c['category']->formatLabel())->unique()->implode('และ') }} · {{ $head->ageLabel() }} ณ วันแข่ง · น้ำหนักเบา · ผู้ปกครองเป็นผู้สมัคร
                            @else
                                {{ $size > 1 ? 'ทีมละ '.$size.' คน · กรอกรายชื่อครบทั้งสองคน' : '' }}
                            @endif
                        </span>
                    </div>
                    <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($group as $card)
                            @php($c = $card['category'])
                            @php($p = $card['price'])
                            @php($full = $card['remaining'] !== null && $card['remaining'] <= 0)
                            <article class="card flex flex-col overflow-hidden {{ $full ? 'opacity-70' : '' }}">
                                <div class="flex items-start justify-between gap-3 border-b border-line px-5 pb-4 pt-5">
                                    <div>
                                        <h4 class="font-display text-[19px] font-extrabold text-ink">{{ $c->name }}</h4>
                                        @if ($c->description)<p class="mt-1 text-[13.5px] text-muted">{{ $c->description }}</p>@endif
                                    </div>
                                    @if ($full)
                                        <span class="chip shrink-0 bg-red-50 text-red-700">เต็มแล้ว</span>
                                    @elseif ($p['label'])
                                        <span class="chip shrink-0 bg-accent text-ink">{{ $p['label'] }}</span>
                                    @endif
                                </div>
                                <div class="flex flex-1 flex-col px-5 pb-5 pt-4">
                                    <div class="flex items-baseline gap-2">
                                        <span class="font-display text-[34px] font-extrabold leading-none {{ $p['price'] > 0 ? 'text-ink' : 'text-emerald-700' }}">{{ $p['price'] > 0 ? '฿'.number_format($c->perPerson($p['price'])) : 'ฟรี' }}</span>
                                        @if ($p['was'])
                                            <span class="text-[17px] font-semibold text-muted line-through decoration-2">฿{{ number_format($c->perPerson($p['was'])) }}</span>
                                        @endif
                                        @if ($p['price'] > 0 || $p['was'])<span class="text-[13px] text-muted">ต่อคน</span>@endif
                                    </div>
                                    @if ($c->isTeam() && $p['price'] > 0)
                                        <p class="mt-1.5 text-[13px] text-muted">ทีม {{ $c->team_size }} คน ชำระรวม ฿{{ number_format($p['price']) }}</p>
                                    @endif
                                    @if ($p['label'])
                                        <p class="mt-2 text-[13px] text-accent-ink">
                                            {{ $p['label'] }}
                                            @if ($p['until']) ถึง {{ \App\Support\ThaiDate::shortTime($p['until']) }} @endif
                                            @if ($p['left'] !== null) · เหลือ {{ $p['left'] }} {{ $c->isTeam() ? 'ทีม' : 'ที่' }} @endif
                                        </p>
                                    @endif

                                    {{-- แถบที่ว่างต่อประเภท แสดงเมื่อประเภทนี้จำกัดจำนวนแยก (ไม่จำกัดแยก = ใช้ยอดรวมของงานด้านบน) --}}
                                    @if ($c->capacity !== null)
                                        @php($taken = max(0, $c->capacity - (int) $c->remaining()))
                                        <div class="mt-4">
                                            <div class="flex justify-between text-[12.5px] text-muted">
                                                <span>{{ $full ? 'รับครบแล้ว' : 'เหลือ '.$card['remaining'].' '.($c->isTeam() ? 'ทีม' : 'ที่') }}</span>
                                                <span>รับ {{ $c->capacity }}</span>
                                            </div>
                                            <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-track">
                                                <div class="h-full rounded-full bg-gradient-to-r from-brand-dark to-brand-light" style="width: {{ $c->capacity ? min(100, round($taken / $c->capacity * 100)) : 0 }}%"></div>
                                            </div>
                                        </div>
                                    @elseif ($full)
                                        <p class="mt-4 text-[12.5px] font-medium text-red-700">รับครบแล้ว</p>
                                    @endif

                                    <div class="mt-5 flex-1"></div>
                                    @if ($state === 'open' && ! $full)
                                        <a href="{{ route('race.register', ['slug' => $race->slug, 'category' => $c->id]) }}" class="inline-flex min-h-[46px] items-center justify-center gap-2 rounded-full bg-[#041c28] text-[15px] font-semibold text-white transition hover:bg-brand-dark">
                                            สมัครประเภทนี้ @svg('lucide-arrow-right', 'h-4 w-4')
                                        </a>
                                    @endif
                                </div>
                            </article>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </section>

    </div>

    {{-- แถบภาพเต็มจอกลางหน้า (แกลเลอรีช่องแรกถ้ามี) --}}
    @php($band = $race->featurePhoto(0, 'farmers'))
    <section class="relative isolate overflow-hidden bg-[#041c28] text-white">
        <img src="{{ $band['src'] }}" @if ($band['srcset']) srcset="{{ $band['srcset'] }}" sizes="100vw" @endif alt="{{ $band['alt'] }}"
             loading="lazy" decoding="async" class="absolute inset-y-0 right-0 -z-10 h-full w-full object-cover md:w-[68%]" style="object-position: {{ $band['focus'] }}">
        <div class="race-band-split absolute inset-0 -z-10"></div>
        <div class="hero-grain pointer-events-none absolute inset-0 -z-10"></div>
        <div class="mx-auto max-w-6xl px-4 py-20 sm:px-6 sm:py-28 lg:py-36">
            <p class="race-kicker text-accent">
                {{ $race->event_starts_at ? \App\Support\ThaiDate::long($race->event_starts_at) : $race->title() }}{{ $race->venue_name ? ' · '.$race->venue_name : '' }}
            </p>
            <p class="race-wordmark mt-5 text-[54px] sm:text-[88px] lg:text-[108px]">
                <span class="block">{{ $race->totalRunKm() }} KM</span>
                <span class="race-outline block">{{ count($race->stationList()) }} Stations</span>
            </p>
            <p class="mt-6 max-w-md text-[16.5px] leading-relaxed text-white/80">แข่งกับนาฬิกา แข่งกับตัวเอง ตั้งแต่ปล่อยตัวจนถึงเส้นชัย จะมาคนเดียวหรือมากับคู่ก็ไปให้สุดได้</p>
            <div class="mt-8 flex flex-wrap gap-3">
                @if ($state === 'open')
                    <a href="{{ route('race.register', $race->slug) }}" class="race-cta">สมัครแข่ง @svg('lucide-arrow-right', 'h-5 w-5')</a>
                @endif
                <a href="#format" class="race-ghost">ดูทั้ง {{ count($race->stationList()) }} สถานี</a>
            </div>
        </div>
    </section>

    <div class="mx-auto max-w-6xl space-y-20 px-4 py-16 sm:px-6 sm:py-20">
        {{-- รูปแบบการแข่ง --}}
        <section id="format" class="scroll-mt-24">
            <p class="race-kicker text-brand-deep">รูปแบบการแข่ง</p>
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h2 class="mt-3 font-display text-[30px] font-extrabold text-ink sm:text-[36px]">วิ่ง {{ $race->runLabel() }} สลับ {{ count($race->stationList()) }} สถานี</h2>
                    <p class="mt-2 max-w-2xl text-[15px] text-muted">วิ่ง {{ $race->runLabel() }} ก่อนเข้าทุกสถานี ทำครบแล้วออกไปวิ่งช่วงถัดไป จนจบสถานีสุดท้ายที่เส้นชัย เวลานับต่อเนื่องตั้งแต่ปล่อยตัว</p>
                </div>
                <div class="flex items-center gap-2 rounded-full bg-[#041c28] px-4 py-2 text-[13.5px] font-semibold text-white">
                    @svg('lucide-footprints', 'h-4 w-4 text-accent') {{ count($race->stationList()) }} ช่วง · วิ่งรวม {{ $race->totalRunKm() }} กม.
                </div>
            </div>

            <ol class="mt-8 grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
                @foreach ($race->stationList() as $i => $s)
                    @php($img = $race->stationImageUrl($s))
                    <li class="group relative overflow-hidden rounded-[22px] bg-[#041c28] text-white shadow-soft ring-1 ring-black/5">
                        <div class="relative aspect-square overflow-hidden">
                            @if ($img)
                                <img src="{{ $img }}" alt="{{ $s['name'] }}" loading="lazy" decoding="async" width="640" height="640"
                                     class="h-full w-full object-cover transition duration-700 ease-out group-hover:scale-[1.04]">
                            @else
                                <div class="grid h-full w-full place-items-center bg-[radial-gradient(circle_at_30%_20%,rgba(43,187,215,0.25),transparent_60%)]">
                                    <x-station-icon :name="$s['icon'] ?? 'kettlebell'" class="h-16 w-16 text-accent" stroke="1.6" />
                                </div>
                            @endif
                            <div class="pointer-events-none absolute inset-0 bg-gradient-to-t from-[#041c28] via-[#041c28]/35 to-transparent"></div>
                            <span class="absolute left-3 top-3 rounded-full bg-black/45 px-2.5 py-1 text-[11.5px] font-semibold text-white/90 backdrop-blur-sm">
                                @svg('lucide-footprints', 'mr-1 inline h-3 w-3 align-[-1px] text-accent')วิ่ง {{ $race->runLabel() }}
                            </span>
                            <span class="absolute right-3 top-1 font-display text-[44px] font-extrabold leading-none text-white/35 sm:text-[52px]">{{ $i + 1 }}</span>
                            <div class="absolute inset-x-0 bottom-0 p-3.5 sm:p-4">
                                <p class="font-display text-[16px] font-extrabold leading-tight sm:text-[18px]">{{ $s['name'] }}</p>
                                <div class="mt-1 flex items-end justify-between gap-2">
                                    <p class="truncate text-[12.5px] text-white/65">{{ $s['thai'] ?? '' }}</p>
                                    @if (filled($s['spec'] ?? null))
                                        <p class="shrink-0 font-display text-[20px] font-extrabold leading-none text-accent sm:text-[24px]">{{ $s['spec'] }}</p>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ol>

            @if ($weightColumns)
                <div class="card mt-8 overflow-hidden">
                    <div class="card-head flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-display text-[17px] font-bold text-grad">น้ำหนักอุปกรณ์ตามประเภท</h3>
                        <a href="{{ route('race.rules', $race->slug) }}" class="text-[13px] font-medium text-brand-deep hover:underline">อ่านมาตรฐานแต่ละสถานี</a>
                    </div>
                    <div class="overflow-x-auto">
                        @include('race.partials.weights', ['race' => $race, 'columns' => $weightColumns])
                    </div>
                </div>
            @endif
        </section>

        {{-- กำหนดการ --}}
        @if ($race->schedule || $race->event_starts_at || $race->venue_name)
            <section id="schedule" class="scroll-mt-24 grid gap-8 lg:grid-cols-[1fr_1.15fr] lg:items-start">
                @if ($race->schedule || $race->event_starts_at)
                    <div class="lg:pt-2">
                        <p class="race-kicker text-brand-deep">กำหนดการวันงาน</p>
                        <h2 class="mt-3 font-display text-[30px] font-extrabold text-ink">{{ $race->event_starts_at ? \App\Support\ThaiDate::long($race->event_starts_at) : 'วันแข่ง' }}</h2>
                        @if (! $race->schedule)
                            <p class="mt-3 text-[15px] text-muted">รายละเอียดเวลาจะแจ้งให้ทราบอีกครั้ง</p>
                        @endif
                        @if ($race->schedule)
                        <ol class="mt-6 space-y-0">
                            @foreach ($race->schedule as $row)
                                <li class="relative flex gap-5 pb-6 last:pb-0">
                                    <span class="w-16 shrink-0 pt-0.5 font-display text-[17px] font-extrabold tabular-nums text-brand-deep">{{ $row['time'] ?? '' }}</span>
                                    <span class="relative flex-1 border-l-2 border-line pl-5 text-[15.5px] text-ink">
                                        <span class="absolute -left-[7px] top-1.5 h-3 w-3 rounded-full border-2 border-white bg-brand-deep ring-2 ring-brand-light/40"></span>
                                        {{ $row['title'] ?? '' }}
                                    </span>
                                </li>
                            @endforeach
                        </ol>
                        @endif
                    </div>
                @endif
                @if ($race->venue_name && $race->showsMap())
                    {{-- สถานที่จัดงาน: แผนที่ฝัง + ปุ่มนำทาง --}}
                    <div id="venue" class="scroll-mt-24 overflow-hidden rounded-[28px] bg-[#041c28] text-white shadow-soft ring-1 ring-black/5 {{ $race->schedule || $race->event_starts_at ? '' : 'lg:col-span-2' }}">
                        <div class="relative h-[260px] bg-mist sm:h-[320px]">
                            <iframe src="{{ $race->mapEmbedUrl() }}" title="แผนที่ {{ $race->venue_name }}" loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen
                                    class="absolute inset-0 h-full w-full border-0"></iframe>
                        </div>
                        <div class="flex flex-col gap-5 p-6 sm:flex-row sm:items-end sm:justify-between sm:p-7">
                            <div class="min-w-0">
                                <p class="race-kicker text-white/60">สถานที่จัดงาน</p>
                                <p class="mt-2 font-display text-[22px] font-extrabold leading-tight sm:text-[24px]">{{ $race->venue_name }}</p>
                                @if ($race->venue_address)<p class="mt-1.5 text-[14.5px] leading-relaxed text-white/75">{!! nl2br(e($race->venue_address)) !!}</p>@endif
                            </div>
                            <div class="flex shrink-0 flex-wrap gap-2">
                                <a href="{{ $race->mapDirectionsUrl() }}" target="_blank" rel="noopener" class="inline-flex min-h-[44px] items-center gap-2 rounded-full bg-accent px-5 text-[14.5px] font-bold text-ink transition hover:bg-accent-light">@svg('lucide-navigation', 'h-4 w-4') นำทาง</a>
                                <a href="{{ $race->mapOpenUrl() }}" target="_blank" rel="noopener" class="inline-flex min-h-[44px] items-center gap-2 rounded-full px-4 text-[14.5px] font-semibold text-white ring-1 ring-white/25 transition hover:bg-white/10">Google Maps @svg('lucide-arrow-up-right', 'h-4 w-4')</a>
                            </div>
                        </div>
                    </div>
                @elseif ($race->venue_name)
                    {{-- กล่องสถานที่แบบไม่มีแผนที่: พื้นเข้มทึบพร้อมรูป --}}
                    @php($venuePhoto = $race->featurePhoto(5, 'ski'))
                    <div id="venue" class="relative isolate flex min-h-[300px] scroll-mt-24 flex-col justify-between gap-6 overflow-hidden rounded-[28px] bg-[#041c28] p-6 text-white shadow-soft sm:p-7">
                        <img src="{{ $venuePhoto['src'] }}" @if ($venuePhoto['srcset']) srcset="{{ $venuePhoto['srcset'] }}" sizes="(min-width: 1024px) 460px, 100vw" @endif alt=""
                             loading="lazy" decoding="async" class="absolute inset-0 -z-10 h-full w-full object-cover" style="object-position: {{ $venuePhoto['focus'] }}">
                        <div class="absolute inset-0 -z-10 bg-gradient-to-t from-[#041c28] via-[#041c28]/85 to-[#041c28]/45"></div>
                        <div>
                            <span class="grid h-11 w-11 place-items-center rounded-2xl bg-white/10 text-accent ring-1 ring-white/15">@svg('lucide-map-pin', 'h-5 w-5', ['stroke-width' => '1.9'])</span>
                            <p class="race-kicker mt-5 text-white/65">สถานที่จัดงาน</p>
                            <p class="mt-2 font-display text-[24px] font-extrabold leading-tight text-white">{{ $race->venue_name }}</p>
                            @if ($race->venue_address)<p class="mt-2 text-[14.5px] leading-relaxed text-white/80">{!! nl2br(e($race->venue_address)) !!}</p>@endif
                        </div>
                        @if ($race->mapOpenUrl())
                            <a href="{{ $race->mapOpenUrl() }}" target="_blank" rel="noopener" class="race-ghost self-start">@svg('lucide-map-pin', 'h-4 w-4') เปิดแผนที่</a>
                        @endif
                    </div>
                @endif
            </section>
        @endif

        {{-- แกลเลอรี --}}
        @if ($race->gallery)
            <section>
                <p class="race-kicker text-brand-deep">บรรยากาศ</p>
                <div class="mt-5 columns-2 gap-3 md:columns-3 [&>img]:mb-3">
                    @foreach ($race->gallery as $path)
                        <img src="{{ \App\Models\Race::imageUrl($path) }}" alt="" class="w-full break-inside-avoid rounded-2xl object-cover" loading="lazy">
                    @endforeach
                </div>
            </section>
        @endif

        {{-- ผู้สนับสนุน --}}
        @if ($race->sponsors)
            <section class="rounded-[28px] border border-line bg-white/85 px-6 py-9 text-center shadow-soft sm:px-10">
                <p class="race-kicker text-muted">สนับสนุนโดย</p>
                <div class="mt-6 flex flex-wrap items-start justify-center gap-x-14 gap-y-8">
                    @foreach ($race->sponsors as $sp)
                        @php($logo = \App\Models\Race::imageUrl($sp['logo'] ?? null))
                        @if (filled($sp['url'] ?? null))<a href="{{ $sp['url'] }}" target="_blank" rel="noopener" class="group flex flex-col items-center gap-3">@else<span class="flex flex-col items-center gap-3">@endif
                            @if ($logo)<img src="{{ $logo }}" alt="{{ $sp['name'] ?? '' }}" class="h-14 w-auto max-w-[260px] object-contain transition group-hover:scale-[1.03]" loading="lazy">@endif
                            <span class="{{ $logo ? 'text-[13.5px] text-muted group-hover:text-ink' : 'font-display text-[18px] font-bold text-ink' }}">{{ $sp['name'] ?? '' }}</span>
                        @if (filled($sp['url'] ?? null))</a>@else</span>@endif
                    @endforeach
                </div>
            </section>
        @endif

        {{-- คำถามที่พบบ่อย (ปิดไว้ได้ในหลังบ้าน) --}}
        @if ($race->showsFaqs())
            <section id="faq" class="scroll-mt-24 grid gap-8 lg:grid-cols-[1fr_1.6fr]">
                <div>
                    <p class="race-kicker text-brand-deep">คำถามที่พบบ่อย</p>
                    <h2 class="mt-3 font-display text-[30px] font-extrabold text-ink">มีคำถาม?</h2>
                    <p class="mt-2 text-[15px] text-muted">ไม่เจอคำตอบที่ต้องการ ติดต่อทีมงานได้ตามช่องทางท้ายหน้า{{ $race->contact_line ? ' หรือ LINE '.$race->contact_line : '' }}</p>
                </div>
                <div class="divide-y divide-line rounded-[24px] border border-line bg-white/80">
                    @foreach ($race->faqs as $faq)
                        <details class="group px-5 py-4 [&_summary::-webkit-details-marker]:hidden">
                            <summary class="flex cursor-pointer list-none items-center justify-between gap-4 text-[15.5px] font-semibold text-ink">
                                {{ $faq['q'] ?? '' }}
                                <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-mist text-ink transition group-open:rotate-180">@svg('lucide-chevron-down', 'h-4 w-4')</span>
                            </summary>
                            <p class="mt-3 text-[14.5px] leading-relaxed text-muted">{!! nl2br(e($faq['a'] ?? '')) !!}</p>
                        </details>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- ปิดท้าย --}}
        @php($closing = $race->featurePhoto(4, 'burpee'))
        <section class="race-night relative isolate overflow-hidden rounded-[32px] px-6 py-14 text-white sm:px-12 sm:py-20">
            <img src="{{ $closing['src'] }}" @if ($closing['srcset']) srcset="{{ $closing['srcset'] }}" sizes="(min-width: 1152px) 1104px, 100vw" @endif alt=""
                 loading="lazy" decoding="async" class="absolute inset-0 -z-10 h-full w-full object-cover" style="object-position: {{ $closing['focus'] }}">
            <div class="race-band-shade absolute inset-0 -z-10"></div>
            <div class="relative flex flex-col items-start justify-between gap-6 md:flex-row md:items-center">
                <div>
                    <p class="race-wordmark text-[32px] sm:text-[44px]">พร้อมไหม?</p>
                    <p class="mt-2 max-w-lg text-[15.5px] text-white/75">อ่านกติกาให้เข้าใจก่อนสมัคร สมัครแล้วชำระภายใน {{ $race->hold_minutes }} นาทีเพื่อยืนยันที่ของคุณ</p>
                </div>
                <div class="flex flex-wrap gap-3">
                    @if ($state === 'open')
                        <a href="{{ route('race.register', $race->slug) }}" class="race-cta">{{ $myEntry ? 'สมัครให้คนอื่น' : 'สมัครแข่ง' }} @svg('lucide-arrow-right', 'h-5 w-5')</a>
                    @endif
                    @if ($myEntry)
                        <a href="{{ $myEntry->url() }}" class="race-ghost">ดูใบสมัครของฉัน</a>
                    @endif
                    <a href="{{ route('race.rules', $race->slug) }}" class="race-ghost">กติกาการแข่งขัน</a>
                </div>
            </div>
        </section>
    </div>

    {{-- ปุ่มสมัครติดล่างจอบนมือถือ --}}
    @if ($state === 'open' && ! $myEntry)
        <div class="sticky bottom-0 z-30 border-t border-line bg-white/95 px-4 py-3 backdrop-blur-md md:hidden">
            <div class="flex items-center justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-[12px] text-muted">ค่าสมัครเริ่ม</p>
                    <p class="font-display text-[20px] font-extrabold leading-tight text-ink">฿{{ number_format((float) $fromPrice) }}@if ($freeLabel)<span class="ms-1.5 font-sans text-[12.5px] font-semibold text-emerald-700">{{ $freeLabel }}</span>@endif</p>
                </div>
                <a href="{{ route('race.register', $race->slug) }}" class="race-cta !min-h-[46px] !px-6 !text-[15px]">สมัครแข่ง</a>
            </div>
        </div>
    @endif
</x-layouts.race-page>
