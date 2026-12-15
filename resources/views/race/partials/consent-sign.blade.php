{{--
    ฟอร์มเซ็นแบบรับทราบความเสี่ยงของผู้แข่งหนึ่งคน (ใช้ในหน้าสมัคร หน้าผู้แข่งยืนยันเอง และหน้าใบสมัคร)

    $prefix        property ของ Livewire ที่เก็บค่าฟอร์ม เช่น consents.0 หรือ consent (ดู RaceConsentForm::blank())
    $requirement   self | self_guardian | guardian
    $athleteName   ชื่อ–นามสกุลผู้แข่งตามใบสมัคร
    $categoryName  ประเภทการแข่ง
    $form          ค่าปัจจุบันของฟอร์ม (อ่านอย่างเดียว ใช้แสดงผล)
    $shareFrom     (ไม่บังคับ) ชื่อผู้แข่งคนแรก ถ้าใช้ผู้ปกครองคนเดียวกับแบบแรกได้ (ประเภทเด็กคู่)
    $inPerson      (ไม่บังคับ) ผู้แข่งเซ็นเองบนเครื่องของผู้สมัคร: ['first' => ชื่อผู้แข่ง, 'owner' => ชื่อเจ้าของเครื่อง, 'email' => อีเมลผู้แข่ง, 'cancel' => action ของปุ่ม "ส่งลิงก์แทน" หรือ null]
                   แสดงแถบบอกให้ส่งเครื่องให้ผู้แข่ง และช่องยอมรับกติกาของผู้แข่งเอง

    ต้องเลื่อนอ่านข้อความจนจบก่อน ช่องยอมรับและช่องเซ็นจึงใช้ได้ (readGate)
--}}
@php
    $athleteSigns = \App\Support\RaceConsentForm::athleteSigns($requirement);
    $guardianSigns = \App\Support\RaceConsentForm::guardianSigns($requirement);
    $id = str_replace('.', '-', $prefix);
    $shared = ! empty($shareFrom) && ! empty($form['same_as_first']);
    $who = match ($requirement) {
        \App\Models\RaceConsent::GUARDIAN => 'ผู้ปกครองอ่านและเซ็นแทนผู้แข่ง',
        \App\Models\RaceConsent::SELF_GUARDIAN => 'ผู้แข่งอายุยังไม่ถึง 20 ปี เซ็นร่วมกับผู้ปกครอง',
        default => 'ผู้แข่งอ่านและเซ็นเอง',
    };
