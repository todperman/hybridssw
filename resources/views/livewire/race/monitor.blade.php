{{--
    แดชบอร์ดงานแข่งของทีมจัดงาน (ดู App\Support\RaceMonitor)
    จุดเด่นจุดเดียวคือ "กริดสตาร์ท": หนึ่งช่องต่อหนึ่งที่ ทองคือชำระแล้ว ขอบฟ้าคือรอชำระ
    ทองและฟ้าใช้กับสองสถานะนี้ทั้งหน้า แท่งอื่นที่เป็นแค่จำนวนใช้สีเทาฟ้า (ตรวจสีบนพื้นเข้มแล้ว)
--}}
@php
    $phase = $m->phase();
    $registration = $phase === \App\Support\RaceMonitor::PHASE_REGISTRATION;
    $places = $m->places();
    $checkIn = $m->checkIn();
    $grid = $m->grid();
    $chart = $m->chart();
    $money = $m->money();
    $pace = $m->pace();
    $categories = $m->categories();
    $athletes = $m->athletes();
    $actions = $m->actions();
    $recent = $m->recent();
    $state = $race->registrationState();
    $daysToRace = $m->daysUntil($race->event_starts_at);
    $daysToClose = $m->daysUntil($race->registration_closes_at);
    $entriesUrl = \App\Filament\Resources\RaceEntries\RaceEntryResource::getUrl(panel: 'admin');
    $entryUrl = fn ($e) => \App\Filament\Resources\RaceEntries\RaceEntryResource::getUrl('view', ['record' => $e], panel: 'admin');
    $baht = fn ($v) => '฿'.number_format((float) $v);
    $catScale = max(1, $categories->max(fn ($r) => $r['confirmed'] + $r['holding']));
    $ageScale = max(1, collect($athletes['age_groups'])->max('count'));
    $methodScale = max(1, collect($money['methods'])->max('amount'));
    $genderTotal = max(1, $athletes['male'] + $athletes['female']);
    $stateTone = match ($state) {
        \App\Models\Race::STATE_OPEN => 'is-open',
        \App\Models\Race::STATE_SOON => 'is-soon',
        default => 'is-closed',
    };
    $genderIcon = fn ($c) => match ($c->gender_rule?->value) {
        'male' => 'lucide-mars',
        'female' => 'lucide-venus',
        'mixed' => 'lucide-venus-and-mars',
        default => $c->requiresGuardian() ? 'lucide-baby' : ($c->isTeam() ? 'lucide-users' : 'lucide-user'),
    };
@endphp

