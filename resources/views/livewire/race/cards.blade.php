{{--
    โต๊ะลงทะเบียนการ์ดจับเวลา (ดู App\Livewire\Race\Cards)
    จุดเด่นจุดเดียวคือป้าย BIB ใบใหญ่ของคนที่ยืนอยู่หน้าโต๊ะ เจ้าหน้าที่เทียบกับป้ายจริงในมือได้ทันที
    เคอร์เซอร์เดินเอง: ค้นหา → เลขการ์ดคนที่ 1 → คนที่ 2 → กลับไปค้นหา
    การ์ดใช้วน: ใบของคนที่เข้าเส้นชัยแล้วลงให้คนใหม่ได้เลย ใบของคนที่ยังแข่งอยู่ถามยืนยันก่อนเสมอ
--}}
@php
    $giving = $mode === 'give';
    $active = $entry ? ($changing ?? $entry->athletes->sortBy('position')->first(fn ($a) => $a->cards->isEmpty())?->id) : null;
    $complete = $entry && $active === null;
    $pct = $people ? $servedPeople / $people * 100 : 0;
    $ready = $stock->count('ready');
    $collect = $stock->count('collect');
    $next = $stock->next();
@endphp

<div @if ($giving && $desk && $entry) wire:poll.2s @else wire:poll.5s @endif
     x-data="{
        focus(ref) { $nextTick(() => setTimeout(() => { const el = $root.querySelector(ref); if (el) { el.focus(); el.select?.(); } }, 30)); },
     }"
     x-on:focus-search.window="focus('[data-search]')"
     x-on:focus-card.window="focus('[data-card]')"
     x-on:focus-return.window="focus('[data-return]')">

    <header class="bg-[#041c28] text-white">
        <div class="mx-auto flex min-h-[60px] max-w-6xl flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 py-2.5 sm:px-6">
            <div class="flex min-w-0 items-center gap-3">
                <img src="{{ asset('img/brand-light.png') }}" alt="Hybrid SSW" class="h-7 w-auto shrink-0">
                <span class="hidden truncate text-[14px] text-white/65 md:inline">{{ $race->title() }}</span>
            </div>
            <nav class="-mx-2 flex items-center sm:mx-0 sm:gap-1" aria-label="งานของโต๊ะ">
                <button type="button" wire:click="setMode('give')" aria-pressed="{{ $giving ? 'true' : 'false' }}" @class(['desk-tab', 'is-active' => $giving])>แจกการ์ด</button>
                <button type="button" wire:click="setMode('return')" aria-pressed="{{ $mode === 'return' ? 'true' : 'false' }}" @class(['desk-tab', 'is-active' => $mode === 'return'])>รับคืน</button>
                <button type="button" wire:click="setMode('stock')" aria-pressed="{{ $mode === 'stock' ? 'true' : 'false' }}" @class(['desk-tab', 'is-active' => $mode === 'stock'])>การ์ดทั้งหมด</button>
                <a href="{{ route('race.monitor', $race->slug) }}" class="desk-tab">แดชบอร์ด</a>
            </nav>
        </div>
    </header>

    <main class="mx-auto max-w-6xl px-4 pb-16 pt-6 sm:px-6">
        <div class="flex flex-wrap items-end justify-between gap-x-8 gap-y-4">
            <div>
                <h1 class="font-display text-[26px] font-bold leading-tight text-ink sm:text-[30px]">{{ ['give' => 'ลงทะเบียนการ์ดจับเวลา', 'return' => 'รับการ์ดคืน', 'stock' => 'การ์ดทั้งหมด'][$mode] }}</h1>
                <p class="mt-1 flex flex-wrap gap-x-4 text-[15px] text-muted">
                    @if ($giving)
                        <span>ได้การ์ดแล้ว <strong class="font-semibold tabular-nums text-ink">{{ number_format($servedPeople) }}</strong> จาก <span class="tabular-nums">{{ number_format($people) }}</span> คน</span>
                        @if ($stock->total)
                            <span>พร้อมแจก <strong class="font-semibold tabular-nums text-ink">{{ number_format($ready) }}</strong> ใบ</span>
                            @if ($collect)<span>รอคืน <strong class="font-semibold tabular-nums text-ink">{{ number_format($collect) }}</strong> ใบ</span>@endif
                        @endif
                    @elseif ($mode === 'return')
                        <span>เข้าเส้นชัยแล้วยังไม่คืน <strong class="font-semibold tabular-nums text-ink">{{ number_format($toCollect->count()) }}</strong> ใบ</span>
                        <span>ยังอยู่กับผู้แข่ง <strong class="font-semibold tabular-nums text-ink">{{ number_format($stillOut->count()) }}</strong> ใบ</span>
                    @else
                        <span>{{ $stock->known ? 'มีการ์ด' : 'การ์ดที่เคยแจก' }} <strong class="font-semibold tabular-nums text-ink">{{ number_format($stock->total) }}</strong> ใบ</span>
                        <span>แจกไปแล้ว <strong class="font-semibold tabular-nums text-ink">{{ number_format($stock->uses) }}</strong> ครั้ง</span>
                    @endif
                </p>
            </div>
            @if ($giving && $noBib)
                <div class="flex flex-wrap items-center gap-3 text-[14.5px] text-muted">
                    <span>ยังไม่มี BIB <span class="font-semibold tabular-nums text-ink">{{ $noBib }}</span> ใบ</span>
                    <button type="button" wire:click="issueBibs" wire:confirm="ออก BIB ให้ {{ $noBib }} ใบที่ยังไม่มี โดยเรียงตามประเภทแล้วตามเวลาที่สมัคร?" wire:loading.attr="disabled" class="desk-btn is-quiet">ออก BIB ให้ครบ</button>
                </div>
            @endif
        </div>

        @if ($giving)
            <div class="mt-4 h-1.5 overflow-hidden rounded-full bg-track" role="progressbar" aria-valuenow="{{ round($pct) }}" aria-valuemin="0" aria-valuemax="100" aria-label="ผู้แข่งที่มีการ์ดแล้ว">
                <div class="h-full rounded-full bg-brand-deep transition-[width] duration-500" style="width: {{ $pct }}%"></div>
            </div>
        @endif

        <div aria-live="assertive" class="mt-4">
            @if ($notice)
                <div wire:key="notice-{{ md5($notice['text'].$notice['tone']) }}" class="desk-notice is-{{ $notice['tone'] }}">
                    @svg(match ($notice['tone']) { 'ok' => 'lucide-circle-check', 'warning' => 'lucide-circle-help', default => 'lucide-circle-alert' }, 'mt-0.5 h-5 w-5 shrink-0', ['stroke-width' => '2'])
                    <p>{{ $notice['text'] }}</p>
                </div>
            @endif
            {{-- ยืนยันด้วยการกดปุ่มเท่านั้น กด Enter ซ้ำในช่องเลขไม่ถือว่ายืนยัน --}}
            @if ($confirm)
                <div wire:key="confirm-{{ $confirm['minor'] }}" x-init="$el.scrollIntoView({ block: 'center' })" class="desk-notice is-warning !block" role="alertdialog" aria-label="ยืนยันการ์ด {{ $confirm['minor'] }}">
                    <p>{{ $confirm['text'] }}</p>
                    <div class="mt-3 flex flex-wrap gap-2.5">
                        <button type="button" wire:click="confirmNo" class="desk-btn">เลขผิด ใส่ใหม่</button>
                        <button type="button" wire:click="confirmYes" wire:loading.attr="disabled" class="desk-btn is-quiet">{{ $confirm['yes'] }}</button>
                    </div>
                </div>
            @endif
        </div>

        @if ($giving)
            <div class="mt-4 grid gap-6 lg:grid-cols-[360px_minmax(0,1fr)] lg:gap-8">
                {{-- หาผู้แข่ง --}}
                <section aria-label="หาผู้แข่ง" @class(['hidden lg:block' => $entry])>
                    {{-- เครื่องสแกนพิมพ์แล้วกด Enter ทันที ก่อนที่ช่องค้นหาจะส่งค่าเอง จึงส่งค่าไปพร้อมกัน --}}
                    <form x-data x-on:submit.prevent="$wire.set('search', $el.querySelector('input').value, false); $wire.submitSearch()" class="relative">
                        <label for="desk-search" class="sr-only">สแกน QR ในตั๋ว หรือพิมพ์ BIB ชื่อ หรือเบอร์โทร</label>
                        @svg('lucide-scan-line', 'pointer-events-none absolute left-4 top-1/2 h-5 w-5 -translate-y-1/2 text-muted')
                        <input id="desk-search" data-search type="search" wire:model.live.debounce.300ms="search" autofocus autocomplete="off" autocapitalize="characters" spellcheck="false"
                               placeholder="สแกน QR หรือพิมพ์ BIB ชื่อ เบอร์" class="desk-input !pl-12">
                    </form>

                    @if (trim($search) === '')
                        <div class="mt-3 flex gap-1.5" role="group" aria-label="กรองรายการ">
                            @foreach (['missing' => 'ยังไม่ครบ '.$missingEntries, 'done' => 'ครบแล้ว '.$doneEntries, 'all' => 'ทั้งหมด'] as $key => $label)
                                <button type="button" wire:click="filter('{{ $key }}')" aria-pressed="{{ $show === $key ? 'true' : 'false' }}" @class(['desk-filter', 'is-active' => $show === $key])>{{ $label }}</button>
                            @endforeach
                        </div>
                    @endif

                    <ul class="desk-list mt-3">
                        @forelse ($list as $e)
                            @php($has = $e->athletes->filter(fn ($a) => $a->cards->isNotEmpty())->count())
                            @php($back = $has === $e->athletes->count() && $e->athletes->every(fn ($a) => $a->cards->every(fn ($c) => $c->released_at !== null)))
                            <li wire:key="e-{{ $e->id }}">
                                <button type="button" wire:click="choose('{{ $e->reference }}')" @class(['desk-row', 'is-active' => $selected === $e->reference])>
                                    <span class="w-12 shrink-0 font-display text-[18px] font-bold tabular-nums text-ink">{{ $e->bibLabel() ?? '–' }}</span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate font-medium text-ink">{{ $e->athleteNames() }}</span>
                                        <span class="block truncate text-[13px] text-muted">{{ $e->category->name }}{{ ($w = $race->startWindow($e->race_category_id)) ? ' '.$w['range'] : '' }}{{ $e->team_name ? ' · '.$e->team_name : '' }}</span>
                                    </span>
                                    <span class="shrink-0 text-[13px] tabular-nums {{ $has === $e->athletes->count() ? 'font-semibold text-brand-deep' : 'text-muted' }}">
                                        @if ($has === $e->athletes->count())
                                            <span class="inline-flex items-center gap-1">@svg('lucide-check', 'h-4 w-4', ['stroke-width' => '2.5']) {{ $back ? 'คืนแล้ว' : 'มีการ์ด' }}</span>
                                        @elseif ($e->athletes->count() > 1)
                                            {{ $has }}/{{ $e->athletes->count() }} ใบ
                                        @endif
                                    </span>
                                </button>
                            </li>
                        @empty
                            <li class="px-4 py-8 text-center text-[14.5px] text-muted">
                                @if (trim($search) !== '')
                                    ไม่พบ "{{ $search }}" ในใบสมัครที่ชำระแล้ว
                                @elseif ($people === 0)
                                    ยังไม่มีใบสมัครที่ชำระแล้ว
                                @else
                                    {{ $show === 'done' ? 'ยังไม่มีใครได้การ์ดครบ' : 'ทุกคนมีการ์ดครบแล้ว' }}
                                @endif
                            </li>
                        @endforelse
                    </ul>
                    @if ($listTotal > $list->count())
                        <p class="mt-2 px-1 text-[13px] text-muted">แสดง {{ $list->count() }} จาก {{ $listTotal }} ใบ พิมพ์ชื่อหรือ BIB เพื่อหาคนที่เหลือ</p>
                    @endif
                </section>

                {{-- คนที่ยืนอยู่หน้าโต๊ะ --}}
                <section aria-label="ใบสมัครที่เลือก" class="min-w-0">
                    @if ($entry)
                        <button type="button" wire:click="clear" class="mb-3 inline-flex min-h-[44px] items-center gap-1.5 text-[15px] font-medium text-brand-deep lg:hidden">
                            @svg('lucide-chevron-left', 'h-5 w-5') กลับไปรายการ
                        </button>

                        <div class="desk-bib">
                            <div class="desk-bib-band"><span>Hybrid Race {{ $race->edition }}</span><span>{{ $entry->category->name }}</span></div>
                            <div class="flex flex-wrap items-center gap-x-8 gap-y-3 px-6 pb-6 pt-4 sm:px-8">
                                <p class="desk-bib-number">{{ $entry->bibLabel() ?? '–' }}</p>
                                <div class="min-w-0 flex-1 basis-52">
                                    @if ($entry->team_name)<p class="text-[15px] text-muted">{{ $entry->team_name }}</p>@endif
                                    <p class="text-[21px] font-semibold leading-snug text-ink">{{ $entry->athleteNames() }}</p>
                                    <p class="mt-1 text-[14px] text-muted">{{ $entry->reference }}{{ $entry->bib ? '' : ' · ได้ BIB ตอนลงการ์ดใบแรก' }}</p>
                                </div>
                                <button type="button" wire:click="checkIn" wire:loading.attr="disabled" @class(['desk-btn', 'is-quiet' => $entry->checked_in_at])
                                        @if ($entry->checked_in_at) wire:confirm="ยกเลิกการเช็กอินของใบนี้?" @endif>
                                    @if ($entry->checked_in_at)
                                        @svg('lucide-check', 'h-[18px] w-[18px]', ['stroke-width' => '2.5']) เช็กอินแล้ว {{ $entry->checked_in_at->format('H:i') }}
                                    @else
                                        ตรวจบัตรแล้ว เช็กอิน
                                    @endif
                                </button>
                            </div>
                        </div>

                        {{-- ทีมคู่หยุดเวลาที่คนที่สอง ถ้าการ์ดใบที่สองอ่านไม่ติด ใส่เวลาจากนาฬิกาของกรรมการได้ --}}
                        @if ($partner)
                            @php($missing = $entry->athletes->whereIn('id', $partner['athletes'])->map->fullName()->implode(' และ '))
                            <form wire:submit="saveFinishTime" wire:key="partner" class="desk-notice is-warning mt-5 !block">
                                <p class="font-semibold">{{ $partner['manual'] ? 'ทีมเข้าเส้นชัย '.$partner['manual']->format('H:i:s').' น. (เจ้าหน้าที่ใส่เอง)' : 'รอ '.$missing.' เข้าเส้นชัย' }}</p>
                                <p class="mt-1 text-[14.5px]">คนแรกเข้าเส้นชัย <span class="tabular-nums">{{ $partner['at']->format('H:i:s') }}</span> น. เครื่องอ่านยังไม่เห็นการ์ดของ {{ $missing }} {{ $partner['manual'] ? 'ถ้าเวลาจริงตามมาทีหลัง ระบบใช้เวลาจริงแทน' : 'ถ้าเข้าแล้วแต่การ์ดอ่านไม่ติด ใส่เวลาจากนาฬิกาของกรรมการ' }}</p>
                                <div class="mt-3 flex flex-wrap gap-2.5 sm:flex-nowrap">
                                    <label for="partner-time" class="sr-only">เวลาที่ {{ $missing }} เข้าเส้นชัย</label>
                                    <input id="partner-time" type="text" inputmode="text" maxlength="8" autocomplete="off" wire:model="finishTime" placeholder="เช่น {{ $partner['at']->addSeconds(5)->format('H:i:s') }}" class="desk-input min-w-0 flex-1 tabular-nums">
                                    <button type="submit" wire:loading.attr="disabled" wire:target="saveFinishTime" class="desk-btn w-full sm:w-auto">{{ $partner['manual'] ? 'แก้เวลา' : 'บันทึกเวลา' }}</button>
                                </div>
                            </form>
                        @elseif ($run && $run['start_at'] && ! $run['official'])
                            <details wire:key="finish-{{ $entry->id }}-{{ $run['typed'] ? 1 : 0 }}" wire:ignore.self class="mt-5 rounded-lg2 border border-line px-4" @if ($run['typed']) open @endif>
                                <summary class="flex min-h-[52px] cursor-pointer flex-wrap items-center justify-between gap-x-4 py-2 text-[15px]">
                                    <span class="font-semibold text-ink">{{ $run['typed'] ? 'เข้าเส้นชัย '.$run['last_at']->format('H:i:s').' น. (เจ้าหน้าที่ใส่เอง)' : $board->progressLabel($run).' '.$run['last_at']->format('H:i:s').' น.' }}</span>
                                    <span class="font-medium text-brand-deep">ใส่เวลาเข้าเส้นชัยเอง</span>
                                </summary>
                                <form wire:submit="saveFinishTime" class="pb-4">
                                    <p class="text-[14.5px] text-muted">ใช้เมื่อเข้าเส้นชัยแล้วแต่การ์ดอ่านไม่ติด ใส่เวลาจากนาฬิกาของกรรมการ</p>
                                    <div class="mt-3 flex flex-wrap gap-2.5 sm:flex-nowrap">
                                        <label for="finish-time" class="sr-only">เวลาเข้าเส้นชัย</label>
                                        <input id="finish-time" type="text" inputmode="text" maxlength="8" autocomplete="off" wire:model="finishTime" placeholder="เช่น {{ now()->format('H:i:s') }}" class="desk-input min-w-0 flex-1 tabular-nums">
                                        <button type="submit" wire:loading.attr="disabled" wire:target="saveFinishTime" class="desk-btn w-full sm:w-auto">{{ $run['typed'] ? 'แก้เวลา' : 'บันทึกเวลา' }}</button>
                                    </div>
                                    @if ($run['typed'])<button type="button" wire:click="saveFinishTime(true)" wire:confirm="เอาเวลาที่ใส่เองออก? ใบนี้จะกลับไปเป็นกำลังแข่งถ้าเครื่องอ่านไม่เห็นเข้าเส้นชัย" class="mt-2 min-h-[40px] text-[14px] font-medium text-muted hover:text-red-700 hover:underline">เอาเวลานี้ออก</button>@endif
                                </form>
                            </details>
                        @endif

                        {{-- แจกการ์ดที่ใช้ต่อไปก่อนแล้วมาลงทะเบียนทีหลัง: เลือกเวลาออกตัวที่เครื่องอ่านเห็นไว้ --}}
                        @foreach ($handovers as $h)
                            <div wire:key="handover-{{ $h['card'] }}" class="desk-notice is-warning mt-5 !block">
                                <p class="font-semibold">การ์ด {{ $h['minor'] }} ถูกอ่านในสนามก่อนลงทะเบียนให้ใบนี้</p>
                                <p class="mt-1 text-[14.5px]">{{ $h['starts'] ? 'ใบนี้ออกตัวเมื่อไร เลือกเวลาที่เครื่องอ่านเห็นการ์ดที่จุดออกตัว' : 'เครื่องอ่านไม่เห็นการ์ดที่จุดออกตัว ใช้เวลาออกตัวจากกรรมการ' }}{{ $h['previous'] ? ' (ก่อนหน้านี้เป็นของ '.$h['previous']->athleteNames().')' : '' }}</p>
                                <div class="mt-3 flex flex-wrap gap-2.5">
                                    @foreach ($h['starts'] as $at)
                                        <button type="button" wire:click="countFrom({{ $h['card'] }}, {{ $at->getTimestampMs() }})" wire:loading.attr="disabled" class="desk-btn tabular-nums">ออกตัว {{ $at->format('H:i:s') }}</button>
                                    @endforeach
                                    <button type="button" wire:click="countFrom({{ $h['card'] }})" wire:loading.attr="disabled" class="desk-btn is-quiet">ไม่ใช่ใบนี้ ไม่ต้องนับ</button>
                                </div>
                            </div>
                        @endforeach

                        @if ($desk)
                            <div class="mt-5" wire:key="nearby">
                                <h2 class="text-[15px] font-semibold text-ink">การ์ดที่วางบนเครื่องอ่านโต๊ะ</h2>
                                <div class="mt-2 flex min-h-[56px] flex-wrap items-center gap-2">
                                    @forelse ($nearby as $n)
                                        @php($mine = $n['holder']?->race_entry_id === $entry->id)
                                        <button type="button" wire:key="n-{{ $n['minor'] }}" @if ($active && $n['free'] && ! $mine) wire:click="register({{ $active }}, {{ $n['minor'] }})" @else disabled @endif class="desk-card">
                                            <span class="font-display text-[20px] font-bold tabular-nums leading-none">{{ $n['minor'] }}</span>
                                            <span class="text-[12.5px] leading-tight">{{ match (true) {
                                                $mine => 'ของใบนี้แล้ว',
                                                ! $n['free'] => 'ของ '.$n['holder']->athlete->fullName(),
                                                (bool) $active => 'แตะเพื่อใช้ใบนี้',
                                                default => 'ว่าง',
                                            } }}</span>
                                        </button>
                                    @empty
                                        <p class="text-[14.5px] text-muted">วางการ์ดชิดเครื่องอ่าน เลขจะขึ้นที่นี่ภายใน 2–3 วินาที หรือพิมพ์เลขเองด้านล่าง</p>
                                    @endforelse
                                </div>
                            </div>
                        @endif

                        <ul class="mt-5 divide-y divide-line border-y border-line">
                            @foreach ($entry->athletes->sortBy('position') as $a)
                                @php($card = $a->cards->firstWhere('released_at', null))
                                @php($returnedCard = $card ? null : $a->cards->first())
                                @php($editing = $a->cards->isEmpty() || $changing === $a->id)
                                <li wire:key="a-{{ $a->id }}" class="py-5">
                                    <div class="flex items-center gap-4">
                                        @if ($a->photoUrl())
                                            <img src="{{ $a->photoUrl() }}" alt="รูปของ {{ $a->fullName() }}" class="h-16 w-16 shrink-0 rounded-2xl object-cover">
                                        @else
                                            <span class="grid h-16 w-16 shrink-0 place-items-center rounded-2xl bg-mist text-muted">@svg('lucide-user', 'h-6 w-6')</span>
                                        @endif
                                        <div class="min-w-0 flex-1">
                                            <p class="text-[17px] font-semibold text-ink">{{ $a->fullName() }}{{ $a->nickname ? ' ('.$a->nickname.')' : '' }}</p>
                                            <p class="text-[14px] text-muted">{{ $a->genderLabel() }}{{ $a->birth_date ? ' · อายุ '.$a->ageOn($race->event_starts_at ?? now()).' ปี' : '' }}</p>
                                        </div>
                                        @if ($card)
                                            <div class="shrink-0 text-end">
                                                <p class="font-display text-[28px] font-extrabold leading-none tabular-nums text-ink"><span class="sr-only">การ์ด </span>{{ $card->minor }}</p>
                                                @if ($desk)
                                                    <p class="mt-1 text-[13px] {{ $card->verified_at ? 'text-brand-deep' : 'text-accent-ink' }}">{{ $card->verified_at ? 'เครื่องอ่านเห็นแล้ว' : 'รอเครื่องอ่านเห็นการ์ด' }}</p>
                                                @endif
                                            </div>
                                        @endif
                                    </div>

                                    @if ($returnedCard)
                                        <p class="mt-2 pl-20 text-[14.5px] text-muted">
                                            {{ $returnedCard->release_reason === \App\Models\RaceCard::REPLACED ? 'เปลี่ยนการ์ด' : 'คืนการ์ด' }} <span class="font-semibold tabular-nums text-ink">{{ $returnedCard->minor }}</span> แล้ว {{ $returnedCard->released_at->format('H:i') }} น.
                                            <button type="button" wire:click="change({{ $a->id }})" class="ms-3 min-h-[40px] font-medium text-brand-deep hover:underline">{{ $changing === $a->id ? 'ไม่ให้แล้ว' : 'ให้การ์ดอีกใบ' }}</button>
                                        </p>
                                    @endif

                                    @if ($editing)
                                        <form wire:submit="register({{ $a->id }})" class="mt-4 flex flex-wrap gap-2.5 sm:flex-nowrap">
                                            <label for="card-{{ $a->id }}" class="sr-only">เลขการ์ดของ {{ $a->fullName() }}</label>
                                            <input id="card-{{ $a->id }}" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" wire:model="minor.{{ $a->id }}"
                                                   @if ($active === $a->id) data-card @endif placeholder="{{ $card ? 'เลขการ์ดใบใหม่' : 'เลขการ์ด (Minor)' }}" class="desk-input is-number min-w-0 flex-1">
                                            <button type="submit" wire:loading.attr="disabled" wire:target="register" class="desk-btn is-primary w-full sm:w-auto">{{ $card ? 'เปลี่ยนการ์ด' : 'ลงทะเบียน' }}</button>
                                        </form>
                                    @endif

                                    @if ($card)
                                        <div class="mt-2 flex gap-5 pl-20 text-[14px] font-medium">
                                            <button type="button" wire:click="change({{ $a->id }})" class="min-h-[40px] text-brand-deep hover:underline">{{ $changing === $a->id ? 'ไม่เปลี่ยนแล้ว' : 'เปลี่ยนการ์ด' }}</button>
                                            <button type="button" wire:click="undo({{ $a->id }})" wire:confirm="เอาการ์ด {{ $card->minor }} ออกจาก {{ $a->fullName() }}? เวลาที่การ์ดใบนี้อ่านไว้จะไม่นับเป็นของคนนี้" class="min-h-[40px] text-muted hover:text-red-700 hover:underline">ลงผิดคน</button>
                                        </div>
                                    @endif
                                </li>
                            @endforeach
                        </ul>

                        @if ($complete)
                            <div class="mt-5 flex flex-wrap items-center justify-between gap-4">
                                <p class="text-[15px] text-muted">{{ $entry->athletes->every(fn ($a) => $a->cards->every(fn ($c) => $c->released_at !== null)) ? 'คืนการ์ดแล้ว' : ($entry->athletes->count() > 1 ? 'ทั้งทีมมีการ์ดครบแล้ว' : 'มีการ์ดแล้ว') }}{{ $entry->checked_in_at ? '' : ' ยังไม่ได้เช็กอิน' }}</p>
                                <button type="button" wire:click="clear" class="desk-btn is-primary">คนถัดไป</button>
                            </div>
                        @endif
                    @else
                        <div class="hidden rounded-lg2 border-2 border-dashed border-line px-8 py-16 text-center lg:block">
                            <p class="font-display text-[19px] font-bold text-ink">สแกน QR ในตั๋วของผู้แข่ง</p>
                            <p class="mx-auto mt-2 max-w-md text-[15px] leading-relaxed text-muted">หรือเลือกจากรายการ แล้วใส่เลขบนการ์ด (Minor) ให้ผู้แข่งทีละคน</p>
                        </div>
                    @endif
                </section>
            </div>
        @elseif ($mode === 'return')
            <div class="mt-4 grid gap-8 lg:grid-cols-[minmax(0,1fr)_360px]">
                <section aria-label="รับคืน" class="min-w-0">
                    <form wire:submit="returnCard" class="flex flex-wrap gap-2.5 sm:flex-nowrap">
                        <label for="desk-return" class="sr-only">เลขการ์ดที่คืน</label>
                        <input id="desk-return" data-return type="text" inputmode="numeric" pattern="[0-9]*" maxlength="5" autocomplete="off" autofocus wire:model="returning" placeholder="เลขการ์ดที่คืน" class="desk-input is-number min-w-0 flex-1">
                        <button type="submit" wire:loading.attr="disabled" class="desk-btn is-primary w-full sm:w-auto">รับคืน</button>
                    </form>

                    <h2 class="mt-7 text-[16px] font-semibold text-ink">คืนล่าสุด</h2>
                    <ul class="mt-2 divide-y divide-line border-y border-line">
                        @forelse ($returned as $c)
                            <li wire:key="r-{{ $c->id }}" class="flex items-baseline gap-4 py-3 text-[15px]">
                                <span class="w-16 shrink-0 font-display text-[18px] font-bold tabular-nums text-ink">{{ $c->minor }}</span>
                                <span class="min-w-0 flex-1 sm:flex sm:items-baseline sm:justify-between sm:gap-3">
                                    <span class="block truncate">{{ $c->athlete->fullName() }}{{ $c->entry->bib ? ' · BIB '.$c->entry->bibLabel() : '' }}</span>
                                    <span class="block shrink-0 text-[14px] tabular-nums text-muted">{{ $c->released_at->format('H:i') }}</span>
                                </span>
                                @if ($lastTurns->has($c->id))
                                    <button type="button" wire:click="reopen({{ $c->id }})" wire:confirm="ยกเลิกการคืน ให้ {{ $c->athlete->fullName() }} ถือการ์ด {{ $c->minor }} ต่อ?" class="w-20 shrink-0 text-end text-[14px] font-medium text-brand-deep hover:underline">คืนผิดใบ</button>
                                @else
                                    <span class="w-20 shrink-0 text-end text-[14px] text-muted">ส่งต่อแล้ว</span>
                                @endif
                            </li>
                        @empty
                            <li class="py-6 text-[14.5px] text-muted">ยังไม่มีการ์ดที่คืน</li>
                        @endforelse
                    </ul>
                </section>

                <section aria-label="ยังไม่คืน" class="space-y-6">
                    @if ($toCollect->isEmpty() && $stillOut->isEmpty())
                        <p class="desk-list px-4 py-8 text-center text-[14.5px] text-muted">คืนครบทุกใบแล้ว</p>
                    @endif
                    @foreach ([['เข้าเส้นชัยแล้ว ยังไม่คืน', $toCollect], ['ยังอยู่กับผู้แข่ง', $stillOut]] as [$heading, $items])
                        @if ($items->isNotEmpty())
                            <div wire:key="out-{{ $loop->index }}">
                                <h2 class="text-[16px] font-semibold text-ink">{{ $heading }} <span class="font-normal tabular-nums text-muted">{{ $items->count() }}</span></h2>
                                <ul class="desk-list mt-2 !max-h-[38vh]">
                                    @foreach ($items as ['card' => $c, 'state' => $state, 'loose' => $isLoose])
                                        <li wire:key="o-{{ $c->id }}" class="flex items-center gap-3 px-4 py-2.5 text-[14.5px]">
                                            <span class="w-14 shrink-0 font-display font-bold tabular-nums text-ink">{{ $c->minor }}</span>
                                            <span class="min-w-0 flex-1">
                                                <span class="block truncate">{{ $c->athlete->fullName() }}{{ $c->entry->bib ? ' · BIB '.$c->entry->bibLabel() : '' }}</span>
                                                <span class="block truncate text-[13px] tabular-nums text-muted">{{ $state['label'] }}</span>
                                                @if ($isLoose)<span class="block text-[13px] font-medium text-accent-ink">การ์ดยังวิ่งอยู่ในสนาม ยังไม่ลงทะเบียนคนใหม่</span>@endif
                                            </span>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    @endforeach
                </section>
            </div>
        @else
            @include('livewire.race.partials.card-stock')
        @endif
    </main>
</div>
