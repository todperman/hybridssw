{{--
    จอในสนาม (/race/{slug}/live?screen=1) สำหรับจอใหญ่แนวนอน
    ซ้าย: 10 อันดับของประเภทที่วนอยู่ (เปลี่ยนทุก 15 วินาที) ขวา: ผ่านประตูล่าสุดพร้อมรูปผู้แข่ง
    จอต้องออกอินเทอร์เน็ตได้ ถ้าจอต่อแค่วงแลนของสนาม ให้ใช้หน้าจอของ Race server ซึ่งดึงรูปจาก start-list ไว้ก่อน
--}}
<div wire:poll.3s class="live-screen">
    <header class="flex items-center justify-between gap-6 border-b border-[var(--m-line)] px-[3vw] py-[1.6vh]">
        <div class="flex items-center gap-5">
            <img src="{{ asset('img/brand-light.png') }}" alt="Hybrid SSW" class="h-[4.2vh] w-auto">
            <span class="text-[2.2vh] font-medium text-[var(--m-muted)]">{{ $race->title() }}</span>
        </div>
        <div class="flex items-center gap-6 text-[2.2vh]">
            @if ($board->isOfficial())
                <span class="monitor-state is-closed !text-[1.9vh]">ผลทางการ</span>
            @else
                <span class="monitor-live !text-[2vh]"><span class="monitor-live-dot" aria-hidden="true"></span>ผลสด</span>
            @endif
            <span class="font-display font-bold tabular-nums text-white">{{ $board->now->format('H:i') }}</span>
        </div>
    </header>

    <div class="grid flex-1 grid-cols-[1.45fr_1fr] gap-[2.5vw] px-[3vw] py-[3vh]">
        <section aria-label="อันดับ">
            <h1 class="font-display text-[5vh] font-bold leading-none text-white">{{ $current?->name ?? 'ผลสด' }}</h1>
            <ol class="mt-[3vh] space-y-[1.1vh]">
                @forelse ($rows as $r)
                    @php
                        $e = $r['entry'];
                    @endphp
                    <li wire:key="s-{{ $e->id }}" class="live-screen-row">
                        <span class="live-screen-rank">{{ $r['rank'] ?? '–' }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-[3vh] font-semibold leading-tight text-white">{{ $e->team_name ?: $e->athleteNames() }}</span>
                            <span class="block truncate text-[2vh] text-[var(--m-muted)]">
                                @if ($r['bib'])BIB {{ $r['bib'] }} · @endif{{ $r['status'] === 'finished' ? 'เข้าเส้นชัย' : ($r['status'] === 'running' ? $board->checkpointLabel($r['last_code']) : (\App\Support\RaceLiveBoard::STATUS_LABELS[$r['status']] ?? '')) }}
                            </span>
                        </span>
                        <span class="shrink-0 font-display text-[3.4vh] font-bold tabular-nums text-white">
                            @if ($r['status'] === 'finished')
                                {{ \App\Support\RaceCourse::clock($r['total_ms']) }}
                            @elseif ($r['status'] === 'running')
                                <span x-data="raceElapsed({{ (int) $r['elapsed_ms'] }})" x-text="text">{{ \App\Support\RaceCourse::clock($r['elapsed_ms']) }}</span>
                            @endif
                        </span>
                    </li>
                @empty
                    <li class="text-[2.6vh] text-[var(--m-muted)]">ยังไม่มีผู้แข่งออกตัว</li>
                @endforelse
            </ol>
        </section>

        <section aria-label="ผ่านประตูล่าสุด" class="border-l border-[var(--m-line)] pl-[2.5vw]">
            <h2 class="text-[2.4vh] font-semibold text-[var(--m-muted)]">ผ่านประตูล่าสุด</h2>
            <ol class="mt-[2.4vh] space-y-[1.4vh]">
                @forelse ($latest as $item)
                    @php
                        $e = $item['entry'];
                        $photo = $e?->athletes->sortBy('position')->map->photoUrl()->filter()->first();
                        $name = $e ? ($e->team_name ?: $e->athleteNames()) : 'BIB '.$item['passing']->bib;
                    @endphp
                    <li wire:key="p-{{ $item['passing']->id }}" class="flex items-center gap-[1.2vw]">
                        @if ($photo)
                            <img src="{{ $photo }}" alt="" class="h-[7vh] w-[7vh] shrink-0 rounded-[1.4vh] object-cover">
                        @else
                            <span class="grid h-[7vh] w-[7vh] shrink-0 place-items-center rounded-[1.4vh] bg-white/[0.07] font-display text-[2.6vh] font-bold text-[var(--m-muted)]">{{ $item['passing']->bib }}</span>
                        @endif
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-[2.6vh] font-semibold text-white">{{ $name }}</span>
                            <span class="block truncate text-[2vh] text-[var(--m-muted)]">{{ $item['label'] }}</span>
                        </span>
                        <span class="shrink-0 text-[2vh] tabular-nums text-[var(--m-muted)]">{{ $item['passing']->passed_at->format('H:i:s') }}</span>
                    </li>
                @empty
                    <li class="text-[2.4vh] text-[var(--m-muted)]">รอผู้แข่งผ่านประตูแรก</li>
                @endforelse
            </ol>
        </section>
    </div>
</div>
