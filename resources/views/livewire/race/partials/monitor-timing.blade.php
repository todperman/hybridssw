{{--
    ส่วนระบบจับเวลาของแดชบอร์ด (วันแข่ง): Race server ยังส่งข้อมูลอยู่ไหม เวลาผ่านประตูเข้ามาถึงไหน และใครอยู่ตรงไหนของสนาม
    สถานะใช้ไอคอนกับข้อความเสมอ ไม่ใช้สีอย่างเดียว
--}}
@php
    $timing = $board->timing();
    $counts = $board->counts();
    $onCourse = collect($board->onCourse())->filter(fn ($s) => $s['count'] > 0);
    $status = $timing['status'] ?? [];
    $server = match (true) {
        ! $timing['token'] => ['tone' => 'is-warning', 'icon' => 'lucide-key-round', 'title' => 'ยังไม่มีโทเคน', 'text' => 'สร้างได้ในหลังบ้าน หน้างานแข่ง แท็บระบบจับเวลา'],
        $timing['online'] => ['tone' => 'is-info', 'icon' => 'lucide-radio-tower', 'title' => 'เชื่อมต่ออยู่', 'text' => 'ส่งสถานะล่าสุด '.$timing['beat_at']->diffForHumans()],
        $timing['beat_at'] !== null => ['tone' => 'is-critical', 'icon' => 'lucide-unplug', 'title' => 'ขาดการติดต่อ', 'text' => 'ส่งสถานะล่าสุด '.$timing['beat_at']->diffForHumans().' ตรวจเน็ตสำรองของ Race server'],
        default => ['tone' => 'is-warning', 'icon' => 'lucide-hourglass', 'title' => 'ยังไม่เคยเชื่อมต่อ', 'text' => 'Race server ยังไม่ส่งสถานะ (heartbeat) เข้ามา'],
    };
@endphp

<section class="monitor-panel lg:col-span-12" aria-labelledby="m-timing">
    <div class="flex flex-wrap items-baseline justify-between gap-3">
        <h2 id="m-timing" class="monitor-h2">ระบบจับเวลา</h2>
        <div class="flex items-center gap-1">
            <a href="{{ route('race.live', $race->slug) }}" target="_blank" rel="noopener" class="monitor-link">@svg('lucide-list-ordered', 'h-4 w-4') ผลสด</a>
            <a href="{{ route('race.live', ['slug' => $race->slug, 'screen' => 1]) }}" target="_blank" rel="noopener" class="monitor-link">@svg('lucide-monitor', 'h-4 w-4') จอในสนาม</a>
        </div>
    </div>

    <div class="mt-4 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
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
            <p class="text-[13px] text-[var(--m-muted)]">เวลาผ่านประตู</p>
            <p class="mt-1 font-display text-[28px] font-bold leading-none tabular-nums text-white">{{ number_format($timing['passings']) }}</p>
            <p class="mt-1.5 text-[13px] text-[var(--m-muted)]">
                @if ($timing['last_passing_at'])
                    ล่าสุด {{ $timing['last_passing_at']->format('H:i:s') }} น.{{ $timing['lag_seconds'] !== null ? ' · ถึงเว็บช้า '.$timing['lag_seconds'].' วินาที' : '' }}
                @else
                    ยังไม่มีใครผ่านประตู
                @endif
            </p>
        </div>

        <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-[14px]">
            <div><dt class="text-[13px] text-[var(--m-muted)]">กำลังแข่ง</dt><dd class="font-display text-[22px] font-bold tabular-nums text-white">{{ $counts['running'] }}</dd></div>
            <div><dt class="text-[13px] text-[var(--m-muted)]">เข้าเส้นชัย</dt><dd class="font-display text-[22px] font-bold tabular-nums text-white">{{ $counts['finished'] }}</dd></div>
            <div><dt class="text-[13px] text-[var(--m-muted)]">ยังไม่ออกตัว</dt><dd class="tabular-nums font-semibold text-white">{{ $counts['not_started'] }}</dd></div>
            <div><dt class="text-[13px] text-[var(--m-muted)]">DNF · DSQ · DNS</dt><dd class="tabular-nums font-semibold text-white">{{ $counts['out'] }}</dd></div>
        </dl>

        @if ($timing['unmatched'])
            <div class="monitor-action is-warning">
                <span class="monitor-action-icon">@svg('lucide-circle-help', 'h-[18px] w-[18px]', ['stroke-width' => '2'])</span>
                <div class="min-w-0">
                    <p class="font-semibold text-white">BIB ไม่ตรงใบสมัคร {{ count($timing['unmatched']) }} เลข</p>
                    <p class="mt-0.5 break-words text-[13px] tabular-nums text-[var(--m-muted)]">{{ collect($timing['unmatched'])->take(12)->implode(', ') }}{{ count($timing['unmatched']) > 12 ? ' …' : '' }}</p>
                    <p class="mt-0.5 text-[12.5px] text-[var(--m-muted)]">ตรวจการ์ดที่แจก หรือออก BIB ให้ใบสมัครที่ยังไม่มี</p>
                </div>
            </div>
        @else
            <div class="flex items-start gap-2.5 text-[14px]">
                @svg('lucide-circle-check', 'mt-0.5 h-[18px] w-[18px] shrink-0 text-[var(--m-info)]', ['stroke-width' => '2'])
                <p><span class="font-semibold text-white">BIB ตรงกับใบสมัครทุกเลข</span><span class="block text-[13px] text-[var(--m-muted)]">นับจากเวลาผ่านประตูที่ส่งเข้ามา</span></p>
            </div>
        @endif
    </div>

    @if ($onCourse->isNotEmpty())
        <div class="mt-5 border-t border-[var(--m-line)] pt-4">
            <p class="text-[13px] text-[var(--m-muted)]">อยู่ตรงไหนของสนาม (จากประตูล่าสุดที่ผ่าน)</p>
            <ul class="mt-2.5 flex flex-wrap gap-2">
                @foreach ($onCourse as $seg)
                    <li class="inline-flex items-center gap-2 rounded-full border border-[var(--m-line)] px-3 py-1 text-[13.5px]">
                        @svg($seg['kind'] === 'station' ? 'lucide-dumbbell' : 'lucide-footprints', 'h-3.5 w-3.5 text-[var(--m-muted)]')
                        <span class="text-[var(--m-muted)]">{{ $seg['label'] }}</span>
                        <span class="font-semibold tabular-nums text-white">{{ $seg['count'] }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</section>
