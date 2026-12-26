<div class="pb-16">
    @php($branch = $this->branch)
    @php($selected = \Carbon\CarbonImmutable::parse($date))
    @php($maxHours = max(1, (int) $branch->max_booking_hours))
    @php($rows = $this->trainers)

    <x-page-hero eyebrow="Trainer" title="ตาราง Trainer" :subtitle="$branch->name" pattern="kettlebell" pattern-alt="sled">
        <x-slot:action>
            <div class="flex flex-wrap gap-2">
                <x-price-sheet :branch="$branch" />
                <a href="{{ route('member.calendar', ['d' => $date]) }}" wire:navigate
                   class="inline-flex min-h-[44px] items-center gap-2 rounded-full border border-white/20 bg-white/10 px-4 text-sm font-medium text-paper backdrop-blur-sm transition hover:bg-white/20">
                    @svg('lucide-calendar-days', 'h-4 w-4', ['stroke-width' => '2']) ปฏิทินยิม
                </a>
            </div>
        </x-slot:action>
        <x-slot:stats>
            <p class="mt-4 flex max-w-lg items-start gap-2 text-[13px] leading-relaxed text-white/80">
                @svg('lucide-info', 'mt-0.5 h-4 w-4 shrink-0 text-brand-light', ['stroke-width' => '2'])
                เลือกวัน ดูว่า Trainer คนไหนว่างชั่วโมงไหน แตะชั่วโมงที่ว่างเพื่อจองกับ Trainer คนนั้นได้ทันที
            </p>
        </x-slot:stats>
    </x-page-hero>

    <div class="mx-auto max-w-5xl px-4 pt-6 sm:px-6">
        {{-- แถบเลือกวัน --}}
        <div class="scroll-quiet -mx-1 flex gap-2 overflow-x-auto px-1 pb-2" role="tablist" aria-label="เลือกวัน">
            @foreach ($this->strip as $ymd => $s)
                @php($d = \Carbon\CarbonImmutable::parse($ymd))
                @php($on = $ymd === $date)
                <button type="button" wire:click="selectDay('{{ $ymd }}')" wire:key="day-{{ $ymd }}" role="tab" aria-selected="{{ $on ? 'true' : 'false' }}"
                        class="flex w-[4.25rem] shrink-0 flex-col items-center gap-0.5 rounded-2xl border px-1 py-2 transition
                               {{ $on ? 'border-brand-dark bg-brand-dark text-white shadow-soft' : 'border-line bg-white/80 text-ink hover:border-brand-deep' }}
                               {{ ! $on && in_array($s['state'], ['closed', 'off', 'past'], true) ? 'opacity-60' : '' }}">
                    <span class="text-[11px] {{ $on ? 'text-white/75' : 'text-muted' }}">{{ $d->isToday() ? 'วันนี้' : $d->locale('th')->isoFormat('dd') }}</span>
                    <span class="font-display text-[18px] font-extrabold leading-none">{{ $d->day }}</span>
                    @php($tone = match ($s['state']) { 'open' => $on ? 'text-emerald-200' : 'text-emerald-700', 'full' => $on ? 'text-amber-200' : 'text-amber-700', default => $on ? 'text-white/70' : 'text-muted' })
                    <span class="text-[10.5px] font-semibold {{ $tone }}">
                        {{ match ($s['state']) { 'open' => 'ว่าง '.$s['trainers'].' คน', 'full' => 'เต็ม', 'off' => 'ไม่เปิดรับ', 'closed' => 'ยิมปิด', default => 'หมดเวลา' } }}
                    </span>
                </button>
            @endforeach
        </div>

        <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-display text-[18px] font-bold text-ink">{{ $selected->locale('th')->isoFormat('dddd D MMMM') }}</h2>
            <div class="flex flex-wrap items-center gap-3 text-[12px] text-muted">
                <span class="inline-flex items-center gap-1.5"><i class="h-3 w-3 rounded bg-emerald-400"></i>จองได้</span>
                <span class="inline-flex items-center gap-1.5"><i class="h-3 w-3 rounded bg-mist ring-1 ring-line"></i>ไม่ว่าง</span>
                <span class="inline-flex items-center gap-1.5"><i class="h-3 w-3 rounded bg-brand-dark"></i>ของคุณ</span>
                <label class="inline-flex cursor-pointer items-center gap-2 font-medium text-ink">
                    <input type="checkbox" wire:model.live="onlyFree" class="h-4 w-4 rounded border-line text-brand-deep focus:ring-brand-deep/30">
                    เฉพาะคนที่ว่าง
                </label>
            </div>
        </div>

        @if ($rows === [])
            <div class="card mt-4 px-6 py-12 text-center">
                <span class="mx-auto grid h-14 w-14 place-items-center rounded-full bg-mist text-brand-deep">@svg('lucide-users', 'h-7 w-7', ['stroke-width' => '1.8'])</span>
                <p class="mt-4 font-display text-lg font-bold text-ink">{{ ($selected->isToday() ? 'วันนี้' : 'วันที่เลือก').($onlyFree ? 'ไม่มี Trainer ว่าง' : 'ไม่มี Trainer เปิดรับงาน') }}</p>
                <p class="mt-1 text-sm text-muted">ลองเลือกวันอื่นจากแถบด้านบน</p>
            </div>
        @else
            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                @foreach ($rows as $row)
                    @php($t = $row['trainer'])
                    @php($shown = collect($row['slots'])->reject(fn ($s) => $s['state'] === 'off'))
                    <section class="card overflow-hidden" wire:key="tr-{{ $t->id }}">
                        <div class="flex items-start gap-4 p-4 sm:p-5">
                            <x-avatar :user="$t->user" size="h-14 w-14" text="text-base" class="ring-2 ring-white" />
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="font-display text-[17px] font-bold leading-tight text-ink">{{ $t->user?->displayName() }}</p>
                                    @if ($row['free'] > 0)
                                        <span class="chip bg-emerald-100 text-emerald-800">ว่าง {{ $row['free'] }} ชม.</span>
                                    @elseif ($row['opens'])
                                        <span class="chip bg-amber-50 text-amber-800">เต็ม</span>
                                    @else
                                        <span class="chip bg-mist text-muted">ไม่เปิดรับ</span>
                                    @endif
                                </div>
                                <p class="mt-0.5 text-[12.5px] text-muted">{{ $row['opens'] ? 'รับงาน '.$row['opens'] : ($selected->isToday() ? 'ไม่เปิดรับงานวันนี้' : 'ไม่เปิดรับงานวันที่เลือก') }}</p>
                                @if ($t->specialties)
                                    <div class="mt-2 flex flex-wrap gap-1.5">
                                        @foreach (array_slice((array) $t->specialties, 0, 4) as $sp)
                                            <span class="rounded-full bg-brand-light/15 px-2.5 py-0.5 text-[11.5px] font-medium text-brand-dark">{{ $sp }}</span>
                                        @endforeach
                                    </div>
                                @endif
                                @if ($t->bio)
                                    <p class="mt-2 line-clamp-2 text-[13px] leading-relaxed text-muted">{{ $t->bio }}</p>
                                @endif
                            </div>
                        </div>

                        @if ($shown->isNotEmpty())
                            <div class="flex flex-wrap gap-1.5 border-t border-line/70 px-4 py-3 sm:px-5">
                                @foreach ($shown as $s)
                                    @php($hm = $s['start']->format('H:i'))
                                    @php($isPicked = $picked && $picked['trainer'] === $t->id && $picked['time'] === $hm)
                                    @if ($s['state'] === 'free')
                                        <button type="button" wire:click="pick({{ $t->id }}, '{{ $hm }}')" aria-pressed="{{ $isPicked ? 'true' : 'false' }}"
                                                class="min-h-[40px] min-w-[3.75rem] rounded-xl px-2.5 font-display text-[14px] font-bold transition
                                                       {{ $isPicked ? 'bg-brand-dark text-white shadow-soft' : 'bg-emerald-100 text-emerald-800 hover:bg-emerald-200' }}">
                                            {{ $hm }}
                                        </button>
                                    @elseif ($s['state'] === 'mine')
                                        <a href="{{ route('member.reservations') }}" wire:navigate title="การจองของคุณ"
                                           class="grid min-h-[40px] min-w-[3.75rem] place-items-center rounded-xl bg-brand-dark px-2.5 font-display text-[14px] font-bold text-white">{{ $hm }}</a>
                                    @else
                                        <span title="{{ $s['state'] === 'past' ? 'ผ่านไปแล้ว' : 'ไม่ว่าง' }}"
                                              class="grid min-h-[40px] min-w-[3.75rem] place-items-center rounded-xl bg-mist px-2.5 font-display text-[14px] text-muted/60 line-through decoration-muted/40">{{ $hm }}</span>
                                    @endif
                                @endforeach
                            </div>
                        @endif

                        @if ($picked && $picked['trainer'] === $t->id)
                            @php($ps = collect($row['slots'])->first(fn ($s) => $s['start']->format('H:i') === $picked['time']))
                            @if ($ps && $ps['state'] === 'free')
                                <div class="flex flex-wrap items-center gap-2 border-t border-line/70 bg-brand-light/10 px-4 py-3 sm:px-5">
                                    <span class="text-sm text-ink">เริ่ม {{ $picked['time'] }} กับ {{ $t->user?->displayName() }} จองกี่ชั่วโมง?</span>
                                    @for ($h = 1; $h <= min($ps['run'], $maxHours); $h++)
                                        <a href="{{ route('member.book', ['date' => $date, 'start' => $picked['time'], 'hours' => $h, 'trainer' => $t->id]) }}" wire:navigate wire:key="bk-{{ $t->id }}-{{ $h }}"
                                           class="btn-grad min-h-[40px] px-4 text-sm font-semibold">
                                            {{ $h }} ชม. <span class="font-normal opacity-70">ถึง {{ $ps['start']->addHours($h)->format('H:i') }}</span>
                                        </a>
                                    @endfor
                                </div>
                            @endif
                        @endif
                    </section>
                @endforeach
            </div>
        @endif

        <p class="mt-5 text-center text-[12px] text-muted">ชั่วโมงที่ "จองได้" คือ Trainer ว่างและยิมยังไม่มีใครจอง ราคาคิดตามจำนวนคนที่มา ดูได้ที่ปุ่ม "ดูราคา"</p>
    </div>
</div>