<div wire:poll.{{ $board ? '10s' : '30s' }} class="min-h-screen">
    {{-- แถบบน --}}
    <header class="sticky top-0 z-30 border-b border-[var(--m-line)] bg-[#041c28]/90 backdrop-blur-md">
        <div class="mx-auto flex h-14 max-w-[1400px] items-center justify-between gap-3 px-4 sm:px-6 lg:px-8">
            <div class="flex min-w-0 items-center gap-3">
                <img src="{{ asset('img/brand-light.png') }}" alt="Hybrid SSW" class="h-7 w-auto shrink-0">
                <span class="hidden h-5 w-px bg-white/15 sm:block"></span>
                <span class="hidden truncate text-[14px] font-medium text-[var(--m-muted)] sm:inline">แดชบอร์ดงานแข่ง</span>
            </div>
            <div class="flex shrink-0 items-center gap-1 sm:gap-2">
                <span class="monitor-live" title="รีเฟรชเองทุก {{ $board ? 10 : 30 }} วินาที">
                    <span class="monitor-live-dot" aria-hidden="true"></span>
                    <span class="hidden sm:inline">อัปเดต</span>
                    <span class="tabular-nums">{{ $m->now->format('H:i:s') }}</span>
                </span>
                <a href="{{ route('race.cards', $race->slug) }}" class="monitor-link">
                    @svg('lucide-id-card', 'h-4 w-4')<span class="hidden md:inline">ลงทะเบียนการ์ด</span>
                </a>
                <a href="{{ $race->url() }}" target="_blank" rel="noopener" class="monitor-link">
                    @svg('lucide-square-arrow-out-up-right', 'h-4 w-4')<span class="hidden md:inline">หน้างานแข่ง</span>
                </a>
                <a href="{{ $entriesUrl }}" target="_blank" rel="noopener" class="monitor-link">
                    @svg('lucide-list-checks', 'h-4 w-4')<span class="hidden md:inline">ใบสมัครในหลังบ้าน</span>
                </a>
            </div>
        </div>
    </header>

    {{-- กริดสตาร์ท --}}
    <section class="mx-auto max-w-[1400px] px-4 pb-10 pt-8 sm:px-6 lg:px-8">
        <div class="flex flex-wrap items-end justify-between gap-x-6 gap-y-3">
            <div class="min-w-0">
                <h1 class="font-display text-[26px] font-bold leading-tight text-white sm:text-[30px]">{{ $race->title() }}</h1>
                <p class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-[14.5px] text-[var(--m-muted)]">
                    <span class="monitor-state {{ $stateTone }}">{{ $race->registration_paused && $state === \App\Models\Race::STATE_CLOSED ? 'ปิดรับชั่วคราว' : $race->stateLabel() }}</span>
                    @if ($race->event_starts_at)
                        <span>{{ \App\Support\ThaiDate::long($race->event_starts_at) }} เวลา {{ $race->event_starts_at->format('H:i') }} น.</span>
                    @endif
                    @if ($race->venue_name)<span>{{ $race->venue_name }}</span>@endif
                </p>
            </div>
        </div>

        <div class="mt-8 grid gap-x-12 gap-y-8 lg:grid-cols-[300px_minmax(0,1fr)] xl:grid-cols-[340px_minmax(0,1fr)]">
            <div>
                @if ($registration)
                    <p class="text-[15px] text-[var(--m-muted)]">ชำระแล้ว</p>
                    <p class="mt-1 flex items-baseline gap-3">
                        <span class="monitor-hero">{{ number_format($places['confirmed']) }}</span>
                        @if ($places['capacity'])
                            <span class="text-[22px] font-medium text-[var(--m-muted)]">จาก {{ number_format($places['capacity']) }} ที่</span>
                        @else
                            <span class="text-[22px] font-medium text-[var(--m-muted)]">ใบ</span>
                        @endif
                    </p>
                    <ul class="mt-5 space-y-2 text-[15px]">
                        <li class="flex items-center gap-3"><span class="monitor-cell is-confirmed is-key"></span><span class="flex-1">ชำระแล้ว</span><span class="tabular-nums">{{ number_format($places['confirmed']) }}</span></li>
                        <li class="flex items-center gap-3"><span class="monitor-cell is-holding is-key"></span><span class="flex-1">รอชำระ ยังถือที่ไว้</span><span class="tabular-nums">{{ number_format($places['holding']) }}</span></li>
                        @if ($places['open'] !== null)
                            <li class="flex items-center gap-3"><span class="monitor-cell is-open is-key"></span><span class="flex-1">ว่าง</span><span class="tabular-nums">{{ number_format($places['open']) }}</span></li>
                        @endif
                    </ul>
                @else
                    <p class="text-[15px] text-[var(--m-muted)]">{{ $phase === \App\Support\RaceMonitor::PHASE_RACE_DAY ? 'เช็กอินแล้ว' : 'มาแข่ง' }}</p>
                    <p class="mt-1 flex items-baseline gap-3">
                        <span class="monitor-hero">{{ number_format($checkIn['checked_in']) }}</span>
                        <span class="text-[22px] font-medium text-[var(--m-muted)]">จาก {{ number_format($checkIn['confirmed']) }} ใบ</span>
                    </p>
                    <ul class="mt-5 space-y-2 text-[15px]">
                        <li class="flex items-center gap-3"><span class="monitor-cell is-checked is-key"></span><span class="flex-1">เช็กอินแล้ว</span><span class="tabular-nums">{{ number_format($checkIn['checked_in']) }}</span></li>
                        <li class="flex items-center gap-3"><span class="monitor-cell is-waiting is-key"></span><span class="flex-1">ยังไม่มา</span><span class="tabular-nums">{{ number_format($checkIn['confirmed'] - $checkIn['checked_in']) }}</span></li>
                    </ul>
                @endif

                <dl class="mt-7 divide-y divide-[var(--m-line)] border-y border-[var(--m-line)] text-[15px]">
                    @if ($registration)
                        <div class="flex items-baseline justify-between gap-4 py-3">
                            <dt class="text-[var(--m-muted)]">วันแข่ง</dt>
                            <dd class="text-end"><span class="font-semibold text-white">{{ $daysToRace === null ? 'ยังไม่กำหนด' : ($daysToRace === 0 ? 'วันนี้' : 'อีก '.$daysToRace.' วัน') }}</span></dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 py-3">
                            <dt class="text-[var(--m-muted)]">{{ $state === \App\Models\Race::STATE_SOON ? 'เปิดรับสมัคร' : 'ปิดรับสมัคร' }}</dt>
                            <dd class="text-end">
                                @switch($state)
                                    @case(\App\Models\Race::STATE_SOON)
                                        <span class="font-semibold text-white">{{ \App\Support\ThaiDate::shortTime($race->registration_opens_at) }}</span>
                                        @break
                                    @case(\App\Models\Race::STATE_OPEN)
                                        <span class="font-semibold text-white">{{ $daysToClose === null ? 'ไม่กำหนด' : ($daysToClose === 0 ? 'คืนนี้' : 'อีก '.$daysToClose.' วัน') }}</span>
                                        @if ($race->registration_closes_at)<span class="block text-[13px] text-[var(--m-muted)]">{{ \App\Support\ThaiDate::shortTime($race->registration_closes_at) }}</span>@endif
                                        @break
                                    @case(\App\Models\Race::STATE_DRAFT)
                                        <span class="font-semibold text-white">ยังเป็นร่าง</span>
                                        <span class="block text-[13px] text-[var(--m-muted)]">ยังไม่แสดงบนหน้าเว็บ</span>
                                        @break
                                    @default
                                        <span class="font-semibold text-white">{{ $race->registration_paused ? 'ปิดชั่วคราว' : 'ปิดแล้ว' }}</span>
                                        @if ($race->registration_paused)<span class="block text-[13px] text-[var(--m-muted)]">เปิดอีกครั้งได้ในหลังบ้าน</span>@endif
                                @endswitch
                            </dd>
                        </div>
                        @if ($state === \App\Models\Race::STATE_OPEN)
                            <div class="flex items-baseline justify-between gap-4 py-3">
                                <dt class="text-[var(--m-muted)]">แนวโน้ม</dt>
                                <dd class="text-end">
                                    <span class="font-semibold text-white">{{ rtrim(rtrim(number_format($pace['per_day'], 1), '0'), '.') }} ที่ต่อวัน</span>
                                    <span class="block text-[13px] text-[var(--m-muted)]">
                                        @if ($pace['per_day'] <= 0)
                                            ยังไม่มีใบที่ชำระใน {{ $pace['days'] }} วันล่าสุด
                                        @elseif ($pace['fills_before_close'])
                                            ถ้าเร็วเท่านี้ เต็มราว {{ \App\Support\ThaiDate::short($pace['fill_date']) }}
                                        @elseif ($pace['at_close'] !== null)
                                            ถ้าเร็วเท่านี้ ถึงวันปิดรับได้ราว {{ number_format($pace['at_close']) }} ที่
                                        @else
                                            เฉลี่ย {{ $pace['days'] }} วันล่าสุด
                                        @endif
                                    </span>
                                </dd>
                            </div>
                        @endif
                    @else
                        <div class="flex items-baseline justify-between gap-4 py-3">
                            <dt class="text-[var(--m-muted)]">ปล่อยตัว</dt>
                            <dd class="font-semibold text-white">{{ $race->event_starts_at?->format('H:i') }} น.</dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 py-3">
                            <dt class="text-[var(--m-muted)]">ออก BIB แล้ว</dt>
                            <dd class="font-semibold text-white">{{ number_format($checkIn['bibs']) }} จาก {{ number_format($checkIn['confirmed']) }}</dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 py-3">
                            <dt class="text-[var(--m-muted)]">ผู้แข่ง</dt>
                            <dd class="font-semibold text-white">{{ number_format($athletes['people']) }} คน</dd>
                        </div>
                    @endif
                </dl>
            </div>

            <div class="min-w-0">
                @if ($grid)
                    <div class="monitor-grid" role="img"
                         aria-label="{{ $registration
                            ? 'ชำระแล้ว '.$places['confirmed'].' รอชำระ '.$places['holding'].($places['open'] !== null ? ' ว่าง '.$places['open'] : '').' ที่'
                            : 'เช็กอินแล้ว '.$checkIn['checked_in'].' จาก '.$checkIn['confirmed'].' ใบ' }}">
                        @foreach ($grid as $i => $cell)
                            <span @class(['monitor-cell', 'is-'.$cell['state'], 'is-'.$cell['shape']])
                                  @if ($cell['title']) title="{{ $cell['title'] }}" style="--i: {{ $i }}" @endif></span>
                        @endforeach
                    </div>
                    <div class="mt-4 flex flex-wrap items-center gap-x-6 gap-y-2 text-[13.5px] text-[var(--m-muted)]">
                        <span class="flex items-center gap-2"><span class="monitor-cell is-confirmed is-solo is-key"></span>เดี่ยว</span>
                        <span class="flex items-center gap-2"><span class="monitor-cell is-confirmed is-team is-key"></span>คู่ ช่องแบ่งครึ่งคือสองคน</span>
                        <span class="flex items-center gap-2"><span class="monitor-cell is-confirmed is-youth is-key"></span>เด็ก</span>
                        <span class="sm:ms-auto">{{ $registration ? 'หนึ่งช่องต่อหนึ่งใบ เรียงตามลำดับที่ชำระ' : 'หนึ่งช่องต่อหนึ่งใบ เรียงตาม BIB' }} · ชี้ที่ช่องเพื่อดูชื่อ</span>
                    </div>
                @else
                    <div class="grid h-full min-h-[200px] place-items-center rounded-[22px] border border-dashed border-[var(--m-line)] p-8 text-center text-[15px] text-[var(--m-muted)]">
                        {{ $registration ? 'งานนี้ไม่ได้จำกัดจำนวนรับรวม และยังไม่มีใบสมัคร ใบแรกจะขึ้นที่นี่ทันทีที่มีคนสมัคร' : 'ยังไม่มีใบที่ชำระแล้ว' }}
                    </div>
                @endif
            </div>
        </div>
    </section>

    <div class="mx-auto grid max-w-[1400px] gap-4 px-4 pb-14 sm:px-6 lg:grid-cols-12 lg:px-8">
        @if ($board)
            @include('livewire.race.partials.monitor-timing', ['board' => $board, 'race' => $race])
        @endif

        {{-- ยอดสะสม --}}
        <section class="monitor-panel flex flex-col lg:col-span-8" aria-labelledby="m-chart">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="m-chart" class="monitor-h2">ยอดชำระสะสม</h2>
                @if ($chart['last'])
                    <p class="text-[14px] text-[var(--m-muted)]">วันนี้ <span class="font-semibold text-white">+{{ $chart['last']['added'] }}</span></p>
                @endif
            </div>

            <div wire:key="chart-{{ md5(json_encode($chart['points'])) }}" class="relative mt-6 flex flex-1 flex-col pb-8 pl-10"
                 x-data="{
                    i: null,
                    pts: @js($chart['points']),
                    move(e) {
                        if (! this.pts.length) return;
                        const r = this.$refs.plot.getBoundingClientRect();
                        const f = (e.clientX - r.left) / r.width * 1000;
                        let best = 0;
                        this.pts.forEach((p, k) => { if (Math.abs(p.x - f) < Math.abs(this.pts[best].x - f)) best = k; });
                        this.i = best;
                    },
                    step(d) { if (this.pts.length) this.i = Math.min(this.pts.length - 1, Math.max(0, (this.i ?? this.pts.length - 1) + d)); },
                 }">
                <div x-ref="plot" class="monitor-plot" tabindex="0"
                     aria-label="กราฟยอดชำระสะสมรายวัน ใช้ลูกศรซ้ายขวาเพื่อดูแต่ละวัน"
                     @pointermove="move($event)" @pointerleave="i = null"
                     @focus="i = pts.length ? pts.length - 1 : null" @blur="i = null"
                     @keydown.arrow-left.prevent="step(-1)" @keydown.arrow-right.prevent="step(1)">
                    @foreach ($chart['y_ticks'] as $t)
                        <span class="monitor-gridline" style="top: {{ $t['top'] }}%"></span>
                        <span class="monitor-ytick" style="top: {{ $t['top'] }}%">{{ number_format($t['value']) }}</span>
                    @endforeach

                    @if ($chart['close'])
                        <span class="monitor-marker" style="left: {{ $chart['close']['left'] }}%"><span>ปิดรับ {{ $chart['close']['label'] }}</span></span>
                    @endif

                    <svg viewBox="0 0 1000 300" preserveAspectRatio="none" class="absolute inset-0 h-full w-full overflow-visible" aria-hidden="true">
                        @if ($chart['area'])
                            <path d="{{ $chart['area'] }}" fill="var(--m-confirmed)" fill-opacity="0.12" />
                            <path d="{{ $chart['line'] }}" fill="none" stroke="var(--m-confirmed)" stroke-width="2" vector-effect="non-scaling-stroke" stroke-linejoin="round" stroke-linecap="round" />
                        @endif
                        @if ($chart['projection'])
                            <line x1="{{ $chart['projection']['x1'] }}" y1="{{ $chart['projection']['y1'] }}" x2="{{ $chart['projection']['x2'] }}" y2="{{ $chart['projection']['y2'] }}"
                                  stroke="var(--m-muted)" stroke-width="1.5" stroke-dasharray="5 5" vector-effect="non-scaling-stroke" />
                        @endif
                    </svg>

                    @if ($chart['capacity'])
                        <span class="monitor-cap" style="top: {{ $chart['capacity']['top'] }}%"><span>เต็ม {{ number_format($chart['capacity']['value']) }} ที่</span></span>
                    @endif

                    @if ($chart['projection'])
                        <span class="monitor-dot is-ghost" style="left: {{ $chart['projection']['left'] }}%; top: {{ $chart['projection']['top'] }}%"></span>
                        <span class="monitor-dot-label is-end" style="left: {{ $chart['projection']['left'] }}%; top: {{ $chart['projection']['top'] }}%">{{ $chart['projection']['label'] }}</span>
                    @endif

                    @if ($chart['last'])
                        <span class="monitor-dot" style="left: {{ $chart['last']['x'] / 10 }}%; top: {{ $chart['last']['y'] / 3 }}%"></span>
                        <span class="monitor-dot-label" style="left: {{ $chart['last']['x'] / 10 }}%; top: {{ $chart['last']['y'] / 3 }}%" x-show="i === null">{{ number_format($chart['last']['total']) }}</span>
                    @endif

                    <template x-if="i !== null && pts[i]">
                        <div>
                            <span class="monitor-crosshair" :style="`left: ${pts[i].x / 10}%`"></span>
                            <span class="monitor-dot" :style="`left: ${pts[i].x / 10}%; top: ${pts[i].y / 3}%`"></span>
                            <div class="monitor-tip" :class="pts[i].x > 650 && 'is-left'" :style="`left: ${pts[i].x / 10}%; top: ${pts[i].y / 3}%`">
                                <strong x-text="pts[i].total.toLocaleString()"></strong>
                                <span>ที่ชำระสะสม</span>
                                <span class="monitor-tip-sub" x-text="`${pts[i].date} · +${pts[i].added} วันนั้น`"></span>
                            </div>
                        </div>
                    </template>
                </div>

                <div class="absolute inset-x-0 bottom-0 ml-10 h-6">
                    @foreach ($chart['x_ticks'] as $k => $t)
                        <span @class(['monitor-xtick', 'is-first' => $loop->first, 'is-last' => $loop->last && $t['left'] > 92]) style="left: {{ $t['left'] }}%">{{ $t['label'] }}</span>
                    @endforeach
                </div>
            </div>

            <details wire:ignore.self class="monitor-details mt-3">
                <summary>ดูเป็นตาราง</summary>
                <div class="mt-3 max-h-64 overflow-y-auto">
                    <table class="monitor-table w-full">
                        <thead><tr><th class="text-start">วันที่</th><th class="text-end">ชำระวันนั้น</th><th class="text-end">สะสม</th></tr></thead>
                        <tbody>
                            @foreach (array_reverse($chart['points']) as $p)
                                <tr><td>{{ $p['date'] }}</td><td class="text-end tabular-nums">{{ $p['added'] }}</td><td class="text-end tabular-nums">{{ number_format($p['total']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        </section>

        {{-- เงิน --}}
        <section class="monitor-panel lg:col-span-4" aria-labelledby="m-money">
            <h2 id="m-money" class="monitor-h2">เงินเข้า</h2>
            <p class="mt-4 font-display text-[40px] font-bold leading-none text-white">{{ $baht($money['collected']) }}</p>
            <p class="mt-2 text-[14px] text-[var(--m-muted)]">ชำระสำเร็จ หักยอดที่คืนแล้ว</p>

            @if ($money['review_count'])
                <p class="monitor-flag mt-4">
                    @svg('lucide-circle-alert', 'mt-0.5 h-4 w-4 shrink-0')
                    <span>ในยอดนี้มี {{ $baht($money['review']) }} ที่ต้องตรวจ ({{ $money['review_count'] }} รายการ)</span>
                </p>
            @endif

            <dl class="mt-5 grid grid-cols-3 gap-3 border-y border-[var(--m-line)] py-4">
                <div>
                    <dt class="text-[13px] text-[var(--m-muted)]">รอชำระ</dt>
                    <dd class="mt-1 font-semibold text-white">{{ $baht($money['awaiting']) }}</dd>
                    <dd class="text-[12.5px] text-[var(--m-muted)]">{{ $money['awaiting_count'] }} ใบ</dd>
                </div>
                <div>
                    <dt class="text-[13px] text-[var(--m-muted)]">ส่วนลดที่ให้</dt>
                    <dd class="mt-1 font-semibold text-white">{{ $baht($money['discounts']) }}</dd>
                </div>
                <div>
                    <dt class="text-[13px] text-[var(--m-muted)]">เฉลี่ยต่อใบ</dt>
                    <dd class="mt-1 font-semibold text-white">{{ $money['average'] === null ? '–' : $baht($money['average']) }}</dd>
                    @if ($money['free'])<dd class="text-[12.5px] text-[var(--m-muted)]">ไม่รวมใบฟรี {{ $money['free'] }}</dd>@endif
                </div>
            </dl>

            <h3 class="mt-5 text-[14px] font-semibold text-[var(--m-muted)]">ช่องทางชำระ</h3>
            @if ($money['methods'])
                <ul class="mt-3 space-y-3">
                    @foreach ($money['methods'] as $row)
                        <li>
                            <div class="flex items-baseline justify-between gap-3 text-[14px]">
                                <span class="truncate">{{ $row['label'] }} <span class="text-[var(--m-muted)]">· {{ $row['count'] }}</span></span>
                                <span class="tabular-nums font-semibold text-white">{{ $baht($row['amount']) }}</span>
                            </div>
                            <span class="monitor-meter mt-1.5"><span class="is-neutral" style="width: {{ max(2, $row['amount'] / $methodScale * 100) }}%"></span></span>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="mt-2 text-[14px] text-[var(--m-muted)]">ยังไม่มีการชำระ</p>
            @endif
        </section>

        {{-- ประเภท --}}
        <section class="monitor-panel lg:col-span-8" aria-labelledby="m-cats">
            <h2 id="m-cats" class="monitor-h2">แยกตามประเภท</h2>
            <div class="-mx-2 mt-4 overflow-x-auto px-2">
                <table class="monitor-table w-full min-w-[560px]">
                    <thead>
                        <tr>
                            <th class="text-start">ประเภท</th>
                            <th class="w-[34%]"><span class="sr-only">สัดส่วน</span></th>
                            <th class="text-end">ชำระแล้ว</th>
                            <th class="text-end">รอชำระ</th>
                            <th class="text-end">ผู้แข่ง</th>
                            <th class="text-end">ยอดเงิน</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($categories as $row)
                            @php($c = $row['category'])
                            <tr>
                                <td>
                                    <span class="flex items-center gap-2.5">
                                        <span class="grid h-7 w-7 shrink-0 place-items-center rounded-lg bg-white/[0.06] text-[var(--m-muted)]">@svg($genderIcon($c), 'h-[15px] w-[15px]', ['stroke-width' => '2'])</span>
                                        <span class="font-medium text-white">{{ $c->name }}</span>
                                        @unless ($c->is_active)<span class="text-[12px] text-[var(--m-muted)]">ปิดแล้ว</span>@endunless
                                    </span>
                                </td>
                                <td>
                                    <span class="monitor-stack" title="ชำระแล้ว {{ $row['confirmed'] }} · รอชำระ {{ $row['holding'] }}">
                                        @if ($row['confirmed'])<span class="is-confirmed" style="width: {{ $row['confirmed'] / $catScale * 100 }}%"></span>@endif
                                        @if ($row['holding'])<span class="is-holding" style="width: {{ $row['holding'] / $catScale * 100 }}%"></span>@endif
                                    </span>
                                </td>
                                <td class="text-end tabular-nums font-semibold text-white">{{ number_format($row['confirmed']) }}</td>
                                <td class="text-end tabular-nums">{{ number_format($row['holding']) }}</td>
                                <td class="text-end tabular-nums">{{ number_format($row['athletes']) }}</td>
                                <td class="text-end tabular-nums">{{ $row['revenue'] > 0 ? $baht($row['revenue']) : ($row['confirmed'] ? 'ฟรี' : '–') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td class="font-semibold text-white">รวม</td>
                            <td></td>
                            <td class="text-end tabular-nums font-semibold text-white">{{ number_format($categories->sum('confirmed')) }}</td>
                            <td class="text-end tabular-nums">{{ number_format($categories->sum('holding')) }}</td>
                            <td class="text-end tabular-nums">{{ number_format($categories->sum('athletes')) }}</td>
                            <td class="text-end tabular-nums">{{ $baht($categories->sum('revenue')) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-[13px] text-[var(--m-muted)]">
                <span class="flex items-center gap-2"><span class="monitor-swatch is-confirmed"></span>ชำระแล้ว</span>
                <span class="flex items-center gap-2"><span class="monitor-swatch is-holding"></span>รอชำระ</span>
                <span>ยอดเงินคือราคาในใบที่ชำระแล้ว หลังหักส่วนลด</span>
            </p>
        </section>

        {{-- งานค้าง --}}
        <section class="monitor-panel lg:col-span-4" aria-labelledby="m-actions">
            <div class="flex items-baseline justify-between gap-2">
                <h2 id="m-actions" class="monitor-h2">ต้องจัดการ</h2>
                <a href="{{ $entriesUrl }}" target="_blank" rel="noopener" class="text-[13.5px] font-medium text-[var(--m-muted)] underline-offset-4 hover:text-white hover:underline">เปิดใบสมัคร</a>
            </div>
            @if ($actions)
                <ul class="mt-4 space-y-2.5">
                    @foreach ($actions as $a)
                        <li class="monitor-action is-{{ $a['tone'] }}">
                            <span class="monitor-action-icon">@svg($a['icon'], 'h-[18px] w-[18px]', ['stroke-width' => '2'])</span>
                            <span class="min-w-0 flex-1">
                                <span class="block font-semibold leading-snug text-white">{{ $a['title'] }}</span>
                                <span class="mt-0.5 block text-[13px] leading-snug text-[var(--m-muted)]">{{ $a['detail'] }}</span>
                            </span>
                            <span class="font-display text-[24px] font-bold leading-none text-white">{{ number_format($a['count']) }}</span>
                        </li>
                    @endforeach
                </ul>
            @else
                <div class="mt-4 flex items-start gap-3 rounded-2xl bg-white/[0.04] p-4">
                    @svg('lucide-circle-check', 'mt-0.5 h-5 w-5 shrink-0 text-[var(--m-info)]', ['stroke-width' => '2'])
                    <p class="text-[14.5px] leading-snug">ไม่มีงานค้าง<span class="mt-0.5 block text-[13px] text-[var(--m-muted)]">เงินที่ต้องตรวจ ผู้แข่งที่ยังไม่ยืนยัน และ BIB ที่ยังไม่ออก จะขึ้นที่นี่</span></p>
                </div>
            @endif
        </section>

        {{-- ที่ตามรุ่น (จำนวนรับต่อรุ่น) ถ้างานแยกกลุ่มอายุ แสดงกลุ่มอายุต่อท้าย --}}
        <section class="monitor-panel lg:col-span-4" aria-labelledby="m-divisions">
            <div class="flex items-baseline justify-between gap-2">
                <h2 id="m-divisions" class="monitor-h2">ที่ตามรุ่น</h2>
                <p class="text-[13px] text-[var(--m-muted)]">ทีมนับหนึ่ง</p>
            </div>
            <ul class="mt-4 space-y-4">
                @foreach ($m->divisions() as $d)
                    @php($scale = max(1, $d['capacity'] ?? ($d['confirmed'] + $d['holding'])))
                    <li>
                        <p class="flex items-baseline justify-between gap-3 text-[14px]">
                            <span class="text-[var(--m-muted)]">{{ $d['label'] }}</span>
                            <span class="tabular-nums"><span class="font-semibold text-white">{{ $d['confirmed'] }}</span><span class="text-[var(--m-muted)]">{{ $d['capacity'] ? ' / '.number_format($d['capacity']).' '.$d['unit'] : ' '.$d['unit'] }}</span></span>
                        </p>
                        <span class="monitor-meter mt-2" role="img" aria-label="{{ $d['label'] }} ชำระแล้ว {{ $d['confirmed'] }} รอชำระ {{ $d['holding'] }}{{ $d['capacity'] ? ' จาก '.$d['capacity'] : '' }}">
                            <span class="is-confirmed" style="width: {{ $d['confirmed'] / $scale * 100 }}%"></span><span class="is-holding" style="width: {{ $d['holding'] / $scale * 100 }}%"></span>
                        </span>
                        @if ($d['capacity'])
                            <p class="mt-1.5 text-[12.5px] text-[var(--m-muted)]">{{ $d['holding'] ? 'รอชำระ '.$d['holding'].' · ' : '' }}ว่าง {{ max(0, $d['capacity'] - $d['confirmed'] - $d['holding']) }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($athletes['age_groups'])
                <ul class="mt-5 space-y-2 border-t border-[var(--m-line)] pt-4">
                    @foreach ($athletes['age_groups'] as $g)
                        <li class="grid grid-cols-[3.5rem_minmax(0,1fr)_2.5rem] items-center gap-3 text-[14px]">
                            <span class="tabular-nums text-[var(--m-muted)]">{{ $g['label'] }}</span>
                            <span class="monitor-meter"><span class="is-neutral" style="width: {{ $g['count'] ? max(3, $g['count'] / $ageScale * 100) : 0 }}%"></span></span>
                            <span class="text-end tabular-nums font-semibold text-white">{{ $g['count'] }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        {{-- ผู้แข่ง --}}
        <section class="monitor-panel lg:col-span-4" aria-labelledby="m-people">
            <div class="flex items-baseline justify-between gap-2">
                <h2 id="m-people" class="monitor-h2">ผู้แข่ง</h2>
                <p class="text-[14px] text-[var(--m-muted)]"><span class="font-semibold text-white">{{ number_format($athletes['people']) }}</span> คนในใบที่ชำระแล้ว</p>
            </div>

            <div class="mt-5">
                <span class="monitor-split" role="img" aria-label="ชาย {{ $athletes['male'] }} คน หญิง {{ $athletes['female'] }} คน">
                    @if ($athletes['male'])<span class="is-male" style="width: {{ $athletes['male'] / $genderTotal * 100 }}%"></span>@endif
                    @if ($athletes['female'])<span class="is-female" style="width: {{ $athletes['female'] / $genderTotal * 100 }}%"></span>@endif
                </span>
                <div class="mt-3 grid grid-cols-2 gap-3 text-[14px]">
                    <p class="flex items-center gap-2"><span class="monitor-swatch is-male"></span><span class="text-[var(--m-muted)]">ชาย</span><span class="ms-auto tabular-nums font-semibold text-white">{{ $athletes['male'] }}</span></p>
                    <p class="flex items-center gap-2"><span class="monitor-swatch is-female"></span><span class="text-[var(--m-muted)]">หญิง</span><span class="ms-auto tabular-nums font-semibold text-white">{{ $athletes['female'] }}</span></p>
                </div>
            </div>

            @if ($athletes['shirts'])
                <h3 class="mt-6 text-[14px] font-semibold text-[var(--m-muted)]">ไซซ์เสื้อ</h3>
                <div class="mt-2 grid grid-cols-4 gap-2 sm:grid-cols-7 lg:grid-cols-4 xl:grid-cols-7">
                    @foreach ($athletes['shirts'] as $s)
                        <div class="rounded-xl bg-white/[0.04] px-2 py-2 text-center">
                            <span class="block text-[12px] text-[var(--m-muted)]">{{ $s['size'] }}</span>
                            <span class="block tabular-nums font-semibold text-white">{{ $s['count'] }}</span>
                        </div>
                    @endforeach
                </div>
            @endif

            <h3 class="mt-6 text-[14px] font-semibold text-[var(--m-muted)]">วันแข่ง</h3>
            <ul class="mt-3 space-y-3 text-[14px]">
                <li>
                    <div class="flex items-baseline justify-between"><span>เช็กอิน</span><span class="tabular-nums"><span class="font-semibold text-white">{{ $checkIn['checked_in'] }}</span> <span class="text-[var(--m-muted)]">/ {{ $checkIn['confirmed'] }}</span></span></div>
                    <span class="monitor-meter mt-1.5"><span class="is-confirmed" style="width: {{ $checkIn['confirmed'] ? $checkIn['checked_in'] / $checkIn['confirmed'] * 100 : 0 }}%"></span></span>
                </li>
                <li>
                    <div class="flex items-baseline justify-between"><span>ออก BIB</span><span class="tabular-nums"><span class="font-semibold text-white">{{ $checkIn['bibs'] }}</span> <span class="text-[var(--m-muted)]">/ {{ $checkIn['confirmed'] }}</span></span></div>
                    <span class="monitor-meter mt-1.5"><span class="is-neutral" style="width: {{ $checkIn['confirmed'] ? $checkIn['bibs'] / $checkIn['confirmed'] * 100 : 0 }}%"></span></span>
                </li>
            </ul>
        </section>

        {{-- ล่าสุด --}}
        <section class="monitor-panel lg:col-span-4" aria-labelledby="m-recent">
            <h2 id="m-recent" class="monitor-h2">ความเคลื่อนไหวล่าสุด</h2>
            @if ($recent->isNotEmpty())
                <ol class="-mx-2 mt-3">
                    @foreach ($recent as $r)
                        @php($e = $r['entry'])
                        <li>
                            <a href="{{ $entryUrl($e) }}" target="_blank" rel="noopener" class="monitor-feed">
                                <span class="w-11 shrink-0 tabular-nums text-[13px] text-[var(--m-muted)]">{{ $m->when($r['at']) }}</span>
                                <span @class(['monitor-swatch mt-1.5 self-start', 'is-confirmed' => $r['tone'] === 'confirmed', 'is-holding' => $r['tone'] === 'holding', 'is-muted' => $r['tone'] === 'muted'])></span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate font-medium text-white">{{ $e->displayName() }}</span>
                                    <span class="block truncate text-[13px] text-[var(--m-muted)]">{{ $r['what'] }} · {{ $e->category?->name }}</span>
                                </span>
                                <span class="shrink-0 tabular-nums text-[13.5px] {{ $r['tone'] === 'muted' ? 'text-[var(--m-muted)] line-through' : 'text-white' }}">{{ (float) $e->amount > 0 ? $baht($e->amount) : 'ฟรี' }}</span>
                            </a>
                        </li>
                    @endforeach
                </ol>
            @else
                <p class="mt-3 text-[14.5px] text-[var(--m-muted)]">ยังไม่มีใบสมัคร ใบแรกจะขึ้นที่นี่ทันทีที่มีคนสมัคร</p>
            @endif
        </section>
    </div>
</div>
