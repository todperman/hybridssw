{{--
    แบบรับทราบความเสี่ยงของทุกคนในใบสมัคร: สถานะ เซ็นในหน้านี้ ส่งลิงก์ให้คนที่ยังไม่เซ็น และพิมพ์แบบที่เซ็นแล้ว
    $waiting = ใบยังรอชำระและยังเซ็นไม่ครบ (ช่องชำระเงินยังไม่เปิด)
--}}
@php
    $rows = $e->athletes->sortBy('position');
    $signedCount = $rows->filter(fn ($a) => $a->hasValidConsent($e))->count();
    $total = $rows->count();
@endphp
<section id="consents" class="card scroll-mt-24 overflow-hidden">
    <div class="card-head flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0">
            <h2 class="font-display text-[17px] font-bold text-grad">{{ $waiting ? 'รอผู้แข่งเซ็นแบบยินยอม' : 'แบบรับทราบความเสี่ยง' }}</h2>
            <p class="text-[13px] text-muted">เซ็นแล้ว {{ $signedCount }} จาก {{ $total }} คน{{ $waiting ? ' · เซ็นครบแล้ว'.((float) $e->amount > 0 ? 'ชำระเงินได้ทันที' : 'ยืนยันสิทธิ์ทันที') : '' }}</p>
        </div>
        <div class="flex items-center gap-2">
            @if ($waiting)
                @include('livewire.race.partials.hold-countdown', ['until' => $e->hold_expires_at])
            @endif
            @if ($signedCount > 0)
                <a href="{{ route('race.entry.consents', $e->reference) }}" target="_blank" rel="noopener"
                   class="inline-flex min-h-[36px] items-center gap-1.5 rounded-full px-3 text-[13px] font-semibold text-brand-deep hover:bg-mist">
                    @svg('lucide-printer', 'h-4 w-4') พิมพ์แบบที่เซ็นแล้ว
                </a>
            @endif
        </div>
    </div>
    <div class="h-1 bg-line/70" aria-hidden="true"><div class="h-full bg-emerald-500 transition-[width]" style="width: {{ $total ? round($signedCount / $total * 100) : 0 }}%"></div></div>

    <ul class="divide-y divide-line">
        @foreach ($rows as $a)
            @php($valid = $a->hasValidConsent($e))
            @php($current = $a->currentConsent())
            @php($requirement = $a->consentRequirement($e))
            <li class="p-5" wire:key="consent-row-{{ $a->id }}">
                <div class="flex items-start gap-3.5">
                    <span @class([
                        'mt-0.5 grid h-10 w-10 shrink-0 place-items-center rounded-full',
                        'bg-emerald-50 text-emerald-700' => $valid,
                        'bg-accent-light text-accent-ink' => ! $valid,
                    ])>@svg($valid ? 'lucide-signature' : 'lucide-hourglass', 'h-[18px] w-[18px]')</span>
                    <div class="min-w-0 flex-1">
                        <p class="flex flex-wrap items-center gap-2 font-display text-[15.5px] font-bold text-ink">
                            {{ $a->fullName() }}
                            @if ($a->user_id === auth()->id())<span class="chip bg-mist text-muted">คุณ</span>@endif
                            <span @class(['chip', 'bg-emerald-50 text-emerald-700' => $valid, 'bg-accent-light text-accent-ink' => ! $valid])>{{ $valid ? 'เซ็นแล้ว' : 'รอเซ็น' }}</span>
                        </p>
                        <p class="mt-0.5 text-[13.5px] leading-relaxed text-muted">
                            @if ($valid)
                                {{ $current->signedByLabel() }} · {{ \App\Support\ThaiDate::shortTime($current->signed_at) }} ·
                                <a href="{{ $current->url() }}" target="_blank" rel="noopener" class="font-mono font-medium text-brand-deep hover:underline">{{ $current->reference }}</a>
                            @elseif ($current)
                                แบบที่เซ็นไว้ใช้ไม่ได้แล้วเพราะชื่อหรืออายุเปลี่ยน ต้องเซ็นใหม่
                            @else
                                {{ match ($requirement) {
                                    \App\Models\RaceConsent::GUARDIAN => 'ผู้ปกครองเซ็นแทน',
                                    \App\Models\RaceConsent::SELF_GUARDIAN => 'อายุยังไม่ถึง 20 ปี เซ็นร่วมกับผู้ปกครอง',
                                    default => 'ผู้แข่งเซ็นเอง',
                                } }}
                            @endif
                        </p>
                    </div>
                    @php($inPerson = $this->signsInPerson($a))
                    @if ($this->canSign($a) && ! $inPerson && $signing !== $a->id)
                        <button type="button" wire:click="startSign({{ $a->id }})" class="race-cta shrink-0 !min-h-[42px] !px-4 !text-[14px]">อ่านและเซ็น</button>
                    @endif
                </div>

                {{-- คนที่ยังไม่ได้เซ็น: อยู่ด้วยกันเซ็นบนเครื่องนี้เลย หรือส่งลิงก์ให้เปิดบนมือถือของตัวเอง --}}
                @if (! $valid && $payer && $a->user_id !== auth()->id() && $requirement !== \App\Models\RaceConsent::GUARDIAN && $signing !== $a->id)
                    @php($link = $a->claimUrl() ?? $a->linkUrl() ?? $e->url())
                    <div class="mt-3.5 rounded-2xl bg-mist/60 p-3.5 sm:ms-[3.375rem]" x-data="{ copied: false, qr: false }">
                        @if ($inPerson)
                            <div class="mb-3.5 border-b border-line/80 pb-3.5">
                                <p class="text-[13.5px] leading-relaxed text-ink">อยู่ด้วยกันตอนนี้? ให้ {{ $a->first_name }} อ่านและเซ็นบนเครื่องนี้เลย ไม่ต้องมีบัญชี ไม่ต้องรอลิงก์</p>
                                <button type="button" wire:click="startSign({{ $a->id }})"
                                        class="mt-2.5 inline-flex min-h-[44px] items-center gap-2 rounded-full bg-[#041c28] px-5 text-[14px] font-semibold text-white transition hover:bg-brand-deep">
                                    @svg('lucide-smartphone', 'h-4 w-4') ให้ {{ $a->first_name }} เซ็นบนเครื่องนี้
                                </button>
                            </div>
                        @endif
                        <p class="text-[13.5px] leading-relaxed text-ink">
                            {{ $a->claimUrl() || $a->linkUrl() ? 'หรือส่งลิงก์ให้ '.$a->first_name.' เปิดบนมือถือของตัวเอง เข้าสู่ระบบหรือสร้างบัญชี แล้วอ่านและเซ็น' : 'ให้ '.$a->first_name.' เข้าสู่ระบบแล้วเปิดหน้าใบสมัครนี้เพื่อเซ็นใหม่' }}
                            @if ($a->claimUrl() && $a->email)<span class="text-muted">(ส่งไปที่ {{ $a->email }} แล้ว)</span>@endif
                        </p>
                        <div class="mt-2.5 flex gap-2">
                            <input type="text" readonly value="{{ $link }}" aria-label="ลิงก์สำหรับ {{ $a->first_name }}"
                                   class="min-h-[44px] min-w-0 flex-1 rounded-xl border-line bg-white/80 font-mono text-[12.5px] text-muted">
                            <button type="button" class="btn-ghost shrink-0" @click="navigator.clipboard.writeText(@js($link)); copied = true; setTimeout(() => copied = false, 2000)">
                                <span x-show="! copied">คัดลอก</span><span x-show="copied" x-cloak>คัดลอกแล้ว</span>
                            </button>
                        </div>
                        <div class="mt-2.5 flex flex-wrap items-center gap-2">
                            <button type="button" @click="qr = ! qr" class="inline-flex min-h-[40px] items-center gap-2 rounded-full border border-line bg-white px-4 text-[13.5px] font-semibold text-ink hover:bg-mist">
                                @svg('lucide-qr-code', 'h-4 w-4') <span x-text="qr ? 'ซ่อน QR' : 'แสดง QR'">แสดง QR</span>
                            </button>
                            @if ($a->claimUrl() && $a->email)
                                <button type="button" wire:click="resendInvite({{ $a->id }})" class="inline-flex min-h-[40px] items-center gap-1.5 px-2 text-[13.5px] font-medium text-brand-deep hover:underline">
                                    @svg('lucide-mail', 'h-4 w-4') ส่งอีเมลอีกครั้ง
                                </button>
                            @endif
                        </div>
                        <div x-show="qr" x-cloak x-transition.opacity class="mt-3 flex items-center gap-4 rounded-xl bg-white p-3">
                            <div class="shrink-0">{!! \App\Support\QrCode::svg($link, 148, '#041c28', '#ffffff') !!}</div>
                            <p class="text-[13.5px] leading-relaxed text-muted">ให้ {{ $a->first_name }} สแกนด้วยกล้องมือถือ เปิดลิงก์แล้วเซ็นได้ทันที</p>
                        </div>
                    </div>
                @endif

                {{-- เซ็นในหน้านี้ --}}
                @if ($signing === $a->id)
                    <div class="mt-4 space-y-3">
                        @include('race.partials.consent-sign', [
                            'prefix' => 'consent',
                            'requirement' => $requirement,
                            'athleteName' => $a->fullName(),
                            'categoryName' => $e->category->name,
                            'form' => $consent,
                            'inPerson' => $inPerson ? ['first' => $a->first_name, 'owner' => auth()->user()->displayName(), 'email' => $a->email, 'cancel' => null] : null,
                        ])
                        <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                            <button type="button" wire:click="cancelSign" class="btn-ghost">ยกเลิก</button>
                            <button type="button" wire:loading.attr="disabled" wire:target="sign" class="race-cta"
                                    x-on:click="$wire.sign().then(() => $nextTick(() => document.querySelector('.field-error')?.scrollIntoView({ behavior: 'smooth', block: 'center' })))">
                                <span wire:loading.remove wire:target="sign">ยืนยันและเซ็น</span>
                                <span wire:loading wire:target="sign">กำลังบันทึก…</span>
                            </button>
                        </div>
                    </div>
                @endif
            </li>
        @endforeach
    </ul>
</section>
