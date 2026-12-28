{{--
    ส่วนระบบจับเวลาของแดชบอร์ด (วันแข่ง)
    เรียงตามคำถามที่ห้องควบคุมถามก่อน: ข้อมูลยังเข้าไหม → มีอะไรต้องแก้ → คนอยู่ตรงไหน → เครื่องอ่านตัวไหนดับ
    สถานะใช้ไอคอนกับข้อความเสมอ ไม่ใช้สีอย่างเดียว
--}}
@php
    $timing = $board->timing();
    $counts = $board->counts();
    $cards = $board->cards();
    $points = $board->readerPoints();
    $stalled = $board->stalledPairs();
    $split = $board->splitPairs();
    $stock = \App\Support\RaceCardStock::build($race, $board);
    $handovers = $board->handovers();
    $nextWindow = $stock->next();
    $deskUrl = fn ($e) => route('race.cards', ['slug' => $race->slug, 'entry' => $e->reference]);
    $readers = $points->flatMap(fn ($p) => $p['readers']);
    $onlineReaders = $readers->filter->isOnline()->count();
    $status = $timing['status'] ?? [];
    $raceAdmin = \App\Filament\Resources\Races\RaceResource::getUrl('edit', ['record' => $race], panel: 'admin');
    $server = match (true) {
        ! $timing['token'] => ['tone' => 'is-warning', 'icon' => 'lucide-key-round', 'title' => 'ยังไม่มีโทเคน', 'text' => 'สร้างได้ในหลังบ้าน หน้างานแข่ง แท็บระบบจับเวลา'],
        $timing['online'] => ['tone' => 'is-info', 'icon' => 'lucide-radio-tower', 'title' => 'เชื่อมต่ออยู่', 'text' => 'ส่งสถานะล่าสุด '.$timing['beat_at']->diffForHumans()],
        $timing['beat_at'] !== null => ['tone' => 'is-critical', 'icon' => 'lucide-unplug', 'title' => 'ขาดการติดต่อ', 'text' => 'ส่งสถานะล่าสุด '.$timing['beat_at']->diffForHumans().' ตรวจอินเทอร์เน็ตของ router และ Race server'],
        default => ['tone' => 'is-warning', 'icon' => 'lucide-hourglass', 'title' => 'ยังไม่เคยเชื่อมต่อ', 'text' => 'Race server ยังไม่ส่งสถานะ (heartbeat) เข้ามา'],
    };
    $list = fn ($items) => collect($items)->take(12)->implode(', ').(count($items) > 12 ? ' …' : '');
    $issues = array_filter([
        $handovers->isNotEmpty() ? ['icon' => 'lucide-id-card', 'title' => 'การ์ดที่ใช้ต่อแต่ลงทะเบียนไม่ทัน '.$handovers->count().' ใบ', 'text' => 'เจ้าของเดิมเข้าเส้นชัยหรือคืนแล้ว แต่การ์ดยังวิ่งอยู่ในสนาม ลงทะเบียนให้คนใหม่ แล้วเลือกเวลาออกตัวในใบสมัครนั้น',
            'links' => $handovers->take(12)->map(fn ($h) => $h['next']
                ? ['การ์ด '.$h['minor'].' BIB '.($h['next']->bibLabel() ?? '–').' เลือกเวลาออกตัว', $deskUrl($h['next'])]
                : ['การ์ด '.$h['minor'].' ยังไม่มีเจ้าของใหม่ เห็นล่าสุด '.$h['at']->format('H:i').' น.', route('race.cards', $race->slug)])->all()] : null,
        $nextWindow && $nextWindow['short'] && $cards['given'] ? ['icon' => 'lucide-layers', 'title' => 'การ์ดไม่พอสำหรับ'.$nextWindow['title'].' ขาด '.$nextWindow['short'].' ใบ', 'text' => 'ต้องแจกอีก '.$nextWindow['waiting'].' ใบ พร้อมแจก '.$stock->count('ready').' ใบ เข้าเส้นชัยแล้วรอคืน '.$stock->count('collect').' ใบ', 'url' => route('race.cards', ['slug' => $race->slug, 'mode' => 'stock']), 'link' => 'ดูการ์ดทั้งหมด'] : null,
        $stalled->isNotEmpty() ? ['icon' => 'lucide-user-round-search', 'title' => 'ทีมคู่เข้าเส้นชัยคนเดียว '.$stalled->count().' ทีม', 'text' => 'เวลาทีมหยุดเมื่อคนที่สองเข้า ถ้าเข้าแล้วแต่การ์ดอ่านไม่ติด เปิดทีมนั้นแล้วใส่เวลาเอง',
            'links' => $stalled->take(12)->map(fn ($r) => ['BIB '.($r['entry']->bibLabel() ?? '–').' รอ '.(int) $r['partner']['at']->diffInMinutes($board->now).' นาที', $deskUrl($r['entry'])])->all()] : null,
        $board->stuckAtTheEnd()->isNotEmpty() ? ['icon' => 'lucide-flag', 'title' => 'น่าจะเข้าเส้นชัยแล้วแต่นับรอบไม่ครบ '.$board->stuckAtTheEnd()->count().' ใบ', 'text' => 'อยู่ช่วงสุดท้ายและไม่เห็นการ์ดเกิน '.intdiv($board::FINAL_WAIT_SECONDS, 60).' นาที ถ้าเข้าเส้นชัยแล้ว เปิดใบนั้นแล้วใส่เวลาเอง',
            'links' => $board->stuckAtTheEnd()->take(12)->map(fn ($r) => ['BIB '.($r['entry']->bibLabel() ?? '–').' '.$board->progressLabel($r).' '.$r['last_at']->format('H:i:s'), $deskUrl($r['entry'])])->all()] : null,
        $split->isNotEmpty() ? ['icon' => 'lucide-users-round', 'title' => 'ทีมคู่ที่เห็นการ์ดไม่ครบสองใบ '.$split->count().' ทีม', 'text' => 'ยังไม่นับว่าผ่านจุดจนกว่าจะเห็นทั้งคู่ห่างกันไม่เกิน '.$race->pair_gap_seconds.' วินาที ตรวจว่าคู่ตามมาหรือการ์ดใบไหนอ่านไม่ติด พอทั้งคู่ผ่านจุดถัดไป เวลาที่ขาดจะเติมให้เอง',
            'links' => $split->take(12)->map(fn ($r) => ['BIB '.($r['entry']->bibLabel() ?? '–').' '.$board->progressLabel($r).' '.(int) $r['waiting']['at']->diffInMinutes($board->now).' นาที', $deskUrl($r['entry'])])->all()] : null,
        $board->shortRuns()->isNotEmpty() ? ['icon' => 'lucide-rotate-cw', 'title' => 'นับรอบวิ่งได้ไม่ครบ '.$board->shortRuns()->count().' ใบ', 'text' => 'เข้าสถานีทั้งที่นับรอบได้ไม่ถึง '.$race->runLaps().' รอบ อาจวิ่งไม่ครบหรือการ์ดอ่านพลาด ให้กรรมการตรวจ เวลายังนับต่อตามปกติ',
            'links' => $board->shortRuns()->take(12)->map(fn ($s) => ['BIB '.($s['row']['entry']->bibLabel() ?? '–').' '.$s['label'], $deskUrl($s['row']['entry'])])->all()] : null,
        $cards['same_number']->isNotEmpty() ? ['icon' => 'lucide-copy', 'title' => 'ทีมคู่ที่การ์ดสองใบเลขเดียวกัน '.$cards['same_number']->count().' ทีม', 'text' => 'ระบบแยกไม่ออกว่าใครเข้าเส้นชัย จะหยุดเวลาที่คนแรก เปลี่ยนเป็นคนละเลขก่อนออกตัว',
            'links' => $cards['same_number']->take(12)->map(fn ($e) => ['BIB '.($e->bibLabel() ?? '–'), $deskUrl($e)])->all()] : null,
        $timing['unknown_minors'] ? ['icon' => 'lucide-id-card', 'title' => 'การ์ดที่ไม่อยู่ในทะเบียน '.count($timing['unknown_minors']).' ใบ', 'text' => 'Minor '.$list($timing['unknown_minors']).' ถูกอ่านแล้วแต่ยังไม่รู้ว่าเป็นของใคร ลงทะเบียนแล้วเวลาที่ผ่านมาจะขึ้นให้เอง', 'url' => route('race.cards', $race->slug), 'link' => 'ลงทะเบียนการ์ด'] : null,
        $timing['unmapped_readers'] ? ['icon' => 'lucide-map-pin-off', 'title' => 'เครื่องอ่านที่ยังไม่จับคู่จุด '.count($timing['unmapped_readers']).' ตัว', 'text' => 'Reader '.$list($timing['unmapped_readers']).' อ่านการ์ดได้แล้ว แต่ยังไม่ได้บอกว่าอยู่สถานีไหน เวลาจึงยังไม่นับ', 'url' => $raceAdmin, 'link' => 'เลือกจุดในแท็บเครื่องอ่านและสถานี'] : null,
        $timing['unmatched'] ? ['icon' => 'lucide-circle-help', 'title' => 'BIB ไม่ตรงใบสมัคร '.count($timing['unmatched']).' เลข', 'text' => $list($timing['unmatched']).' ตรวจการ์ดที่แจก หรือออก BIB ให้ใบสมัครที่ยังไม่มี', 'url' => route('race.cards', $race->slug), 'link' => 'ดูการ์ดและ BIB'] : null,
        $cards['given'] && $cards['missing_checked_in'] ? ['icon' => 'lucide-user-round-x', 'title' => 'เช็กอินแล้วแต่การ์ดยังไม่ครบ '.$cards['missing_checked_in'].' ใบสมัคร', 'text' => 'ถ้าออกตัวโดยไม่มีการ์ด จะไม่มีเวลา', 'url' => route('race.cards', $race->slug), 'link' => 'ลงทะเบียนการ์ด'] : null,
    ]);
