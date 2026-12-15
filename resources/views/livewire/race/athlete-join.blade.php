<div>
    @php($me = $this->athlete)
    @php($e = $me->entry)
    @php($race = $e->race)
    @php($by = $e->user?->displayName() ?? 'ผู้สมัคร')

    <section class="race-night text-white">
        <div class="mx-auto max-w-3xl px-4 pb-8 pt-10 sm:px-6">
            <p class="race-kicker text-brand-light">{{ $race->title() }}</p>
            <h1 class="mt-2 font-display text-[28px] font-extrabold heading-th sm:text-[32px]">{{ $by }} สมัครแข่งให้คุณ</h1>
            <p class="mt-2 text-[15px] text-white/75">ประเภท {{ $e->category->name }}{{ $race->event_starts_at ? ' · '.\App\Support\ThaiDate::long($race->event_starts_at) : '' }}{{ $race->venue_name ? ' · '.$race->venue_name : '' }}</p>

            <div class="mt-6 rounded-2xl border border-white/10 bg-white/[0.04] p-4">
                <p class="text-[12.5px] font-semibold uppercase tracking-[0.14em] text-white/50">{{ $e->category->isTeam() ? 'รายชื่อทีม' : 'ผู้แข่ง' }}{{ $e->team_name ? ' · '.$e->team_name : '' }}</p>
                <ul class="mt-3 space-y-2">
                    @foreach ($e->athletes->sortBy('position') as $a)
                        <li class="flex items-center gap-3">
                            <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full {{ $a->id === $me->id ? 'bg-accent text-ink' : 'bg-white/10 text-white/80' }} font-display text-[13px] font-bold">{{ $a->position }}</span>
                            <span class="min-w-0 flex-1 truncate text-[15px] {{ $a->id === $me->id ? 'font-semibold text-white' : 'text-white/80' }}">{{ $a->fullName() }}</span>
                            @if ($a->id === $me->id)
                                <span class="chip shrink-0 bg-accent/15 px-2.5 py-1 text-[12px] text-accent-light">ที่นั่งของคุณ</span>
                            @elseif ($race->consentEnabled() ? $a->hasValidConsent($e) : $a->hasConfirmed())
                                <span class="chip shrink-0 bg-emerald-400/15 px-2.5 py-1 text-[12px] text-emerald-200">{{ $race->consentEnabled() ? 'เซ็นแล้ว' : 'ยืนยันแล้ว' }}</span>
                            @else
                                <span class="chip shrink-0 bg-white/10 px-2.5 py-1 text-[12px] text-white/60">{{ $race->consentEnabled() ? 'รอเซ็น' : 'รอยืนยัน' }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    <div class="mx-auto max-w-3xl space-y-5 px-4 py-8 sm:px-6">
        @if (! $this->usable())
            <div class="card p-6 text-center">
                <p class="font-display text-[18px] font-bold text-ink">ลิงก์นี้ใช้ไม่ได้แล้ว</p>
                <p class="mt-1 text-[14.5px] text-muted">ใบสมัครอาจถูกยกเลิก หมดเวลาชำระ หรือที่นั่งนี้ถูกยืนยันด้วยบัญชีอื่นแล้ว ติดต่อ {{ $by }} หรือทีมงาน</p>
            </div>
        @elseif (($blocker = $this->blocker()) && $blocker['reason'] === 'owner' && ($this->alreadySigned() || $this->inPersonUrl()))
            {{-- ผู้สมัครเปิดลิงก์ของคู่บนเครื่องตัวเอง: ให้คู่เซ็นบนเครื่องนี้ได้เลย ไม่ต้องออกจากบัญชี --}}
            @php($done = $this->alreadySigned())
            <div class="card overflow-hidden">
                <div class="flex items-start gap-4 p-5 sm:p-6">
                    <span class="grid h-11 w-11 shrink-0 place-items-center rounded-full {{ $done ? 'bg-emerald-50 text-emerald-700' : 'bg-mist text-brand-deep' }}">@svg($done ? 'lucide-signature' : 'lucide-smartphone', 'h-5 w-5')</span>
                    <div class="min-w-0">
                        <h2 class="font-display text-[19px] font-extrabold leading-snug text-ink">{{ $done ? $me->first_name.' เซ็นแล้ว' : 'ให้ '.$me->first_name.' เซ็นบนเครื่องนี้' }}</h2>
                        <p class="mt-1.5 text-[14.5px] leading-relaxed text-muted">
                            @if ($done)
                                {{ $me->fullName() }} {{ ($signed = $me->currentConsent()) ? 'เซ็นแล้ว ('.$signed->methodLabel().')' : 'ยืนยันแล้ว' }} ไม่ต้องทำอะไรเพิ่ม
                            @else
                                ลิงก์นี้สำหรับ {{ $me->fullName() }} ถ้าอยู่ด้วยกันตอนนี้ ส่งเครื่องให้ {{ $me->first_name }} อ่านและเซ็นเองได้เลย ไม่ต้องมีบัญชี ไม่ต้องออกจากบัญชีของคุณ
                            @endif
                        </p>
                    </div>
                </div>
                <div class="space-y-3 border-t border-line bg-mist/40 p-5 sm:p-6">
                    @if ($done)
                        <a href="{{ route('race.entry', $e->reference) }}" wire:navigate class="race-cta w-full sm:w-auto">กลับไปหน้าใบสมัคร @svg('lucide-arrow-right', 'h-4 w-4')</a>
                    @else
                        <a href="{{ $this->inPersonUrl() }}" class="race-cta w-full sm:w-auto">@svg('lucide-smartphone', 'h-4 w-4') ให้ {{ $me->first_name }} เซ็นบนเครื่องนี้</a>
                        <a href="{{ route('race.entry', $e->reference) }}" wire:navigate class="flex items-center gap-1.5 text-[14px] font-semibold text-brand-deep hover:underline">
                            หรือส่งลิงก์ให้ {{ $me->first_name }} เปิดบนมือถือของตัวเอง @svg('lucide-chevron-right', 'h-4 w-4')
                        </a>
                    @endif
                </div>
            </div>
        @elseif ($blocker)
            {{-- บัญชีที่เข้าสู่ระบบอยู่ไม่ใช่ของเจ้าของที่นั่งนี้ บอกก่อนกรอก พร้อมทางไปต่อ --}}
            <div class="card overflow-hidden">
                <div class="flex items-start gap-4 p-5 sm:p-6">
                    <span class="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-accent-light text-accent-ink">@svg('lucide-user-round-x', 'h-5 w-5')</span>
                    <div class="min-w-0">
                        <h2 class="font-display text-[19px] font-extrabold leading-snug text-ink">หน้านี้สำหรับ {{ $me->fullName() }}</h2>
                        <p class="mt-1.5 text-[14.5px] leading-relaxed text-muted">
                            ตอนนี้เข้าสู่ระบบด้วยบัญชีของ <span class="font-semibold text-ink">{{ $blocker['account'] }}</span>
                            @switch($blocker['reason'])
                                @case('owner') ซึ่งเป็นผู้สมัครใบนี้ @break
                                @case('teammate') ซึ่งเป็นผู้แข่งอีกคนในใบนี้ @break
                                @default ซึ่งลงแข่ง{{ $e->category->isTeam() ? 'ประเภทคู่' : 'ประเภทเดี่ยว' }}ไว้แล้วในใบสมัคร {{ $blocker['reference'] }} (ลงได้อย่างละหนึ่งใบ: เดี่ยวหนึ่ง คู่หนึ่ง)
                            @endswitch
                            {{ $race->consentEnabled() ? 'ผู้แข่งแต่ละคนต้องเซ็นแบบยินยอมด้วยบัญชีของตัวเอง' : 'ผู้แข่งแต่ละคนต้องยืนยันด้วยบัญชีของตัวเอง' }}
                        </p>
                    </div>
                </div>
                <div class="space-y-3 border-t border-line bg-mist/40 p-5 sm:p-6">
                    <button type="button" wire:click="switchAccount" wire:loading.attr="disabled" class="race-cta w-full sm:w-auto">
                        @svg('lucide-repeat', 'h-4 w-4') ให้ {{ $me->first_name }} {{ $race->consentEnabled() ? 'เซ็น' : 'ยืนยัน' }}บนเครื่องนี้
                    </button>
                    <p class="text-[13.5px] leading-relaxed text-muted">
                        ระบบจะออกจากบัญชีของ {{ $blocker['account'] }} แล้วให้ {{ $me->first_name }} เข้าสู่ระบบหรือสร้างบัญชีของตัวเอง เสร็จแล้วกลับมาที่หน้านี้
                        @if ($blocker['reason'] === 'owner' && $e->isPending())
                            พอ {{ $me->first_name }} {{ $race->consentEnabled() ? 'เซ็น' : 'ยืนยัน' }}แล้ว เข้าสู่ระบบด้วยบัญชีของคุณอีกครั้งเพื่อชำระเงิน
                        @endif
                    </p>
                    @if ($blocker['reason'] !== 'other_entry' && $e->isVisibleTo(auth()->user()))
                        <a href="{{ route('race.entry', $e->reference) }}" wire:navigate class="inline-flex items-center gap-1.5 text-[14px] font-semibold text-brand-deep hover:underline">
                            หรือส่งลิงก์ให้ {{ $me->first_name }} เปิดบนมือถือของตัวเอง @svg('lucide-chevron-right', 'h-4 w-4')
                        </a>
                    @endif
                </div>
            </div>
        @elseif ($this->alreadySigned())
            {{-- เซ็นแล้วบนเครื่องของผู้สมัคร: ผูกที่นั่งกับบัญชีนี้อย่างเดียว ไม่ต้องเซ็นซ้ำ --}}
            @php($signed = $me->currentConsent())
            @if ($error)
                <div class="flex items-start gap-2.5 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-[14.5px] text-red-800" role="alert">@svg('lucide-circle-alert', 'mt-0.5 h-5 w-5 shrink-0') <span>{{ $error }}</span></div>
            @endif
            <div class="card overflow-hidden">
                <div class="flex items-start gap-4 p-5 sm:p-6">
                    <span class="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-emerald-50 text-emerald-700">@svg('lucide-signature', 'h-5 w-5')</span>
                    <div class="min-w-0">
                        <h2 class="font-display text-[19px] font-extrabold leading-snug text-ink">คุณเซ็นแล้ว ไม่ต้องเซ็นซ้ำ</h2>
                        <p class="mt-1.5 text-[14.5px] leading-relaxed text-muted">
                            {{ $me->fullName() }} {{ $signed ? $signed->methodLabel().' เมื่อ '.\App\Support\ThaiDate::shortTime($signed->signed_at).' เลขที่ '.$signed->reference : 'ยืนยันแล้ว' }}
                            ผูกที่นั่งนี้กับบัญชี <span class="font-semibold text-ink">{{ auth()->user()->displayName() }}</span> เพื่อดูใบสมัครและ E-ticket ในบัญชีของคุณเอง และแก้ข้อมูลของตัวเองได้
                        </p>
                    </div>
                </div>
                <div class="border-t border-line bg-mist/40 p-5 sm:p-6">
                    <button type="button" wire:click="linkAccount" wire:loading.attr="disabled" class="race-cta w-full sm:w-auto">
                        @svg('lucide-link', 'h-4 w-4') ผูกกับบัญชีของฉัน
                    </button>
                </div>
            </div>
        @else
            @if ($error)
                <div class="flex items-start gap-2.5 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-[14.5px] text-red-800" role="alert">@svg('lucide-circle-alert', 'mt-0.5 h-5 w-5 shrink-0') <span>{{ $error }}</span></div>
            @endif

            <div class="flex items-start gap-3 rounded-2xl border border-brand/20 bg-brand/5 px-4 py-3 text-[14.5px] text-ink">
                @svg('lucide-shield-check', 'mt-0.5 h-5 w-5 shrink-0 text-brand-deep')
                <p>ตรวจข้อมูลที่ {{ $by }} กรอกให้ แก้ให้ตรงกับบัตรประชาชน แล้ว{{ $race->consentEnabled() ? 'อ่านกติกาและเซ็นแบบรับทราบความเสี่ยงด้วยตัวเอง' : 'ยอมรับกติกาด้วยตัวเอง' }}{{ $race->consentEnabled() && $e->isPending() ? ' เมื่อทุกคนเซ็นครบ '.$by.' จึงชำระเงินได้' : '' }} ที่นั่งนี้จะผูกกับบัญชี <span class="font-semibold">{{ auth()->user()->email }}</span> และคุณจะเห็น E-ticket ในบัญชีนี้</p>
            </div>

            <form x-on:submit.prevent="$wire.confirm().then(() => $nextTick(() => document.querySelector('.field-error')?.scrollIntoView({ behavior: 'smooth', block: 'center' })))" class="space-y-5">
                <section class="card p-5 sm:p-6">
                    @include('race.partials.athlete-form', ['prefix' => 'form', 'sizes' => $race->shirtOptions(), 'own' => true])
                    <div class="mt-5">
                        @include('race.partials.athlete-photo', ['model' => 'photo', 'upload' => $photo, 'current' => $dropPhoto ? null : $this->athlete->photoUrl(), 'remove' => 'removePhoto'])
                    </div>
                </section>

                @if ($race->consentEnabled())
                    @include('race.partials.rules-read', ['acceptLabel' => 'ฉันอ่านและยอมรับกติกาการแข่งขันและนโยบายการยกเลิกและคืนเงิน และรับรองตามข้อรับรองของผู้แข่ง'])

                    <div class="pt-2">
                        <h2 class="font-display text-[20px] font-extrabold leading-snug text-ink">แบบรับทราบความเสี่ยงและยืนยันเข้าร่วมการแข่งขัน</h2>
                        <p class="mt-1 text-[14.5px] text-muted">อ่านให้จบ ติ๊กยอมรับ แล้วเซ็นชื่อของคุณ{{ $this->consentRequirement() === \App\Models\RaceConsent::SELF_GUARDIAN ? ' คุณอายุยังไม่ถึง 20 ปี ผู้ปกครองต้องเซ็นร่วมด้วย' : '' }}</p>
                    </div>
                    @include('race.partials.consent-sign', [
                        'prefix' => 'consent',
                        'requirement' => $this->consentRequirement(),
                        'athleteName' => $this->formName(),
                        'categoryName' => $e->category->name,
                        'form' => $consent,
                    ])
                @else
                <section class="card space-y-4 p-5" x-data="{ rules: false, waiver: false }">
                    <div>
                        <label class="flex cursor-pointer items-start gap-3 text-[14.5px] leading-relaxed text-ink">
                            <input type="checkbox" wire:model="acceptRules" class="mt-0.5 h-5 w-5 shrink-0 rounded border-line text-brand-deep focus:ring-brand-deep/30">
                            <span>ฉันอ่านและยอมรับ<button type="button" @click="rules = ! rules" class="font-semibold text-brand-deep underline">กติกาการแข่งขัน (ฉบับที่ {{ $race->rules_version }})</button></span>
                        </label>
                        @error('acceptRules') <p class="field-error">{{ $message }}</p> @enderror
                        <div x-show="rules" x-cloak class="mt-3 max-h-80 overflow-y-auto rounded-2xl bg-mist/60 p-4"><div class="race-prose text-[14px]">{!! $race->rulesHtml() !!}</div></div>
                    </div>
                    <div>
                        <label class="flex cursor-pointer items-start gap-3 text-[14.5px] leading-relaxed text-ink">
                            <input type="checkbox" wire:model="acceptWaiver" class="mt-0.5 h-5 w-5 shrink-0 rounded border-line text-brand-deep focus:ring-brand-deep/30">
                            <span>ฉันรับรอง<button type="button" @click="waiver = ! waiver" class="font-semibold text-brand-deep underline">สุขภาพและรับทราบความเสี่ยง</button>ของการแข่งขัน</span>
                        </label>
                        @error('acceptWaiver') <p class="field-error">{{ $message }}</p> @enderror
                        <div x-show="waiver" x-cloak class="mt-3 max-h-72 overflow-y-auto rounded-2xl bg-mist/60 p-4"><div class="race-prose text-[14px]">{!! $race->waiverHtml() !!}</div></div>
                    </div>
                </section>
                @endif

                <div class="flex justify-end">
                    <button type="submit" class="race-cta" wire:loading.attr="disabled">
                        <span wire:loading.remove wire:target="confirm">{{ $race->consentEnabled() ? 'ยืนยันข้อมูลและเซ็น' : 'ยืนยันการลงแข่ง' }}</span>
                        <span wire:loading wire:target="confirm">กำลังบันทึก…</span>
                    </button>
                </div>
            </form>
        @endif
    </div>
</div>
