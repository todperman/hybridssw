{{--
    การ์ดทั้งหมดของงาน (การ์ดใช้วน): ช่วงถัดไปพอไหม → หยิบใบไหนได้ → ตามเก็บจากใคร
    แตะเลขเพื่อดูว่าใบนั้นอยู่กับใครมาบ้าง ใช้ตอบข้อโต้แย้งเรื่องเวลาได้
--}}
@if ($next)
    <div @class(['desk-notice mt-4', 'is-warning' => $next['short'] !== 0, 'is-ok' => $next['short'] === 0])>
        @svg($next['short'] === 0 ? 'lucide-circle-check' : 'lucide-circle-alert', 'mt-0.5 h-5 w-5 shrink-0', ['stroke-width' => '2'])
        <p>
            {{ $next['title'] }}{{ $next['range'] ? ' '.$next['range'].' น.' : '' }} ต้องแจกอีก <span class="tabular-nums">{{ number_format($next['waiting']) }}</span> ใบ
            @if ($next['short'] === null)
                ใส่เลขการ์ดที่มีในช่อง "ชุดการ์ดของงาน" ก่อน ระบบจึงจะบอกได้ว่าพอไหม
            @else
                มีพร้อมแจก <span class="tabular-nums">{{ number_format($ready) }}</span> ใบ
            @endif
            @if ($next['short'])
                ขาด <strong class="tabular-nums">{{ number_format($next['short']) }}</strong> ใบ {{ $collect ? 'เก็บจากคนที่เข้าเส้นชัยแล้วได้ '.number_format($collect).' ใบ' : 'ต้องรอคนในสนามเข้าเส้นชัย' }}
            @endif
        </p>
    </div>
@endif