@endphp
<article id="consent-{{ $id }}" class="card scroll-mt-24 overflow-hidden" x-data="readGate(@js($prefix.'.read'))" wire:key="consent-{{ $id }}">
    @if (! empty($inPerson))
        {{-- เซ็นบนเครื่องของผู้สมัคร: บอกชัดว่าเครื่องนี้ต้องอยู่ในมือของผู้แข่งคนนี้ --}}
        <div class="flex items-start gap-3 bg-[#041c28] px-5 py-4 text-white">
            <span class="mt-0.5 grid h-9 w-9 shrink-0 place-items-center rounded-full bg-white/10">@svg('lucide-smartphone', 'h-[18px] w-[18px]')</span>
            <div class="min-w-0 flex-1">
                <p class="font-display text-[15.5px] font-bold">ส่งเครื่องให้ {{ $inPerson['first'] }} อ่านและเซ็นเอง</p>
                <p class="mt-0.5 text-[13px] leading-relaxed text-white/75">
                    ไม่ต้องมีบัญชี ระบบบันทึกว่าเซ็นบนเครื่องของ {{ $inPerson['owner'] }}
                    {{ filled($inPerson['email'] ?? null) ? 'และส่งสำเนาไปที่ '.$inPerson['email'] : '' }}
                </p>
            </div>
            @if (! empty($inPerson['cancel']))
                <button type="button" wire:click="{{ $inPerson['cancel'] }}" class="shrink-0 rounded-full px-2.5 py-1.5 text-[13px] font-semibold text-white/85 underline-offset-2 hover:underline">ส่งลิงก์แทน</button>
            @endif
        </div>
    @endif
    <header class="card-head flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5">
        <div class="min-w-0">
            <h3 class="font-display text-[17px] font-bold text-ink">{{ $athleteName }}</h3>
            <p class="text-[13px] text-muted">{{ $who }}</p>
        </div>
        <span class="chip shrink-0" :class="done ? 'bg-emerald-50 text-emerald-700' : 'bg-accent-light text-accent-ink'">
            <span x-show="done" x-cloak class="inline-flex items-center gap-1">@svg('lucide-check', 'h-3.5 w-3.5') อ่านจบแล้ว</span>
            <span x-show="! done">อ่านแล้ว <span x-text="pct + '%'"></span></span>
        </span>
    </header>

    <div class="relative">
        <div x-ref="box" @scroll.passive="check()" tabindex="0" aria-label="ข้อความแบบรับทราบความเสี่ยงของ {{ $athleteName }} เลื่อนอ่านให้จบ"
             class="max-h-[19rem] overflow-y-auto bg-mist/45 px-5 py-5 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand-deep/40 sm:px-8">
            @include('race.partials.consent-document', ['race' => $race, 'athleteName' => $athleteName, 'categoryName' => $categoryName])
            <p class="mt-5 text-center text-[12.5px] text-muted">จบข้อความ</p>
        </div>
        <div x-show="! done" class="pointer-events-none absolute inset-x-0 bottom-0 h-14 bg-gradient-to-t from-white/95 to-transparent"></div>
    </div>
    <div class="h-1 bg-line/70" aria-hidden="true"><div class="h-full bg-brand-deep transition-[width] duration-200" :style="`width: ${pct}%`"></div></div>

    <p x-show="! done" class="flex items-center gap-2 px-5 pt-3.5 text-[13.5px] font-medium text-amber-800">
        @svg('lucide-scroll-text', 'h-4 w-4 shrink-0') เลื่อนอ่านข้อความด้านบนให้จบ จึงจะติ๊กยอมรับและเซ็นได้
    </p>
    @error($prefix.'.read') <p class="field-error px-5">{{ $message }}</p> @enderror

    <div class="space-y-6 p-5 transition-opacity" :class="done ? '' : 'pointer-events-none select-none opacity-45'" :inert="! done">
        @if ($athleteSigns)
            <fieldset class="space-y-4">
                <legend class="sr-only">ผู้เข้าแข่งขันลงนาม</legend>
                @if (! empty($inPerson))
                    <div>
                        <label class="flex cursor-pointer items-start gap-3 text-[14.5px] leading-relaxed text-ink">
                            <input type="checkbox" wire:model="{{ $prefix }}.accept_rules" class="mt-1 h-5 w-5 shrink-0 rounded border-line text-brand-deep focus:ring-brand-deep/30">
                            <span>ฉัน ({{ $inPerson['first'] }}) อ่านและยอมรับ<a href="{{ route('race.rules', $race->slug) }}" target="_blank" rel="noopener" class="font-semibold text-brand-deep underline-offset-2 hover:underline">กติกาการแข่งขัน</a>แล้ว</span>
                        </label>
                        @error($prefix.'.accept_rules') <p class="field-error">{{ $message }}</p> @enderror
                    </div>
                @endif
                <div>
                    <label class="flex cursor-pointer items-start gap-3 text-[14.5px] leading-relaxed text-ink">
                        <input type="checkbox" wire:model="{{ $prefix }}.agree" class="mt-1 h-5 w-5 shrink-0 rounded border-line text-brand-deep focus:ring-brand-deep/30">
                        <span>{{ $race->consent_statement }}</span>
                    </label>
                    @error($prefix.'.agree') <p class="field-error">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="{{ $id }}-name" class="text-[14px] font-medium text-ink">พิมพ์ชื่อ–นามสกุลผู้เข้าแข่งขันเพื่อลงนาม</label>
                    <input id="{{ $id }}-name" type="text" wire:model.blur="{{ $prefix }}.signer_name" autocomplete="off" placeholder="{{ $athleteName }}"
                           class="mt-1.5 min-h-[48px] w-full rounded-2xl border-line bg-white/80 text-[15px]">
                    <p class="mt-1 text-[12.5px] text-muted">ให้ตรงกับชื่อในใบสมัคร: {{ $athleteName }}</p>
                    @error($prefix.'.signer_name') <p class="field-error">{{ $message }}</p> @enderror
                </div>
                @include('race.partials.signature-pad', ['model' => $prefix.'.signature', 'label' => 'ลงชื่อผู้เข้าแข่งขัน', 'typeFrom' => $prefix.'.signer_name'])
            </fieldset>
        @endif

        @if ($guardianSigns)
            <fieldset class="space-y-4 rounded-2xl border border-line bg-white/60 p-4 sm:p-5">
                <legend class="px-1.5 font-display text-[15px] font-bold text-ink">สำหรับผู้สมัครที่ยังเป็นผู้เยาว์</legend>

                @if (! empty($shareFrom))
                    <label class="flex cursor-pointer items-start gap-3 rounded-xl bg-mist/70 px-3.5 py-3 text-[14px] text-ink">
                        <input type="checkbox" wire:model.live="{{ $prefix }}.same_as_first" class="mt-0.5 h-5 w-5 shrink-0 rounded border-line text-brand-deep focus:ring-brand-deep/30">
                        <span>ผู้ปกครองคนเดียวกับของ {{ $shareFrom }} ใช้ชื่อ ข้อมูล และลายเซ็นเดียวกัน</span>
                    </label>
                @endif

                @if ($shared)
                    <p class="text-[14px] leading-relaxed text-ink">{{ $race->consentGuardianText('ผู้ปกครองคนเดียวกับของ '.$shareFrom, $athleteName) }}</p>
                @else
                    <div class="grid gap-3 sm:grid-cols-[1.4fr_1fr]">
                        <div>
                            <label for="{{ $id }}-gname" class="text-[14px] font-medium text-ink">ชื่อ–นามสกุลผู้ปกครอง</label>
                            <input id="{{ $id }}-gname" type="text" wire:model.blur="{{ $prefix }}.guardian_name" autocomplete="name"
                                   class="mt-1.5 min-h-[48px] w-full rounded-2xl border-line bg-white/80 text-[15px]">
                            @error($prefix.'.guardian_name') <p class="field-error">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="{{ $id }}-grel" class="text-[14px] font-medium text-ink">ความเกี่ยวข้องกับผู้แข่ง</label>
                            <select id="{{ $id }}-grel" wire:model="{{ $prefix }}.guardian_relationship" class="mt-1.5 min-h-[48px] w-full rounded-2xl border-line bg-white/80 text-[15px]">
                                <option value="">เลือก</option>
                                @foreach (\App\Models\RaceConsent::RELATIONSHIPS as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            @error($prefix.'.guardian_relationship') <p class="field-error">{{ $message }}</p> @enderror
                        </div>
                        <div class="sm:col-span-2 sm:max-w-xs">
                            <label for="{{ $id }}-gphone" class="text-[14px] font-medium text-ink">เบอร์มือถือผู้ปกครอง</label>
                            <input id="{{ $id }}-gphone" type="tel" inputmode="numeric" wire:model.blur="{{ $prefix }}.guardian_phone" autocomplete="tel" placeholder="0812345678"
                                   class="mt-1.5 min-h-[48px] w-full rounded-2xl border-line bg-white/80 text-[15px]">
                            @error($prefix.'.guardian_phone') <p class="field-error">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    {{-- ย่อหน้าผู้ปกครอง เติมชื่อตามที่พิมพ์ทันที --}}
                    <p class="text-[14px] leading-relaxed text-ink"
                       x-data="{ name: $wire.entangle(@js($prefix.'.guardian_name')), text: @js($race->consentGuardianText('__GUARDIAN__', $athleteName)) }"
                       x-text="text.replace('__GUARDIAN__', (name || '').trim() || '……………………')">{{ $race->consentGuardianText($form['guardian_name'] ?? null, $athleteName) }}</p>

                    <div>
                        <label class="flex cursor-pointer items-start gap-3 text-[14.5px] leading-relaxed text-ink">
                            <input type="checkbox" wire:model="{{ $prefix }}.guardian_agree" class="mt-1 h-5 w-5 shrink-0 rounded border-line text-brand-deep focus:ring-brand-deep/30">
                            <span>{{ $race->consent_guardian_statement }}</span>
                        </label>
                        @error($prefix.'.guardian_agree') <p class="field-error">{{ $message }}</p> @enderror
                    </div>

                    @include('race.partials.signature-pad', ['model' => $prefix.'.guardian_signature', 'label' => 'ลงชื่อผู้ใช้อำนาจปกครองหรือผู้แทนโดยชอบธรรม', 'typeFrom' => $prefix.'.guardian_name'])
                @endif
            </fieldset>
        @endif

        <p class="flex items-start gap-2 text-[12.5px] leading-relaxed text-muted">
            @svg('lucide-clock', 'mt-0.5 h-3.5 w-3.5 shrink-0')
            วันที่และเวลาลงนามบันทึกอัตโนมัติเมื่อกดยืนยัน พร้อมเลขอ้างอิงของแบบ เปิดดูและพิมพ์แบบที่เซ็นแล้วได้จากหน้าใบสมัคร
        </p>
    </div>
</article>
