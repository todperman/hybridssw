<div>
    @php($race = $this->race)
    @php($category = $this->category)
    @php($open = $race->isOpen())
    {{-- ขั้นที่ 1 วางบัตรผ่านสามใบเรียงกันจึงกว้างกว่า ขั้นกรอกข้อมูลแคบลงให้อ่านง่าย --}}
    @php($width = $step === 1 && $open ? 'max-w-5xl' : 'max-w-3xl')

    {{-- หัวหน้า + ขั้นตอน --}}
    <section class="race-night text-white">
        <div class="mx-auto {{ $width }} px-4 pb-8 pt-8 sm:px-6">
            <a href="{{ $race->url() }}" class="inline-flex items-center gap-1.5 text-[13.5px] text-white/70 hover:text-white">@svg('lucide-arrow-left', 'h-4 w-4') {{ $race->title() }}</a>
            <h1 class="mt-3 font-display text-[28px] font-extrabold heading-th sm:text-[34px]">สมัครแข่ง</h1>

            <ol class="mt-6 grid grid-cols-3 gap-2" aria-label="ขั้นตอน">
                @foreach ([1 => 'ประเภท', 2 => 'ผู้แข่ง', 3 => 'ยืนยันและชำระ'] as $n => $label)
                    <li>
                        <button type="button" @if ($n < $step) wire:click="back({{ $n }})" @else disabled @endif
                                class="w-full text-start {{ $n < $step ? 'cursor-pointer' : 'cursor-default' }}">
                            <span class="block h-1.5 rounded-full {{ $n <= $step ? 'bg-accent' : 'bg-white/15' }}"></span>
                            <span class="mt-2 flex items-center gap-1.5 text-[13px] {{ $n === $step ? 'font-semibold text-white' : 'text-white/60' }}">
                                <span class="font-display">{{ $n }}</span> {{ $label }}
                                @if ($n < $step) @svg('lucide-check', 'h-3.5 w-3.5 text-accent') @endif
                            </span>
                        </button>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    <div class="mx-auto {{ $width }} px-4 py-8 sm:px-6">
        @if (! $open)
            <div class="card p-6 text-center">
                <p class="font-display text-[18px] font-bold text-ink">{{ $race->stateLabel() }}</p>
                <p class="mt-1 text-[14.5px] text-muted">ตอนนี้ยังสมัครงานนี้ไม่ได้</p>
                <a href="{{ $race->url() }}" class="btn-ghost mt-4">กลับหน้างานแข่ง</a>
            </div>
        @else
            @if ($error)
                <div class="mb-5 flex items-start gap-2.5 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-[14.5px] text-red-800" role="alert">
                    @svg('lucide-circle-alert', 'mt-0.5 h-5 w-5 shrink-0') <span>{{ $error }}</span>
                </div>
            @endif

            {{-- มาจาก QR หรือลิงก์บนบัตรโค้ด: บอกตั้งแต่ขั้นแรกว่าโค้ดใช้ได้ไหม --}}
            @if ($step === 1 && ($link = $this->linkCoupon))
                <div @class([
                    'mb-6 flex items-start gap-3 rounded-2xl border px-4 py-3.5 text-[14.5px]',
                    'border-emerald-200 bg-emerald-50/80 text-emerald-900' => $link['ok'],
                    'border-amber-200 bg-amber-50/80 text-amber-900' => ! $link['ok'],
                ]) role="status">
                    @svg($link['ok'] ? 'lucide-ticket-check' : 'lucide-ticket-x', 'mt-0.5 h-5 w-5 shrink-0')
                    <div class="min-w-0">
                        <p class="font-semibold">โค้ด <span class="font-mono tracking-wide">{{ $link['code'] }}</span></p>
                        <p class="mt-0.5">{{ $link['text'] }}</p>
                    </div>
                    <button type="button" wire:click="removeCoupon" class="ms-auto shrink-0 text-[13.5px] font-medium underline">ไม่ใช้โค้ด</button>
                </div>
            @endif

            {{-- ใบที่สมัครไว้แต่ยังไม่เสร็จ: สมัครใบใหม่ต่อได้ แต่บอกให้รู้ว่ายังมีใบรอเซ็นหรือรอชำระ --}}
            @if ($step === 1 && $this->unpaidEntries->isNotEmpty())
                <div class="mb-6 rounded-2xl border border-amber-200 bg-amber-50/80 px-4 py-3.5">
                    <p class="flex items-center gap-2 text-[14.5px] font-semibold text-amber-900">
                        @svg('lucide-clock', 'h-4.5 w-4.5 shrink-0')
                        คุณมีใบสมัครที่ยังไม่เสร็จ {{ $this->unpaidEntries->count() }} ใบ สมัครใบใหม่ต่อได้เลย
                    </p>
                    <ul class="mt-2.5 space-y-1.5">
                        @foreach ($this->unpaidEntries as $u)
                            <li>
                                <a href="{{ route('race.entry', $u->reference) }}" class="flex flex-wrap items-center gap-x-2 gap-y-0.5 rounded-xl bg-white px-3 py-2 text-[14px] ring-1 ring-amber-200/70 transition hover:ring-amber-300">
                                    <span class="font-semibold text-ink">{{ $u->reference }}</span>
                                    <span class="text-muted">{{ $u->category->name }} · {{ $u->athletes->sortBy('position')->map->fullName()->implode(', ') }}</span>
                                    <span class="ms-auto text-[13px] font-semibold text-amber-800">{{ $u->awaitingConsent() ? 'รอเซ็นแบบยินยอม' : 'รอชำระ' }} · ถึง {{ \App\Support\ThaiDate::shortTime($u->hold_expires_at) }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            {{-- ขั้นที่ 1: ประเภท --}}
            @if ($step === 1)
                <h2 class="font-display text-[20px] font-extrabold text-ink">เลือกประเภทการแข่ง</h2>
                <p class="mt-1 text-[14.5px] text-muted">สมัครให้ตัวเองหรือให้คนอื่นก็ได้ · ราคาต่อคน ประเภทคู่ชำระรวมทั้งทีมครั้งเดียว</p>

                <div class="mt-6">
                    @include('race.partials.passes', [
                        'mode' => 'choose',
                        'state' => 'open',
                        'cards' => $this->categories->map(fn ($c) => ['category' => $c, 'price' => $c->currentPrice(), 'remaining' => $c->spotsLeft()]),
                    ])
                </div>
            @endif

            {{-- ขั้นที่ 2: ข้อมูลผู้แข่ง --}}
            @if ($step === 2 && $category)
                @php($guardian = $this->guardianMode())
                @php($self = $this->registrantRaces())
                @php($team = $category->isTeam())
                <div class="mb-5 flex items-center justify-between gap-3 rounded-2xl bg-white/80 px-4 py-3 ring-1 ring-line">
                    <div>
                        <p class="text-[12px] text-muted">ประเภทที่เลือก</p>
                        <p class="font-display text-[16px] font-bold text-ink">{{ $category->name }} <span class="text-[13px] font-medium text-muted">· {{ $category->ageLabel() }}{{ $team ? ' · ทีมละ '.$category->team_size.' คน' : '' }}</span></p>
                    </div>
                    <button type="button" wire:click="back(1)" class="text-[13.5px] font-medium text-brand-deep hover:underline">เปลี่ยน</button>
                </div>

                <form wire:submit="toConfirm" class="space-y-6">
                    {{-- ใครลงแข่ง --}}
                    @if ($guardian)
                        <div class="flex items-start gap-3 rounded-[22px] border border-accent/40 bg-accent-light/30 p-5">
                            <span class="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-accent text-ink">@svg('lucide-baby', 'h-5 w-5')</span>
                            <div class="text-[14.5px] text-ink">
                                <p class="font-display text-[16px] font-bold">ผู้ปกครองสมัครให้เด็ก</p>
                                <p class="mt-1 text-muted">กรอกข้อมูลของเด็ก{{ $team ? 'ทั้ง 2 คน' : '' }} ({{ $category->ageLabel() }} ณ วันแข่ง) คุณยอมรับกติกาและรับรองสุขภาพแทนในขั้นถัดไป E-ticket อยู่ในบัญชีของคุณ อีเมลและเบอร์ของเด็กไม่บังคับ</p>
                            </div>
                        </div>
                    @else
                        <fieldset>
                            <legend class="mb-2.5 font-display text-[16px] font-bold text-ink">ใครลงแข่ง</legend>
                            <div class="grid gap-3 sm:grid-cols-2">
                                @foreach ([true, false] as $option)
                                    @php($disabled = $option && $this->alreadyRacing)
                                    <button type="button" wire:click="setForMe({{ $option ? 'true' : 'false' }})" @disabled($disabled)
                                            aria-pressed="{{ $forMe === $option && ! $disabled ? 'true' : 'false' }}"
                                            class="flex items-start gap-3 rounded-[22px] border-2 p-4 text-start transition disabled:cursor-not-allowed disabled:opacity-55 {{ ($option ? $self : ! $self) ? 'border-brand-deep bg-brand-light/10' : 'border-line bg-white/80 hover:border-brand/50' }}">
                                        <span class="mt-0.5 grid h-5 w-5 shrink-0 place-items-center rounded-full border-2 {{ ($option ? $self : ! $self) ? 'border-brand-deep' : 'border-line' }}">
                                            @if ($option ? $self : ! $self)<span class="h-2.5 w-2.5 rounded-full bg-brand-deep"></span>@endif
                                        </span>
                                        <span>
                                            <span class="block font-semibold text-ink">{{ $option ? ($team ? 'ฉันเป็นหนึ่งในทีม' : 'ฉันลงแข่งเอง') : ($team ? 'สมัครให้ทั้งทีม (ฉันไม่ได้ลงแข่ง)' : 'สมัครให้คนอื่น') }}</span>
                                            <span class="mt-0.5 block text-[13px] text-muted">
                                                @if ($disabled)
                                                    คุณลง{{ $team ? 'คู่' : 'เดี่ยว' }}ไว้แล้วในใบ {{ $this->alreadyRacing->reference }} ลงได้อย่างละหนึ่งใบ
                                                @elseif ($option)
                                                    {{ $team ? 'คุณเป็นคนที่ 1 กรอกข้อมูลคู่เป็นคนที่ 2' : 'ใช้ข้อมูลจากบัญชีของคุณ' }}
                                                @else
                                                    เพื่อน ครอบครัว หรือลูกทีม ผู้แข่งได้ลิงก์ไปยืนยันเองทางอีเมล
                                                @endif
                                            </span>
                                        </span>
                                    </button>
                                @endforeach
                            </div>
                        </fieldset>
                    @endif

                    @if ($team)
                        <div class="card p-5 sm:p-6">
                            <div class="field">
                                <input wire:model.blur="teamName" id="teamName" type="text" maxlength="40" placeholder=" " class="peer field-input">
                                <label for="teamName" class="field-label">ชื่อทีม (ไม่บังคับ · แสดงคู่กับรายชื่อในผลการแข่ง)</label>
                                @error('teamName') <p class="field-error">{{ $message }}</p> @enderror
                            </div>
                        </div>
                    @endif

                    @foreach (range(0, $category->team_size - 1) as $i)
                        @php($isSelf = $self && $i === 0)
                        <section class="card overflow-hidden" wire:key="athlete-{{ $i }}-{{ $isSelf ? 'me' : 'other' }}">
                            <div class="card-head flex flex-wrap items-center justify-between gap-2">
                                <h2 class="flex items-center gap-2.5 font-display text-[17px] font-bold">
                                    <span class="grid h-7 w-7 place-items-center rounded-full bg-[#041c28] font-display text-[13px] text-white">{{ $i + 1 }}</span>
                                    <span class="text-grad">{{ $team ? 'ผู้แข่งคนที่ '.($i + 1) : 'ข้อมูลผู้แข่ง' }}{{ $isSelf ? ' · คุณ' : ($guardian ? ' · เด็ก' : '') }}</span>
                                </h2>
                                @if ($guardian)
                                    <span class="chip bg-accent-light/60 text-ink">ผู้ปกครองยืนยันแทน</span>
                                @elseif (! $isSelf)
                                    <span class="chip bg-mist text-muted">@svg('lucide-mail', 'h-3.5 w-3.5') {{ $race->consentEnabled() ? 'ได้ลิงก์ทางอีเมลเพื่ออ่านและเซ็นแบบยินยอมเอง' : 'ได้ลิงก์ยืนยันทางอีเมลหลังชำระ' }}</span>
                                @endif
                            </div>
                            <div class="p-5 sm:p-6">
                                @include('race.partials.athlete-form', ['prefix' => 'athletes.'.$i, 'sizes' => $race->shirtOptions(), 'own' => $isSelf, 'minor' => $guardian])
                                <div class="mt-5">
                                    @include('race.partials.athlete-photo', ['model' => 'photos.'.$i, 'upload' => $photos[$i] ?? null, 'current' => null, 'remove' => 'removePhoto('.$i.')'])
                                </div>
                            </div>
                        </section>
                    @endforeach

                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-between">
                        <button type="button" wire:click="back(1)" class="btn-ghost">ย้อนกลับ</button>
                        <button type="submit" class="race-cta" wire:loading.attr="disabled">
                            <span wire:loading.remove wire:target="toConfirm">ถัดไป: ตรวจและยืนยัน</span>
                            <span wire:loading wire:target="toConfirm">กำลังตรวจ…</span>
                        </button>
                    </div>
                </form>
            @endif

            {{-- ขั้นที่ 3: ยืนยัน --}}
            @if ($step === 3 && $category)
                @php($q = $this->quote)
                <div class="space-y-5">
                    <section class="card overflow-hidden">
                        <div class="card-head flex items-center justify-between">
                            <h2 class="font-display text-[17px] font-bold text-grad">สรุปใบสมัคร</h2>
                            <button type="button" wire:click="back(2)" class="text-[13.5px] font-medium text-brand-deep hover:underline">แก้ไข</button>
                        </div>
                        <dl class="divide-y divide-line text-[14.5px]">
                            <div class="flex justify-between gap-4 px-5 py-3"><dt class="text-muted">ประเภท</dt><dd class="font-semibold text-ink">{{ $category->name }}</dd></div>
                            @if ($category->isTeam() && filled($teamName))
                                <div class="flex justify-between gap-4 px-5 py-3"><dt class="text-muted">ชื่อทีม</dt><dd class="font-semibold text-ink">{{ $teamName }}</dd></div>
                            @endif
                            @foreach (array_slice($athletes, 0, $category->team_size) as $i => $a)
                                @php($isSelf = $this->registrantRaces() && $i === 0)
                                <div class="flex justify-between gap-4 px-5 py-3">
                                    <dt class="text-muted">{{ $category->isTeam() ? 'ผู้แข่งคนที่ '.($i + 1) : 'ผู้แข่ง' }}</dt>
                                    <dd class="text-end">
                                        @php($thumb = \App\Support\RaceAthletePhoto::previewUrl($photos[$i] ?? null))
                                        @if ($thumb)<img src="{{ $thumb }}" alt="" class="mb-1.5 ms-auto h-11 w-11 rounded-full object-cover ring-2 ring-white">@endif
                                        <span class="font-semibold text-ink">{{ $a['first_name'] }} {{ $a['last_name'] }}</span>
                                        @if ($isSelf)<span class="chip ms-1 bg-mist text-muted">คุณ</span>@endif
                                        <span class="block text-[13px] text-muted">{{ $a['gender'] === 'male' ? 'ชาย' : 'หญิง' }}{{ filled($a['run_5k_minutes']) ? ' · 5 กม. '.$a['run_5k_minutes'].' นาที' : '' }}{{ $race->givesShirt() ? ' · เสื้อ '.$a['shirt_size'] : '' }}{{ filled($a['email']) ? ' · '.$a['email'] : '' }}</span>
                                        @if (! $isSelf && ! $this->guardianMode())
                                            <span class="mt-0.5 block text-[12.5px] text-brand-deep">{{ $race->consentEnabled() ? 'ได้ลิงก์ทางอีเมลทันที เพื่ออ่านและเซ็นแบบยินยอมเอง' : 'ได้ลิงก์ยืนยันข้อมูลและยอมรับกติกาเองหลังชำระ' }}</span>
                                        @endif
                                    </dd>
                                </div>
                            @endforeach
                            <div class="flex justify-between gap-4 px-5 py-3">
                                <dt class="text-muted">{{ $this->guardianMode() ? 'ผู้ปกครอง (ผู้สมัคร)' : 'ผู้สมัครและผู้ชำระ' }}</dt>
                                <dd class="text-end text-ink">{{ auth()->user()->displayName() }}<span class="block text-[13px] text-muted">{{ auth()->user()->email }}</span></dd>
                            </div>
                            @if ($ageGroup = $this->ageGroupPreview())
                                <div class="flex justify-between gap-4 px-5 py-3">
                                    <dt class="text-muted">กลุ่มอายุ (จัดอันดับ)</dt>
                                    <dd class="text-end font-semibold text-ink">{{ $ageGroup }}</dd>
                                </div>
                            @endif
                            @if ($race->event_starts_at)
                                <div class="flex justify-between gap-4 px-5 py-3"><dt class="text-muted">วันแข่ง</dt><dd class="text-end text-ink">{{ \App\Support\ThaiDate::long($race->event_starts_at) }}{{ $race->venue_name ? ' · '.$race->venue_name : '' }}</dd></div>
                            @endif
                            @if ($category && ($window = $race->startWindowLabel($category)))
                                <div class="flex justify-between gap-4 px-5 py-3">
                                    <dt class="text-muted">ช่วงปล่อยตัว (ประมาณ)</dt>
                                    <dd class="text-end font-semibold text-ink">{{ $window }}@if ($race->scheduleNote())<span class="block max-w-[18rem] text-[12.5px] font-normal text-muted">{{ $race->scheduleNote() }}</span>@endif</dd>
                                </div>
                            @endif
                        </dl>
                    </section>

                    <section class="card p-5">
                        {{-- ประเภทฟรี (เช่น เด็ก) ไม่ต้องมีช่องโค้ดส่วนลด --}}
                        @if ($q['base'] > 0)
                        <form wire:submit="applyCoupon" class="flex gap-2">
                            <label for="coupon" class="sr-only">โค้ดส่วนลด</label>
                            <input id="coupon" wire:model="couponCode" type="text" placeholder="โค้ดส่วนลด (ถ้ามี)" @disabled($appliedCoupon)
                                   class="min-h-[48px] flex-1 rounded-2xl border-line bg-white/70 uppercase placeholder:normal-case">
                            @if ($appliedCoupon)
                                <button type="button" wire:click="removeCoupon" class="btn-ghost">เอาออก</button>
                            @else
                                <button type="submit" class="btn-ghost">ใช้โค้ด</button>
                            @endif
                        </form>
                        @if ($couponError)<p class="field-error">{{ $couponError }}</p>@endif
                        @endif

                        <dl class="{{ $q['base'] > 0 ? 'mt-4' : '' }} space-y-2 text-[14.5px]">
                            <div class="flex justify-between gap-3">
                                <dt class="text-muted">ค่าสมัคร{{ $q['tier'] ? ' ('.$q['tier'].')' : '' }}{{ $category->isTeam() && $q['base'] > 0 ? ' · ทีม '.$category->team_size.' คน (คนละ ฿'.number_format($category->perPerson($q['base'])).')' : '' }}</dt>
                                <dd class="text-end text-ink">
                                    @if ($q['was'])<span class="me-1.5 text-muted line-through">฿{{ number_format($q['was'], 2) }}</span>@endif
                                    {{ $q['base'] > 0 ? '฿'.number_format($q['base'], 2) : 'ฟรี' }}
                                </dd>
                            </div>
                            @if ($q['discount'] > 0)
                                <div class="flex justify-between text-emerald-700"><dt>ส่วนลด {{ $appliedCoupon }}</dt><dd>−฿{{ number_format($q['discount'], 2) }}</dd></div>
                            @endif
                            <div class="flex items-baseline justify-between border-t border-line pt-3"><dt class="font-semibold text-ink">ยอดชำระ</dt><dd class="font-display text-[28px] font-extrabold text-ink">{{ $q['amount'] > 0 ? '฿'.number_format($q['amount'], 2) : 'ฟรี' }}</dd></div>
                        </dl>
                    </section>

                    @if ($race->consentEnabled())
                        @include('livewire.race.partials.registration-consent', ['q' => $q])
                    @else
                    <section class="card space-y-4 p-5" x-data="{ rules: false, waiver: false }">
                        <div>
                            <label class="flex cursor-pointer items-start gap-3 text-[14.5px] leading-relaxed text-ink">
                                <input type="checkbox" wire:model="acceptRules" class="mt-0.5 h-5 w-5 shrink-0 rounded border-line text-brand-deep focus:ring-brand-deep/30">
                                <span>ฉันอ่านและยอมรับ<button type="button" @click="rules = ! rules" class="font-semibold text-brand-deep underline">กติกาการแข่งขัน (ฉบับที่ {{ $race->rules_version }})</button> รวมถึง<button type="button" @click="rules = ! rules" class="font-semibold text-brand-deep underline">นโยบายการยกเลิกและคืนเงิน</button></span>
                            </label>
                            @error('acceptRules') <p class="field-error">{{ $message }}</p> @enderror
                            <div x-show="rules" x-cloak class="mt-3 max-h-80 overflow-y-auto rounded-2xl bg-mist/60 p-4">
                                <div class="race-prose text-[14px]">{!! $race->rulesHtml() !!}</div>
                                @if (filled($race->refund_policy))
                                    <h2 class="mt-6 font-display text-[16px] font-extrabold text-ink">การยกเลิกและคืนเงิน</h2>
                                    <div class="race-prose text-[14px]">{!! $race->refundHtml() !!}</div>
                                @endif
                            </div>
                        </div>
                        @if ($this->guardianMode())
                            <div>
                                <label class="flex cursor-pointer items-start gap-3 text-[14.5px] leading-relaxed text-ink">
                                    <input type="checkbox" wire:model="acceptGuardian" class="mt-0.5 h-5 w-5 shrink-0 rounded border-line text-brand-deep focus:ring-brand-deep/30">
                                    <span>ฉันเป็นบิดา มารดา หรือผู้ปกครองตามกฎหมายของผู้แข่ง ยินยอมให้เข้าร่วมการแข่งขัน และจะอยู่ในงานตลอดการแข่ง</span>
                                </label>
                                @error('acceptGuardian') <p class="field-error">{{ $message }}</p> @enderror
                            </div>
                        @endif
                        @if ($this->registrantRaces() || $this->guardianMode())
                            <div>
                                <label class="flex cursor-pointer items-start gap-3 text-[14.5px] leading-relaxed text-ink">
                                    <input type="checkbox" wire:model="acceptWaiver" class="mt-0.5 h-5 w-5 shrink-0 rounded border-line text-brand-deep focus:ring-brand-deep/30">
                                    <span>{{ $this->guardianMode() ? 'ฉันรับรองแทนผู้แข่งเรื่อง' : 'ฉันรับรอง' }}<button type="button" @click="waiver = ! waiver" class="font-semibold text-brand-deep underline">สุขภาพและรับทราบความเสี่ยง</button>ของการแข่งขัน{{ ! $this->guardianMode() && $category->isTeam() ? ' (คู่ของฉันยืนยันของตัวเองผ่านลิงก์)' : '' }}</span>
                                </label>
                                @error('acceptWaiver') <p class="field-error">{{ $message }}</p> @enderror
                                <div x-show="waiver" x-cloak class="mt-3 max-h-72 overflow-y-auto rounded-2xl bg-mist/60 p-4">
                                    <div class="race-prose text-[14px]">{!! $race->waiverHtml() !!}</div>
                                </div>
                            </div>
                        @else
                            <p class="flex items-start gap-2.5 rounded-2xl bg-mist/60 px-4 py-3 text-[13.5px] text-muted">
                                @svg('lucide-info', 'mt-0.5 h-4 w-4 shrink-0 text-brand-deep')
                                <span>ผู้แข่งรับรองสุขภาพและยอมรับกติกาด้วยตนเองผ่านลิงก์ในอีเมลหลังชำระ ก่อนวันแข่ง คุณดูสถานะและส่งลิงก์ซ้ำได้ที่หน้าใบสมัคร</span>
                            </p>
                        @endif
                    </section>

                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <button type="button" wire:click="back(2)" class="btn-ghost">ย้อนกลับ</button>
                        <button type="button" wire:click="submit" wire:loading.attr="disabled" class="race-cta">
                            <span wire:loading.remove wire:target="submit">{{ $q['amount'] > 0 ? 'ยืนยันและไปชำระเงิน' : 'ยืนยันการสมัคร' }}</span>
                            <span wire:loading wire:target="submit">กำลังบันทึก…</span>
                        </button>
                    </div>
                    @if ($q['amount'] > 0)
                        <p class="text-center text-[13px] text-muted">ระบบจะกันที่ไว้ให้ {{ $race->hold_minutes }} นาทีระหว่างชำระเงิน</p>
                    @endif
                    @endif
                </div>
            @endif
        @endif
    </div>
</div>