@endphp

<section class="monitor-panel lg:col-span-12" aria-labelledby="m-timing">
    <div class="flex flex-wrap items-baseline justify-between gap-3">
        <h2 id="m-timing" class="monitor-h2">ระบบจับเวลา</h2>
        <div class="flex items-center gap-1">
            <a href="{{ route('race.live', $race->slug) }}" target="_blank" rel="noopener" class="monitor-link">@svg('lucide-list-ordered', 'h-4 w-4') ผลสด</a>
            <a href="{{ route('race.live', ['slug' => $race->slug, 'screen' => 1]) }}" target="_blank" rel="noopener" class="monitor-link">@svg('lucide-monitor', 'h-4 w-4') จอในสนาม</a>
        </div>
    </div>

    @if ($race->isRehearsing())
        <p class="mt-2 text-[14px] text-[var(--m-warning)]">กำลังซ้อม นับเวลาตั้งแต่ {{ $race->timing_from_at->format('d/m H:i') }} น. ผู้ชมทั่วไปยังไม่เห็น และเวลาซ้อมจะไม่ปนกับวันแข่ง</p>
    @endif

    <div class="mt-4 grid gap-x-6 gap-y-5 md:grid-cols-2 xl:grid-cols-[1.35fr_1fr_1fr_1fr]">
        <div class="monitor-action {{ $server['tone'] }}">
            <span class="monitor-action-icon">@svg($server['icon'], 'h-[18px] w-[18px]', ['stroke-width' => '2'])</span>
            <div class="min-w-0">
                <p class="font-semibold text-white">Race server {{ $server['title'] }}</p>
                <p class="mt-0.5 text-[13px] text-[var(--m-muted)]">{{ $server['text'] }}</p>
                @if (isset($status['readers_online']) || isset($status['queue_size']))
                    <p class="mt-1 text-[13px] tabular-nums text-[var(--m-muted)]">
                        @isset($status['readers_online'])เครื่องอ่าน {{ $status['readers_online'] }}{{ isset($status['readers_total']) ? '/'.$status['readers_total'] : '' }}@endisset
                        @isset($status['queue_size']) · คิวค้างส่ง {{ number_format($status['queue_size']) }}@endisset
                    </p>
                @endif
            </div>
        </div>

        <div>
            <p class="text-[13px] text-[var(--m-muted)]">อ่านการ์ดแล้ว (ครั้ง)</p>
            <p class="mt-1 font-display text-[28px] font-bold leading-none tabular-nums text-white">{{ number_format($timing['passings']) }}</p>
            <p class="mt-1.5 text-[13px] text-[var(--m-muted)]">
                @if ($timing['last_passing_at'])
                    ล่าสุด {{ $timing['last_passing_at']->format('H:i:s') }} น.{{ $timing['lag_seconds'] !== null ? ' ถึงเว็บช้า '.number_format($timing['lag_seconds']).' วินาที' : '' }}
                @else
                    ยังไม่มีการ์ดผ่านเครื่องอ่าน
                @endif
            </p>
        </div>

        <div>
            <p class="text-[13px] text-[var(--m-muted)]">ได้การ์ดแล้ว</p>
            <p class="mt-1 font-display text-[28px] font-bold leading-none tabular-nums text-white">{{ number_format($cards['given']) }}<span class="text-[16px] font-medium text-[var(--m-muted)]"> / {{ number_format($cards['athletes']) }} คน</span></p>
            <p class="mt-1.5 text-[13px] tabular-nums text-[var(--m-muted)]">พร้อมแจก {{ number_format($stock->count('ready')) }} ใบ · รอคืน {{ number_format($stock->count('collect')) }} ใบ</p>
            <p class="text-[13px] text-[var(--m-muted)]">{{ $timing['registry_at'] ? 'Race server ดึงทะเบียนล่าสุด '.$timing['registry_at']->format('H:i:s').' น.' : 'Race server ยังไม่เคยดึงทะเบียน' }}</p>
        </div>

        <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-[14px]">
            <div><dt class="text-[13px] text-[var(--m-muted)]">กำลังแข่ง</dt><dd class="font-display text-[22px] font-bold tabular-nums text-white">{{ $counts['running'] }}</dd></div>
            <div><dt class="text-[13px] text-[var(--m-muted)]">เข้าเส้นชัย</dt><dd class="font-display text-[22px] font-bold tabular-nums text-white">{{ $counts['finished'] }}</dd></div>
            <div><dt class="text-[13px] text-[var(--m-muted)]">ยังไม่ออกตัว</dt><dd class="tabular-nums font-semibold text-white">{{ $counts['not_started'] }}</dd></div>
            <div><dt class="text-[13px] text-[var(--m-muted)]">DNF · DSQ · DNS</dt><dd class="tabular-nums font-semibold text-white">{{ $counts['out'] }}</dd></div>
        </dl>
    </div>

    @if ($issues)
        <ul class="mt-5 grid gap-3 lg:grid-cols-2">
            @foreach ($issues as $issue)
                <li class="monitor-action is-warning !items-start">
                    <span class="monitor-action-icon">@svg($issue['icon'], 'h-[18px] w-[18px]', ['stroke-width' => '2'])</span>
                    <div class="min-w-0">
                        <p class="font-semibold text-white">{{ $issue['title'] }}</p>
                        <p class="mt-0.5 break-words text-[13px] tabular-nums text-[var(--m-muted)]">{{ $issue['text'] }}</p>
                        <p class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-[13px] font-medium">
                            @foreach ($issue['links'] ?? [[$issue['link'], $issue['url']]] as [$label, $url])
                                <a href="{{ $url }}" class="text-[var(--m-info)] hover:underline">{{ $label }}</a>
                            @endforeach
                        </p>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($counts['running'] || $counts['finished'])
        <div class="mt-6 border-t border-[var(--m-line)] pt-5">
            <h3 class="text-[15px] font-semibold text-white">อยู่ตรงไหนของสนาม</h3>
            @include('livewire.race.partials.course-map', ['legs' => $board->legs()])
        </div>
    @endif

    @if ($readers->isNotEmpty())
        <div class="mt-6 border-t border-[var(--m-line)] pt-5">
            <h3 class="text-[15px] font-semibold text-white">เครื่องอ่าน <span class="font-normal text-[var(--m-muted)]">ออนไลน์ {{ $onlineReaders }} จาก {{ $readers->count() }} ตัว</span></h3>
            <ul class="mt-3 grid gap-x-8 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ($points as $point)
                    <li class="flex items-start justify-between gap-4 border-b border-[var(--m-line)] py-2.5 text-[14px]">
                        <span @class(['min-w-0 pt-0.5', 'text-[var(--m-warning)]' => $point['code'] === null])>{{ $point['label'] }}</span>
                        <span class="flex shrink-0 flex-wrap justify-end gap-1.5">
                            @foreach ($point['readers'] as $r)
                                @php($on = $r->isOnline())
                                <span @class(['reader-pill', 'is-off' => ! $on]) title="{{ $r->last_hit_at ? 'อ่านการ์ดล่าสุด '.$r->last_hit_at->format('H:i:s').' น.' : 'ยังไม่เคยอ่านการ์ด' }}">
                                    @svg($on ? 'lucide-wifi' : 'lucide-wifi-off', 'h-3.5 w-3.5', ['stroke-width' => '2.2']){{ $r->code }}<span class="sr-only">{{ $on ? 'ออนไลน์' : 'ขาดการติดต่อ' }}</span>
                                </span>
                            @endforeach
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</section>
