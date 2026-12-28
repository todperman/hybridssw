{{--
    ผลสดสาธารณะ (ดู App\Support\RaceLiveBoard) พื้นเข้มชุดเดียวกับแดชบอร์ด
    เวลาของคนที่ยังวิ่งอยู่เดินเองทุกวินาทีในเบราว์เซอร์ และตั้งใหม่จากเซิร์ฟเวอร์ทุกครั้งที่รีเฟรช (5 วินาที)
--}}
@php
    $official = $board->isOfficial();
    $counts = $board->counts();
    $started = $board->hasData();
    $lastIndex = max(1, count($board->checkpoints) - 1);
@endphp

<div wire:poll.5s data-race-now="{{ $board->now->getTimestampMs() }}" class="min-h-screen">
    <header class="sticky top-0 z-30 border-b border-[var(--m-line)] bg-[#041c28]/90 backdrop-blur-md">
        <div class="mx-auto flex h-14 max-w-5xl items-center justify-between gap-3 px-4 sm:px-6">
            <a href="{{ $race->url() }}" class="flex min-w-0 items-center gap-3">
                <img src="{{ asset('img/brand-light.png') }}" alt="Hybrid SSW" class="h-7 w-auto shrink-0">
                <span class="hidden h-5 w-px bg-white/15 sm:block"></span>
                <span class="hidden truncate text-[14px] font-medium text-[var(--m-muted)] sm:inline">{{ $race->title() }}</span>
            </a>
            @if ($official)
                <span class="monitor-state is-closed">ผลทางการ</span>
            @elseif ($started)
                <span class="monitor-live"><span class="monitor-live-dot" aria-hidden="true"></span>ผลสด</span>
            @endif
        </div>
    </header>

    <main class="mx-auto max-w-5xl px-4 pb-16 pt-8 sm:px-6">
        <h1 class="font-display text-[28px] font-bold leading-tight text-white sm:text-[34px]">{{ $official ? 'ผลการแข่งขัน' : 'ผลสด' }}</h1>
        <p class="mt-2 text-[15px] text-[var(--m-muted)]">
            {{ $race->title() }}
            @if ($race->event_starts_at) · {{ \App\Support\ThaiDate::long($race->event_starts_at) }} @endif
        </p>

        @if ($started)
            <dl class="mt-6 grid grid-cols-3 gap-3 sm:max-w-lg">
                <div class="monitor-panel !p-4"><dt class="text-[13px] text-[var(--m-muted)]">กำลังแข่ง</dt><dd class="mt-1 font-display text-[26px] font-bold leading-none text-white">{{ $counts['running'] }}</dd></div>
                <div class="monitor-panel !p-4"><dt class="text-[13px] text-[var(--m-muted)]">เข้าเส้นชัย</dt><dd class="mt-1 font-display text-[26px] font-bold leading-none text-white">{{ $counts['finished'] }}</dd></div>
                <div class="monitor-panel !p-4"><dt class="text-[13px] text-[var(--m-muted)]">ยังไม่ออกตัว</dt><dd class="mt-1 font-display text-[26px] font-bold leading-none text-white">{{ $counts['not_started'] }}</dd></div>
            </dl>
        @else
            <div class="monitor-panel mt-6 flex items-start gap-3">
                @svg('lucide-timer', 'mt-0.5 h-5 w-5 shrink-0 text-[var(--m-info)]', ['stroke-width' => '2'])
                <p class="text-[15px] leading-relaxed">ยังไม่เริ่มแข่ง
                    <span class="block text-[14px] text-[var(--m-muted)]">เวลาของผู้แข่งทุกคนจะขึ้นที่หน้านี้ทันทีที่ผ่านประตูจับเวลา{{ $race->event_starts_at ? ' ปล่อยตัว '.\App\Support\ThaiDate::long($race->event_starts_at).' เวลา '.$race->event_starts_at->format('H:i').' น.' : '' }} ระหว่างนี้ค้นหาชื่อหรือ BIB ของคุณในรายชื่อด้านล่างได้</span>
                </p>
            </div>
        @endif

        @if ($rehearsal)
            <div class="monitor-panel mt-6 flex items-start gap-3 !py-4">
                @svg('lucide-eye-off', 'mt-0.5 h-5 w-5 shrink-0 text-[var(--m-warning)]', ['stroke-width' => '2'])
                <p class="text-[15px]">กำลังซ้อม <span class="block text-[14px] text-[var(--m-muted)]">เวลาในหน้านี้มาจากการทดสอบตั้งแต่ {{ $race->timing_from_at->format('d/m H:i') }} น. เห็นเฉพาะบัญชีทีมงาน ผู้ชมทั่วไปยังไม่เห็น</span></p>
            </div>
        @endif

        <div class="mt-8 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
            <div class="scroll-quiet -mx-4 flex gap-2 overflow-x-auto px-4 pb-1 lg:mx-0 lg:flex-wrap lg:px-0" role="tablist" aria-label="ประเภท">
                <button type="button" wire:click="chooseCategory(null)" role="tab" aria-selected="{{ $category === null ? 'true' : 'false' }}" @class(['live-tab', 'is-active' => $category === null])>ทุกประเภท</button>
                @foreach ($categories as $c)
                    <button type="button" wire:click="chooseCategory({{ $c->id }})" wire:key="tab-{{ $c->id }}" role="tab" aria-selected="{{ $category === $c->id ? 'true' : 'false' }}" @class(['live-tab', 'is-active' => $category === $c->id])>{{ $c->name }}</button>
                @endforeach
            </div>
            <label class="relative block lg:w-64">
                <span class="sr-only">ค้นหาชื่อหรือ BIB</span>
                @svg('lucide-search', 'pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--m-muted)]')
                <input type="search" wire:model.live.debounce.400ms="search" placeholder="ค้นหาชื่อหรือ BIB" class="live-search">
            </label>
        </div>

        @if ($counts['running'] && $search === '')
            <section class="monitor-panel mt-5" aria-labelledby="live-course">
                <h2 id="live-course" class="text-[15px] font-semibold text-white">อยู่ตรงไหนของสนาม</h2>
                @include('livewire.race.partials.course-map', ['legs' => $board->legs($category)])
            </section>
        @endif

        <ol class="mt-5 space-y-2">
            @php
                $previousCategory = null;
            @endphp
            @forelse ($rows as $r)
                @php
                    $e = $r['entry'];
                    $isOpen = $open === $e->id;
                    $pct = max(0, $r['progress']) / $lastIndex * 100;
                    // หน้า "ทุกประเภท": อันดับนับในแต่ละประเภท ขึ้นหัวประเภทคั่นทุกครั้งที่เปลี่ยน
                    $newCategory = $category === null && $e->race_category_id !== $previousCategory;
                    $previousCategory = $e->race_category_id;
                @endphp
                @if ($newCategory)
                    <li wire:key="head-{{ $e->race_category_id }}" class="flex items-baseline justify-between gap-3 px-1 pb-1 pt-5 first:pt-1">
                        <h2 class="font-display text-[18px] font-bold text-white">{{ $e->category?->name }}</h2>
                        <span class="text-[13px] text-[var(--m-muted)]">{{ $rows->where('entry.race_category_id', $e->race_category_id)->count() }} {{ $e->category?->isTeam() ? 'ทีม' : 'คน' }}</span>
                    </li>
                @endif
                <li wire:key="row-{{ $e->id }}" @class(['live-row', 'is-open' => $isOpen])>
                    <button type="button" wire:click="toggle({{ $e->id }})" class="live-row-head" aria-expanded="{{ $isOpen ? 'true' : 'false' }}">
                        <span class="live-rank">{{ $r['rank'] ?? '–' }}</span>
                        <span class="min-w-0 flex-1 text-start">
                            <span class="flex items-baseline gap-2">
                                <span class="truncate font-semibold text-white">{{ $e->team_name ?: $e->athleteNames() }}</span>
                                @if ($r['bib'])<span class="shrink-0 text-[12.5px] tabular-nums text-[var(--m-muted)]">BIB {{ $e->bibLabel() }}</span>@endif
                            </span>
                            <span class="mt-0.5 block truncate text-[13px] text-[var(--m-muted)]">
                                @if ($e->team_name){{ $e->athleteNames() }} · @endif{{ $e->category?->name }}@if ($e->age_group) · {{ $e->age_group }}@endif
                            </span>
                            @if (in_array($r['status'], ['running', 'finished'], true))
                                <span class="mt-2 flex items-center gap-2.5">
                                    <span class="monitor-meter max-w-[220px] !h-[5px]"><span class="{{ $r['status'] === 'finished' ? 'is-confirmed' : 'is-neutral' }}" style="width: {{ $pct }}%"></span></span>
                                    <span class="shrink-0 text-[12.5px] text-[var(--m-muted)]">{{ $board->progressLabel($r) }}</span>
                                </span>
                            @endif
                        </span>
                        <span class="shrink-0 text-end">
                            @switch($r['status'])
                                @case('finished')
                                    <span class="block font-display text-[19px] font-bold tabular-nums leading-tight text-white">{{ \App\Support\RaceCourse::clock($r['total_ms']) }}</span>
                                    <span class="block text-[12.5px] tabular-nums text-[var(--m-muted)]">{{ $r['gap_ms'] ? '+'.\App\Support\RaceCourse::clock($r['gap_ms']) : ($r['rank'] === 1 ? 'อันดับ 1' : '') }}</span>
                                    @break
                                @case('running')
                                    {{-- ผ่านจุดในสนามแต่เครื่องอ่านไม่เห็นตอนออกตัว ยังไม่มีเวลาให้เดิน --}}
                                    @if ($r['start_at'])
                                        <span wire:key="t-{{ $r['entry']->id }}-{{ $r['start_at']->getTimestampMs() }}" wire:ignore data-race-start="{{ $r['start_at']->getTimestampMs() }}" class="block font-display text-[19px] font-bold tabular-nums leading-tight text-white">{{ \App\Support\RaceCourse::clock($r['elapsed_ms']) }}</span>
                                    @endif
                                    <span class="block text-[12.5px] text-[var(--m-muted)]">กำลังแข่ง</span>
                                    @break
                                @default
                                    <span class="block text-[13.5px] text-[var(--m-muted)]">{{ \App\Support\RaceLiveBoard::STATUS_LABELS[$r['status']] ?? $r['status'] }}</span>
                            @endswitch
                        </span>
                    </button>
                    @if ($isOpen)
                        <div class="live-splits">
                            @if ($r['splits'])
                                <dl class="grid grid-cols-2 gap-x-6 gap-y-1.5 sm:grid-cols-3">
                                    @foreach ($board->segmentsFor($r) as $seg)
                                        <div class="flex items-baseline justify-between gap-3 border-b border-[var(--m-line)] py-1.5 text-[14px]">
                                            <dt @class(['text-[var(--m-muted)]', 'font-medium !text-white' => $seg['kind'] === 'station'])>{{ $seg['label'] }}</dt>
                                            <dd class="tabular-nums text-white">{{ \App\Support\RaceCourse::clock($seg['ms']) }}</dd>
                                        </div>
                                    @endforeach
                                </dl>
                                @if ($r['penalty_ms'])<p class="mt-3 text-[13px] text-[var(--m-warning)]">รวมเวลาปรับโทษ {{ \App\Support\RaceCourse::clock($r['penalty_ms']) }}</p>@endif
                                @if ($r['rank_age_group'] || ($r['official'] && $e->age_group))
                                    <p class="mt-2 text-[13px] text-[var(--m-muted)]">กลุ่มอายุ {{ $e->age_group }}{{ $r['rank_age_group'] ? ' · อันดับ '.$r['rank_age_group'] : '' }}</p>
                                @endif
                            @else
                                <p class="text-[14px] text-[var(--m-muted)]">ยังไม่มีเวลาช่วงไหน เวลาจะขึ้นเมื่อผ่านประตูแรก</p>
                            @endif
                        </div>
                    @endif
                </li>
            @empty
                <li class="monitor-panel text-center text-[15px] text-[var(--m-muted)]">
                    {{ $search !== '' ? 'ไม่พบ "'.$search.'" ลองค้นด้วยเลข BIB หรือชื่อเล่น' : 'ยังไม่มีผู้แข่งในประเภทนี้' }}
                </li>
            @endforelse
        </ol>

        <p class="mt-6 text-[13px] text-[var(--m-muted)]">
            {{ $official ? 'ผลทางการจากระบบจับเวลา' : 'ผลสดจากประตูจับเวลา อาจเปลี่ยนได้จนกว่าจะประกาศผลทางการ' }} · อัปเดต {{ $board->now->format('H:i:s') }} น. · แตะที่ชื่อเพื่อดูเวลาแต่ละช่วง
        </p>
    </main>
</div>