<div class="mt-6 grid gap-8 lg:grid-cols-[minmax(0,1fr)_360px]">
    <div class="min-w-0 space-y-7">
        @if ($inspecting)
            <section class="rounded-[18px] border border-line bg-white p-5" aria-label="ประวัติการ์ด {{ $inspecting }}" wire:key="history">
                <div class="flex items-center justify-between gap-4">
                    <h2 class="text-[16px] font-semibold text-ink">การ์ด <span class="font-display text-[22px] font-extrabold tabular-nums">{{ $inspecting }}</span></h2>
                    <button type="button" wire:click="inspect({{ $inspecting }})" class="min-h-[40px] text-[14.5px] font-medium text-brand-deep hover:underline">ปิด</button>
                </div>
                <ul class="mt-2 divide-y divide-line border-t border-line text-[15px]">
                    @forelse ($history as $c)
                        <li wire:key="h-{{ $c->id }}" class="flex flex-wrap items-baseline gap-x-4 gap-y-0.5 py-2.5">
                            <span class="w-32 shrink-0 tabular-nums text-muted">{{ $c->countsFrom()->format('H:i') }}–{{ $c->released_at?->format('H:i') ?? 'ตอนนี้' }}</span>
                            <a href="{{ route('race.cards', ['slug' => $race->slug, 'entry' => $c->entry->reference]) }}" class="min-w-0 font-medium text-brand-deep hover:underline">{{ $c->athlete->fullName() }}</a>
                            <span class="text-[14px] tabular-nums text-muted">{{ $c->entry->bib ? 'BIB '.$c->entry->bibLabel() : $c->entry->reference }}{{ $c->release_reason === \App\Models\RaceCard::REPLACED ? ' เปลี่ยนเป็นใบอื่น' : '' }}</span>
                        </li>
                    @empty
                        <li class="py-3 text-muted">ยังไม่เคยแจก</li>
                    @endforelse
                </ul>
            </section>
        @endif

        @forelse (array_filter($stock->groups) as $key => $items)
            <section wire:key="g-{{ $key }}" aria-labelledby="stock-{{ $key }}">
                <h2 id="stock-{{ $key }}" class="text-[16px] font-semibold text-ink">{{ \App\Support\RaceCardStock::LABELS[$key] }} <span class="font-normal tabular-nums text-muted">{{ number_format(count($items)) }} ใบ</span></h2>
                @if ($key === \App\Support\RaceCardStock::LOOSE)
                    <p class="mt-1 text-[14px] text-accent-ink">หาคนที่ใส่การ์ดใบนี้ แล้วลงทะเบียนให้ในแท็บแจกการ์ด ระบบจะให้เลือกเวลาออกตัว</p>
                @endif
                @if ($key === \App\Support\RaceCardStock::COLLECT)
                    <ul class="desk-list mt-2.5">
                        @foreach ($items as $i)
                            <li wire:key="s-{{ $i['minor'] }}">
                                <button type="button" wire:click="inspect({{ $i['minor'] }})" class="desk-row !min-h-[52px]">
                                    <span class="w-14 shrink-0 font-display text-[18px] font-bold tabular-nums text-ink">{{ $i['minor'] }}</span>
                                    <span class="min-w-0 flex-1 sm:flex sm:items-baseline sm:justify-between sm:gap-3">
                                        <span class="block truncate">{{ $i['card']->athlete->fullName() }}{{ $i['card']->entry->bib ? ' · BIB '.$i['card']->entry->bibLabel() : '' }}</span>
                                        <span class="block shrink-0 text-[13.5px] tabular-nums text-muted">{{ $i['state']['label'] }}</span>
                                    </span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <ul class="mt-2.5 flex flex-wrap gap-1.5">
                        @foreach ($items as $i)
                            <li wire:key="s-{{ $i['minor'] }}">
                                <button type="button" wire:click="inspect({{ $i['minor'] }})" @class(['desk-chip', 'is-ready' => $key === \App\Support\RaceCardStock::READY, 'is-active' => $inspecting === $i['minor']])
                                        title="{{ $i['card'] ? $i['card']->athlete->fullName().' '.$i['state']['label'] : 'แจกไปแล้ว '.$i['uses'].' ครั้ง' }}">{{ $i['minor'] }}</button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @empty
            <div class="rounded-lg2 border-2 border-dashed border-line px-8 py-14 text-center">
                <p class="font-display text-[19px] font-bold text-ink">ยังไม่รู้ว่างานนี้มีการ์ดเลขอะไรบ้าง</p>
                <p class="mx-auto mt-2 max-w-md text-[15px] leading-relaxed text-muted">ใส่เลขการ์ดที่มีในช่อง "ชุดการ์ดของงาน" ระบบจะบอกได้ว่าเหลือพร้อมแจกกี่ใบ และเตือนเมื่อพิมพ์เลขที่ไม่มีจริง</p>
            </div>
        @endforelse
    </div>

    <div class="space-y-8">
        <section aria-labelledby="stock-need">
            <h2 id="stock-need" class="text-[16px] font-semibold text-ink">ต้องแจกแต่ละช่วง</h2>
            <table class="mt-2 w-full text-[14.5px]">
                <thead class="text-[13px] text-muted">
                    <tr class="border-b border-line"><th scope="col" class="py-2 text-start font-medium">ช่วงปล่อยตัว</th><th scope="col" class="py-2 text-end font-medium">ทั้งหมด</th><th scope="col" class="py-2 text-end font-medium">ยังไม่ได้</th></tr>
                </thead>
                <tbody>
                    @forelse ($stock->windows as $w)
                        <tr class="border-b border-line">
                            <th scope="row" class="py-2.5 pe-3 text-start font-normal"><span class="block text-ink">{{ $w['title'] }}</span><span class="text-[13px] tabular-nums text-muted">{{ $w['range'] ?? '' }}</span></th>
                            <td class="py-2.5 text-end tabular-nums text-muted">{{ number_format($w['people']) }}</td>
                            <td class="py-2.5 text-end tabular-nums {{ $w['waiting'] ? 'font-semibold text-ink' : 'text-muted' }}">{{ $w['waiting'] ? number_format($w['waiting']) : 'ครบ' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="py-5 text-muted">ยังไม่มีใบสมัครที่ชำระแล้ว</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>

        <section aria-labelledby="stock-pool">
            <div class="flex items-center justify-between gap-4">
                <h2 id="stock-pool" class="text-[16px] font-semibold text-ink">ชุดการ์ดของงาน</h2>
                @if ($stock->known || $numbers !== null)
                    <button type="button" wire:click="editNumbers" class="min-h-[40px] text-[14.5px] font-medium text-brand-deep hover:underline">{{ $numbers === null ? 'แก้ไข' : 'ยกเลิก' }}</button>
                @endif
            </div>
            @if ($stock->known && $numbers === null)
                <p class="mt-1 text-[15px] tabular-nums text-ink">{{ $race->card_numbers }}</p>
                <p class="mt-1 text-[13.5px] leading-relaxed text-muted">พิมพ์เลขนอกชุดนี้ตอนแจก ระบบจะถามก่อน</p>
            @else
                <form wire:submit="saveNumbers" class="mt-2">
                    <label for="card-numbers" class="text-[14px] text-muted">เลขการ์ดที่มี คั่นด้วยจุลภาค</label>
                    <input id="card-numbers" type="text" maxlength="200" autocomplete="off" wire:model="numbers" placeholder="เช่น 1-60, 101-120" class="desk-input mt-1.5 tabular-nums">
                    <button type="submit" wire:loading.attr="disabled" class="desk-btn mt-2.5 w-full">บันทึกชุดการ์ด</button>
                </form>
            @endif
        </section>
    </div>
</div>
