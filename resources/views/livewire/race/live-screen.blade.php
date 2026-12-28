{{--
    จอในสนาม (/race/{slug}/live?screen=1) ออกแบบให้อ่านจากไกลบนจอใหญ่แนวนอน และเปิดบนมือถือได้
    ทีละประเภท คนเปิดจอเลือกเอง ไม่วน: แตะแถบบน กดเลข 1–9 หรือลูกศรซ้ายขวา กด F เต็มจอ
    ซ้าย: 3 อันดับแรกรูปใหญ่ · ขวา: อันดับที่เหลือพร้อมแถบสถานี (เลื่อนดูได้) · ล่าง: ผ่านประตูล่าสุดของประเภทนี้
    ยังไม่มีใครออกตัว: แสดงรูปและรายชื่อผู้แข่งของประเภท
    จอต้องออกอินเทอร์เน็ตได้ ถ้าจอต่อแค่วงแลนของสนาม ให้ใช้หน้าจอของ Race server ซึ่งดึงรูปจาก start-list ไว้ก่อน
--}}
@php
    $team = (bool) $current?->isTeam();
    $unit = $team ? 'ทีม' : 'คน';
    $total = array_sum($counts);
@endphp

<div wire:poll.5s data-race-now="{{ $board->now->getTimestampMs() }}" x-data="liveScreen" @keydown.window="key($event)" @mousemove.window.throttle.200ms="wake()" @class(['ls', 'is-team' => $team])>
    <header class="ls-head">
        <a href="{{ $race->url() }}" class="ls-brand">
            <img src="{{ asset('img/brand-light.png') }}" alt="Hybrid SSW">
            <span>{{ $race->title() }}</span>
        </a>

        <div class="ls-tabs scroll-quiet" role="tablist" aria-label="ประเภทการแข่งขัน">
            @foreach ($categories as $c)
                @php
                    $running = $board->counts($c->id)['running'];
                @endphp
                <button type="button" role="tab" wire:key="tab-{{ $c->id }}" wire:click="chooseCategory({{ $c->id }})" data-category
                        aria-selected="{{ $current?->id === $c->id ? 'true' : 'false' }}" class="ls-tab"
                        title="{{ $running ? 'กำลังแข่ง '.$running : $c->name }}">
                    {{ $c->name }}
                    @if ($running)<span class="ls-tab-dot"><span class="sr-only">กำลังแข่ง</span></span>@endif
                </button>
            @endforeach
        </div>

        <div class="ls-state">
            <span class="ls-stale monitor-state is-soon">เน็ตหลุด แสดงผลล่าสุดที่ได้รับ</span>
            @if ($rehearsal)
                <span class="monitor-state is-soon">กำลังซ้อม</span>
            @elseif ($board->isOfficial())
                <span class="monitor-state is-closed">ผลทางการ</span>
            @elseif ($board->hasData())
                <span class="ls-live"><span class="monitor-live-dot" aria-hidden="true"></span>ผลสด</span>
            @endif
            <span class="ls-now">{{ $board->now->format('H:i') }}</span>
            <button type="button" @click="toggleFull()" class="ls-full" title="เต็มจอ (กด F)">
                @svg('lucide-maximize')<span class="sr-only">เต็มจอ</span>
            </button>
        </div>
    </header>

    <div class="ls-title">
        <h1>{{ $current?->name ?? 'ผลสด' }}</h1>
        @if ($window)
            <p class="ls-window">ปล่อยตัว {{ $window['range'] }} น.</p>
        @endif
        <dl class="ls-counts">
            @if ($podium->isEmpty())
                <div><dd>{{ $total }}</dd><dt>{{ $unit }}</dt></div>
            @else
                <div><dd>{{ $counts['running'] }}</dd><dt>กำลังแข่ง</dt></div>
                <div><dd>{{ $counts['finished'] }}</dd><dt>เข้าเส้นชัย</dt></div>
                @if ($counts['not_started'])<div><dd>{{ $counts['not_started'] }}</dd><dt>ยังไม่ออกตัว</dt></div>@endif
                @if ($counts['out'])<div><dd>{{ $counts['out'] }}</dd><dt>ไม่จบ</dt></div>@endif
            @endif
        </dl>
    </div>

    @if ($podium->isNotEmpty())
        <main wire:key="board-{{ $current->id }}" wire:loading.class="is-switching" wire:target="chooseCategory" @class(['ls-body', 'is-podium-only' => $rest->isEmpty()])>
            <ol class="ls-podium" data-count="{{ $podium->count() }}" aria-label="3 อันดับแรก">
                @foreach ($podium as $r)
                    @php
                        $e = $r['entry'];
                    @endphp
                    <li wire:key="p-{{ $e->id }}" data-flip="{{ $e->id }}" @class(['ls-hero', 'is-first' => $loop->first])>
                        @include('livewire.race.partials.screen-media', ['entry' => $e])
                        <span class="ls-hero-rank">{{ $r['rank'] }}</span>
                        <div class="ls-hero-text">
                            <div class="min-w-0 flex-1">
                                <p class="ls-hero-name">{{ $e->screenName() }}</p>
                                <p class="ls-hero-people">@if ($r['bib'])<b>BIB {{ $e->bibLabel() }}</b>@endif {{ $e->screenPeople(full: $loop->first) }}</p>
                            </div>
                            <p class="ls-hero-time">
                                @include('livewire.race.partials.screen-time', ['r' => $r, 'slot' => 'p'])
                                <span @class(['ls-note', 'is-finish' => $r['status'] === 'finished'])>{{ $r['gap_ms'] ? '+'.\App\Support\RaceCourse::clock($r['gap_ms']) : $board->progressLabel($r) }}</span>
                            </p>
                        </div>
                        @include('livewire.race.partials.screen-rail', ['stations' => $board->stationStates($r)])
                    </li>
                @endforeach
            </ol>

            @if ($rest->isNotEmpty())
                <section class="ls-list" aria-label="อันดับที่เหลือ">
                    <div class="ls-row ls-list-head" aria-hidden="true">
                        <span></span><span></span><span></span>
                        <span class="ls-rail is-icons">
                            @foreach ($race->stationList() as $s)
                                <span title="{{ $s['name'] }}"><x-station-icon :name="$s['icon'] ?? 'kettlebell'" class="ls-icon" stroke="2.6" /></span>
                            @endforeach
                        </span>
                        <span></span>
                    </div>
                    <ol class="ls-scroll scroll-quiet" tabindex="0">
                        @foreach ($rest as $r)
                            @php
                                $e = $r['entry'];
                            @endphp
                            <li wire:key="s-{{ $e->id }}" data-flip="{{ $e->id }}" @class(['ls-row', 'is-waiting' => $r['rank'] === null])>
                                <span class="ls-rank">{{ $r['rank'] ?? '' }}</span>
                                @include('livewire.race.partials.screen-media', ['entry' => $e])
                                <span class="ls-who">
                                    <span class="ls-name">{{ $e->screenName() }}</span>
                                    <span class="ls-people">@if ($r['bib'])<b>BIB {{ $e->bibLabel() }}</b>@endif {{ $e->screenPeople() }}</span>
                                </span>
                                @include('livewire.race.partials.screen-rail', ['stations' => $board->stationStates($r)])
                                <span class="ls-time">
                                    @include('livewire.race.partials.screen-time', ['r' => $r, 'slot' => 's'])
                                    <span class="ls-note">{{ $r['gap_ms'] ? '+'.\App\Support\RaceCourse::clock($r['gap_ms']) : $board->progressLabel($r) }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ol>
                </section>
            @endif
        </main>

        @if ($latest->isNotEmpty())
            <section class="ls-feed" aria-labelledby="ls-feed">
                <h2 id="ls-feed">ผ่านประตูล่าสุด</h2>
                <ol>
                    @foreach ($latest as $item)
                        <li wire:key="f-{{ $item['entry']->id }}-{{ $item['code'] }}" class="ls-pass">
                            @include('livewire.race.partials.screen-media', ['entry' => $item['entry']])
                            <span class="min-w-0">
                                <span class="ls-pass-name">{{ $item['entry']->screenName() }}</span>
                                <span @class(['ls-pass-place', 'is-finish' => $item['code'] === \App\Support\RaceCourse::FINISH])><span>{{ $item['label'] }}</span><time>{{ $item['at']->format('H:i:s') }}</time></span>
                            </span>
                        </li>
                    @endforeach
                </ol>
            </section>
        @endif
    @else
        <main wire:key="roster-{{ $current?->id }}" wire:loading.class="is-switching" wire:target="chooseCategory" class="ls-roster scroll-quiet" tabindex="0">
            @forelse ($rest as $r)
                @php
                    $e = $r['entry'];
                @endphp
                <article wire:key="r-{{ $e->id }}" class="ls-tile">
                    @include('livewire.race.partials.screen-media', ['entry' => $e])
                    <p class="ls-name">{{ $e->screenName() }}</p>
                    <p class="ls-people">@if ($r['bib'])<b>BIB {{ $e->bibLabel() }}</b>@endif {{ $r['status'] !== 'not_started' || $r['waiting'] ? $board->progressLabel($r) : $e->screenPeople() }}</p>
                </article>
            @empty
                <p class="ls-empty">ยังไม่มีผู้แข่งที่ชำระแล้วในประเภทนี้</p>
            @endforelse
        </main>
    @endif
</div>

@script
<script>
    // ตัวเลือกประเภทด้วยแป้นหรือรีโมต ซ่อนเมาส์เมื่อไม่ได้ใช้ และเลื่อนแถวไปตำแหน่งใหม่เมื่ออันดับเปลี่ยน
    Alpine.data('liveScreen', () => ({
        timer: null,
        missed: 0,

        init() {
            this.wake();
            this.$nextTick(() => this.showTab(this.$root.querySelector('[data-category][aria-selected=true]')));

            const still = window.matchMedia('(prefers-reduced-motion: reduce)');
            const rows = () => [...this.$root.querySelectorAll('[data-flip]')];
            let before = new Map();

            // เน็ตหรือเซิร์ฟเวอร์สะดุด: ห้ามขึ้นหน้าต่าง error ทับผลแข่ง ค้างผลล่าสุดไว้ บอกบนจอ แล้วรอบถัดไปลองใหม่เอง
            Livewire.hook('request', ({ succeed, fail }) => {
                succeed(() => this.connected(true));
                fail(({ status, preventDefault }) => {
                    preventDefault();
                    this.connected(false);
                    if (status === 419) setTimeout(() => window.location.reload(), 5000);
                });
            });

            Livewire.hook('morph', ({ component }) => {
                if (component.id === this.$wire.$id) before = new Map(rows().map((el) => [el.dataset.flip, el.getBoundingClientRect()]));
            });

            Livewire.hook('morphed', ({ component }) => {
                if (component.id !== this.$wire.$id || still.matches) return;

                rows().forEach((el) => {
                    const from = before.get(el.dataset.flip);
                    const to = el.getBoundingClientRect();
                    const [x, y] = from ? [from.left - to.left, from.top - to.top] : [0, 0];

                    if (Math.abs(x) + Math.abs(y) > 2) {
                        el.animate([{ transform: `translate(${x}px, ${y}px)` }, { transform: 'none' }], { duration: 650, easing: 'cubic-bezier(0.16, 1, 0.3, 1)' });
                    }
                });
            });
        },

        connected(ok) {
            this.missed = ok ? 0 : this.missed + 1;
            document.body.classList.toggle('is-stale', this.missed > 1);
        },

        wake() {
            document.body.classList.remove('is-idle');
            clearTimeout(this.timer);
            this.timer = setTimeout(() => document.body.classList.add('is-idle'), 4000);
        },

        key(e) {
            if (e.metaKey || e.ctrlKey || e.altKey) return;
            if (e.key.toLowerCase() === 'f') return this.toggleFull();

            const tabs = [...this.$root.querySelectorAll('[data-category]')];
            const now = tabs.findIndex((t) => t.getAttribute('aria-selected') === 'true');
            const next = /^[1-9]$/.test(e.key) ? Number(e.key) - 1
                : e.key === 'ArrowRight' ? (now + 1) % tabs.length
                : e.key === 'ArrowLeft' ? (now - 1 + tabs.length) % tabs.length
                : -1;

            if (tabs[next]) {
                e.preventDefault();
                tabs[next].click();
                this.showTab(tabs[next]);
            }
        },

        showTab(tab) {
            const bar = tab?.parentElement;
            if (bar) bar.scrollLeft = tab.offsetLeft - bar.offsetLeft - (bar.clientWidth - tab.offsetWidth) / 2;
        },

        toggleFull() {
            document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen?.();
        },
    }));
</script>
@endscript
