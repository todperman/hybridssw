<div>
    @php($e = $this->entry)
    @php($race = $e->race)
    @php($pending = $e->status === \App\Enums\RaceEntryStatus::PendingPayment && $e->hold_expires_at?->isFuture())
    @php($payer = $this->isPayer())
    @php($live = in_array($e->status, [\App\Enums\RaceEntryStatus::PendingPayment, \App\Enums\RaceEntryStatus::Confirmed], true))
    @php($consentOn = $race->consentEnabled())
    @php($waiting = $pending && $consentOn && $e->awaitingConsent())

    <section class="race-night text-white">
        <div class="mx-auto max-w-3xl px-4 pb-8 pt-8 sm:px-6">
            <a href="{{ route('race.my') }}" class="inline-flex items-center gap-1.5 text-[13.5px] text-white/70 hover:text-white">@svg('lucide-arrow-left', 'h-4 w-4') งานแข่งของฉัน</a>
            <div class="mt-3 flex flex-wrap items-center gap-3">
                <h1 class="font-display text-[26px] font-extrabold heading-th sm:text-[32px]">{{ $race->name }} <span class="whitespace-nowrap">ครั้งที่ {{ $race->edition }}</span></h1>
                <span @class([
                    'rounded-full px-3 py-1 text-[12.5px] font-semibold',
                    'bg-emerald-400 text-emerald-950' => $e->isConfirmed(),
                    'bg-accent text-ink' => $e->isPending(),
                    'bg-white/15 text-white' => ! $e->isConfirmed() && ! $e->isPending(),
                ])>{{ $waiting ? 'รอเซ็นแบบยินยอม' : $e->status->label() }}</span>
            </div>
            <p class="mt-1.5 text-[14.5px] text-white/70">ใบสมัคร <span class="font-mono font-semibold text-white">{{ $e->reference }}</span> · {{ $e->category->name }}{{ $e->age_group ? ' · กลุ่มอายุ '.$e->ageGroupText() : '' }}{{ $e->team_name ? ' · ทีม '.$e->team_name : '' }}</p>
            <p class="mt-1 text-[15px] font-semibold text-white">{{ $e->athleteNames() }}</p>
        </div>
    </section>

    <div class="mx-auto max-w-3xl space-y-5 px-4 py-8 sm:px-6" @if ($waiting) wire:poll.10s="refreshStatus" @elseif ($pending) wire:poll.5s="refreshStatus" @endif>
        @if ($flash)
            <div class="flex items-start gap-2.5 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-[14.5px] text-emerald-800">@svg('lucide-circle-check-big', 'mt-0.5 h-5 w-5 shrink-0') <span>{{ $flash }}</span></div>
        @endif
        @if ($error)
            <div class="flex items-start gap-2.5 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-[14.5px] text-red-800" role="alert">@svg('lucide-circle-alert', 'mt-0.5 h-5 w-5 shrink-0') <span>{{ $error }}</span></div>
        @endif

        {{-- รอผู้แข่งเซ็นแบบยินยอมให้ครบก่อน ช่องชำระเงินจึงเปิด --}}
        @if ($waiting)
            @include('livewire.race.partials.entry-consents', ['waiting' => true])

            @if ((float) $e->amount > 0)
                <section class="flex items-center justify-between gap-3 rounded-[24px] border border-dashed border-line bg-white/60 px-5 py-4 text-[14.5px]">
                    <span class="flex items-center gap-2.5 text-muted">@svg('lucide-lock', 'h-4 w-4 shrink-0') ชำระเงินได้เมื่อทุกคนเซ็นครบ</span>
                    <span class="font-display text-[18px] font-bold text-ink">฿{{ number_format((float) $e->amount, 2) }}</span>
                </section>
            @endif

            @if ($payer)
                <div class="flex flex-wrap items-center justify-between gap-2 px-1 text-[13px] text-muted">
                    <span>ไม่ต้องการใบนี้แล้ว ยกเลิกเพื่อปล่อยที่ให้คนอื่นได้ทันที</span>
                    <button type="button" wire:click="withdraw" wire:confirm="ยกเลิกใบสมัคร {{ $e->reference }}? ที่จะถูกปล่อยให้คนอื่นทันที และกู้คืนไม่ได้"
                            wire:loading.attr="disabled" wire:target="withdraw" class="font-semibold text-red-700 hover:underline disabled:opacity-60">ยกเลิกใบสมัครนี้</button>
                </div>
            @endif
        @endif

        {{-- รอชำระเงิน --}}
        @if ($pending && ! $waiting)
            <section class="card overflow-hidden">
                <div class="card-head flex items-center justify-between gap-3">
                    <h2 class="font-display text-[17px] font-bold text-grad">ชำระเงินเพื่อยืนยันที่ของคุณ</h2>
                    @include('livewire.race.partials.hold-countdown', ['until' => $e->hold_expires_at])
                </div>
                <div class="space-y-4 p-4 sm:p-5">
                    <div class="flex items-baseline justify-between">
                        <span class="text-sm text-muted">ยอดชำระ ({{ $e->priceLabel() }})</span>
                        <span class="font-display text-2xl font-bold text-ink">฿{{ number_format((float) $e->amount, 2) }}</span>
                    </div>
                    <p class="text-sm text-muted">ชำระภายใน {{ $e->hold_expires_at->isToday() ? $e->hold_expires_at->format('H:i').' น.' : \App\Support\ThaiDate::shortTime($e->hold_expires_at) }} ไม่งั้นระบบจะปล่อยที่นี้ให้คนอื่น</p>

                    @if ($this->isPayer())
                        @if ($this->omise)
                            @php($qr = $this->activeQr)
                            @php($methods = $this->omiseMethods)
                            @php($catalog = \App\Services\Payments\Omise\PaymentMethods::all())
                            @php($waiting = $this->pendingRedirect)

                            @if ($this->omise->isTestMode())
                                <p class="rounded-lg bg-accent-light px-3 py-2 text-xs font-medium text-accent-ink">โหมดทดสอบ ไม่มีการตัดเงินจริง</p>
                            @endif

                            @if ($waiting)
                                <div class="flex items-start gap-3 rounded-xl border border-accent/40 bg-accent-light/60 px-4 py-3 text-sm text-accent-ink" wire:key="waiting-{{ $waiting->id }}">
                                    <span class="mt-0.5 h-4 w-4 shrink-0 animate-spin rounded-full border-2 border-accent-ink/30 border-t-accent-ink"></span>
                                    <span>กำลังรอผลจาก {{ $waiting->methodLabel() }} ถ้ายืนยันในแอปแล้ว หน้านี้จะอัปเดตเองภายในไม่กี่วินาที ยังไม่ได้ยืนยันก็เลือกช่องทางใหม่ได้</span>
                                </div>
                            @endif

                            @if (count($methods) > 1)
                                <div class="grid grid-cols-2 gap-2 sm:grid-cols-3" role="tablist" aria-label="ช่องทางชำระเงิน">
                                    @foreach ($methods as $m => $sources)
                                        @php($meta = $catalog[$m])
                                        <button type="button" role="tab" aria-selected="{{ $method === $m ? 'true' : 'false' }}"
                                                wire:click="setMethod('{{ $m }}')" wire:key="pm-{{ $m }}"
                                                class="flex min-h-[76px] flex-col items-start justify-between gap-2 rounded-2xl border p-3 text-left transition
                                                       {{ $method === $m ? 'border-brand-dark bg-brand-light/25 ring-2 ring-brand-dark/60' : 'border-line bg-white/70 hover:bg-mist' }}">
                                            <span class="flex h-7 items-center gap-1">
                                                @foreach (array_slice($meta['logos'], 0, 3) as $logo)
                                                    <img src="{{ asset('img/payments/'.$logo) }}" alt="" class="h-7 w-auto max-w-[44px] rounded-md object-contain" loading="lazy">
                                                @endforeach
                                                @if (count($meta['logos']) > 3)
                                                    <span class="text-[11px] text-muted">+{{ count($meta['logos']) - 3 }}</span>
                                                @endif
                                            </span>
                                            <span class="block text-[13px] font-medium leading-tight text-ink">{{ $meta['label'] }}</span>
                                        </button>
                                    @endforeach
                                </div>
                            @endif

                            @if (! $error && $this->lastFailure)
                                <p class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">ครั้งก่อนไม่สำเร็จ: {{ $this->lastFailure->failure_message ?: 'กรุณาลองใหม่' }}</p>
                            @endif

                            @if ($method === 'promptpay')
                                @if ($qr)
                                    <div class="flex flex-col items-center gap-3 rounded-xl border border-line bg-white p-4 text-center">
                                        <img src="{{ $qr->payload['qr'] }}" alt="QR พร้อมเพย์ ยอด {{ number_format((float) $e->amount, 2) }} บาท สำหรับ {{ $e->reference }}" class="h-60 w-60 max-w-full" width="240" height="240">
                                        <p class="font-display text-xl font-bold text-ink">฿{{ number_format((float) $e->amount, 2) }}</p>
                                        <a href="{{ $qr->payload['qr'] }}" target="_blank" rel="noopener" download="promptpay-{{ $e->reference }}" class="btn-ghost inline-flex items-center gap-2 text-sm">
                                            @svg('lucide-download', 'h-4 w-4') บันทึกรูป QR
                                        </a>
                                        <ol class="w-full space-y-1 text-left text-[13px] text-muted">
                                            <li>1. เปิดแอปธนาคาร เลือกสแกนจ่าย</li>
                                            <li>2. สแกน QR นี้ หรือบันทึกรูปแล้วเลือกจากอัลบั้ม</li>
                                            <li>3. ชำระแล้วรอสักครู่ หน้านี้จะยืนยันใบสมัครเอง</li>
                                        </ol>
                                    </div>
                                @else
                                    <button type="button" wire:click="startPayment" wire:loading.attr="disabled" class="race-cta w-full">
                                        <span wire:loading.remove wire:target="startPayment">สร้าง QR พร้อมเพย์</span>
                                        <span wire:loading wire:target="startPayment">กำลังสร้าง QR…</span>
                                    </button>
                                @endif
                            @endif

                            @if ($method === 'card')
                                <div x-data="{
                                        busy: false,
                                        open() {
                                            this.busy = true;
                                            const go = () => {
                                                OmiseCard.configure({ publicKey: @js($this->omise->publicKey()) });
                                                OmiseCard.open({
                                                    amount: {{ $this->omise->satang($e->amount) }},
                                                    currency: 'THB',
                                                    defaultPaymentMethod: 'credit_card',
                                                    otherPaymentMethods: [],
                                                    frameLabel: @js('Package Hybrid Race '.$race->edition),
                                                    frameDescription: @js('ใบสมัคร '.$e->reference),
                                                    submitLabel: 'ชำระเงิน',
                                                    locale: 'th',
                                                    onCreateTokenSuccess: (token) => $wire.payByCard(token).finally(() => this.busy = false),
                                                    onFormClosed: () => this.busy = false,
                                                });
                                            };
                                            if (window.OmiseCard) return go();
                                            const script = document.createElement('script');
                                            script.src = 'https://cdn.omise.co/omise.js';
                                            script.onload = go;
                                            script.onerror = () => { this.busy = false; alert('โหลดหน้าชำระด้วยบัตรไม่ได้ ตรวจอินเทอร์เน็ตแล้วลองใหม่'); };
                                            document.head.appendChild(script);
                                        },
                                     }" class="space-y-3">
                                    @if ($qr)
                                        <p class="rounded-lg bg-accent-light px-3 py-2 text-sm text-accent-ink">ถ้าสแกน QR จ่ายไปแล้ว ไม่ต้องจ่ายด้วยบัตรซ้ำ รอสักครู่ให้ระบบยืนยัน</p>
                                    @endif
                                    <button type="button" @click="open()" :disabled="busy" wire:loading.attr="disabled" wire:target="payByCard" class="race-cta w-full disabled:opacity-60">
                                        <span x-show="! busy">ชำระด้วยบัตร ฿{{ number_format((float) $e->amount, 2) }}</span>
                                        <span x-show="busy" x-cloak>กำลังดำเนินการ…</span>
                                    </button>
                                    <p class="flex items-start gap-2 text-xs leading-relaxed text-muted">
                                        @svg('lucide-shield-check', 'mt-0.5 h-4 w-4 shrink-0 text-brand-deep')
                                        ข้อมูลบัตรส่งตรงถึง Omise ผู้ให้บริการชำระเงินที่ได้มาตรฐาน PCI DSS ไม่ผ่านและไม่ถูกเก็บในระบบของเรา รองรับ Visa, Mastercard และ JCB
                                    </p>
                                </div>
                            @endif

                            @if ($method === 'mobile_banking')
                                <div class="space-y-2">
                                    <p class="text-sm text-muted">เลือกธนาคาร แล้วแอปธนาคารจะเปิดขึ้นมาให้ยืนยันยอด ฿{{ number_format((float) $e->amount, 2) }}</p>
                                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                        @foreach ($methods['mobile_banking'] as $bankSource)
                                            @php($bank = \App\Services\Payments\Omise\PaymentMethods::BANKS[$bankSource])
                                            <button type="button" wire:click="payRedirect('{{ $bankSource }}')" wire:key="bank-{{ $bankSource }}" wire:loading.attr="disabled" wire:target="payRedirect"
                                                    class="flex min-h-[56px] items-center gap-3 rounded-xl border border-line bg-white/80 px-3 text-left transition hover:border-brand/50 hover:bg-mist disabled:opacity-60">
                                                <img src="{{ asset('img/payments/'.$bank['logo']) }}" alt="" class="h-9 w-9 rounded-lg object-contain">
                                                <span class="min-w-0 flex-1">
                                                    <span class="block text-sm font-medium text-ink">{{ $bank['label'] }}</span>
                                                    <span class="block text-xs text-muted">ธนาคาร{{ $bank['bank'] }}</span>
                                                </span>
                                                @svg('lucide-chevron-right', 'h-4 w-4 shrink-0 text-muted')
                                            </button>
                                        @endforeach
                                    </div>
                                </div>
                            @endif

                            @if ($method === 'rabbit_linepay')
                                <button type="button" wire:click="payRedirect('rabbit_linepay')" wire:loading.attr="disabled" wire:target="payRedirect"
                                        class="flex w-full items-center justify-center gap-3 rounded-xl bg-[#06C755] py-3 text-[15px] font-semibold text-white transition hover:brightness-95 disabled:opacity-60">
                                    <img src="{{ asset('img/payments/rabbit-linepay.svg') }}" alt="" class="h-7 w-7 rounded-md bg-white object-contain p-0.5">
                                    <span wire:loading.remove wire:target="payRedirect">ชำระด้วย Rabbit LINE Pay ฿{{ number_format((float) $e->amount, 2) }}</span>
                                    <span wire:loading wire:target="payRedirect">กำลังไปที่ LINE…</span>
                                </button>
                            @endif

                            @if ($method === 'truemoney')
                                <form wire:submit="payRedirect('truemoney')" class="space-y-3">
                                    <label for="walletPhone" class="text-sm font-medium text-ink">เบอร์ที่ผูกกับ TrueMoney Wallet</label>
                                    <input id="walletPhone" type="tel" inputmode="numeric" wire:model="walletPhone" maxlength="12" autocomplete="tel" placeholder="0812345678" class="min-h-[44px] w-full rounded-xl border-line bg-white/70 text-sm">
                                    <button type="submit" wire:loading.attr="disabled" wire:target="payRedirect"
                                            class="flex w-full items-center justify-center gap-3 rounded-xl bg-[#F0612A] py-3 text-[15px] font-semibold text-white transition hover:brightness-95 disabled:opacity-60">
                                        <img src="{{ asset('img/payments/truemoney.svg') }}" alt="" class="h-7 w-7 rounded-md bg-white object-contain p-0.5">
                                        <span wire:loading.remove wire:target="payRedirect">ชำระด้วย TrueMoney ฿{{ number_format((float) $e->amount, 2) }}</span>
                                        <span wire:loading wire:target="payRedirect">กำลังไปหน้ายืนยัน…</span>
                                    </button>
                                </form>
                            @endif
                        @else
                            <div class="rounded-xl border border-line bg-mist/60 p-4 text-sm leading-relaxed text-ink">
                                {!! filled($race->payment_instructions) ? nl2br(e($race->payment_instructions)) : 'ติดต่อทีมงานเพื่อชำระค่าสมัคร' !!}
                                <p class="mt-2 text-muted">แจ้งเลขใบสมัคร <span class="font-mono font-semibold text-ink">{{ $e->reference }}</span> เมื่อชำระแล้ว ทีมงานจะยืนยันให้</p>
                            </div>
                        @endif
                    @else
                        <p class="rounded-xl bg-mist/60 px-4 py-3 text-sm text-muted">รอ {{ $e->user->displayName() }} ชำระเงิน หน้านี้จะอัปเดตเองเมื่อชำระสำเร็จ</p>
                        {{-- เซ็นบนมือถือของผู้สมัคร: สลับกลับให้ผู้สมัครเข้าสู่ระบบมาชำระบนเครื่องนี้ --}}
                        <button type="button" wire:click="switchToPayer" wire:confirm="ออกจากบัญชีของคุณ แล้วให้ {{ $e->user->displayName() }} เข้าสู่ระบบบนเครื่องนี้เพื่อชำระเงิน?"
                                class="mt-2.5 inline-flex items-center gap-1.5 text-[13.5px] font-semibold text-brand-deep hover:underline">
                            @svg('lucide-repeat', 'h-4 w-4') ให้ {{ $e->user->displayName() }} ชำระบนเครื่องนี้
                        </button>
                    @endif

                    @if ($payer)
                        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-3 text-[13px] text-muted">
                            <span>ไม่ต้องการใบนี้แล้ว ยกเลิกเพื่อปล่อยที่ให้คนอื่นได้ทันที</span>
                            <button type="button" wire:click="withdraw" wire:confirm="ยกเลิกใบสมัคร {{ $e->reference }}? ที่จะถูกปล่อยให้คนอื่นทันที และกู้คืนไม่ได้"
                                    wire:loading.attr="disabled" wire:target="withdraw" class="font-semibold text-red-700 hover:underline disabled:opacity-60">ยกเลิกใบสมัครนี้</button>
                        </div>
                    @endif

                    <p class="border-t border-line pt-3 text-[12px] leading-relaxed text-muted">
                        ราคาเป็นสกุลเงินบาท (THB) · ประมวลผลการชำระเงินโดยผู้ให้บริการรับชำระเงิน ข้อมูลบัตรไม่ผ่านเซิร์ฟเวอร์ของเรา ·
                        การชำระเงินถือว่ายอมรับ<a href="{{ route('race.rules', $race->slug) }}#refund" target="_blank" class="text-brand-deep underline">กติกาและนโยบายการยกเลิกและคืนเงินของงานแข่ง</a>
                    </p>
                </div>
            </section>
        @endif

        {{-- E-ticket --}}
        @if ($e->isConfirmed())
            @php($end = $race->event_ends_at ?? $race->event_starts_at?->copy()->addHours(5))
            <section class="race-ticket shadow-lift">
                <div class="race-night relative p-6 sm:p-7">
                    <div class="absolute inset-0 grid-lines opacity-[0.12]"></div>
                    <div class="relative flex items-start justify-between gap-4">
                        <div>
                            <p class="race-kicker text-brand-light">E-ticket · ครั้งที่ {{ $race->edition }}</p>
                            <p class="race-wordmark mt-3 text-[30px] sm:text-[38px]">Hybrid <span class="race-stroke">Race</span></p>
                        </div>
                        @if ($e->bib)
                            <div class="rounded-2xl bg-accent px-4 py-2 text-center text-ink">
                                <p class="text-[11px] font-semibold">BIB</p>
                                <p class="font-display text-[26px] font-extrabold leading-none">{{ $e->bib }}</p>
                            </div>
                        @endif
                    </div>
                    <dl class="relative mt-6 grid grid-cols-2 gap-x-4 gap-y-4 text-[14px]">
                        <div><dt class="text-white/55">ประเภท</dt><dd class="mt-0.5 font-semibold">{{ $e->category->name }}</dd></div>
                        @if ($e->age_group)
                            <div><dt class="text-white/55">กลุ่มอายุ</dt><dd class="mt-0.5 font-semibold">{{ $e->ageGroupText() }}</dd></div>
                        @endif
                        <div class="col-span-2">
                            <dt class="text-white/55">{{ $e->category->isTeam() ? 'ผู้แข่ง'.($e->team_name ? ' · ทีม '.$e->team_name : '') : 'ผู้แข่ง' }}</dt>
                            <dd class="mt-0.5 space-y-0.5 font-semibold">
                                @foreach ($e->athletes->sortBy('position') as $a)
                                    <span class="block">{{ $e->category->isTeam() ? $a->position.'. ' : '' }}{{ $a->fullName() }}</span>
                                @endforeach
                            </dd>
                        </div>
                        @if ($race->event_starts_at)
                            <div><dt class="text-white/55">วันแข่ง</dt><dd class="mt-0.5 font-semibold">{{ \App\Support\ThaiDate::long($race->event_starts_at) }}</dd></div>
                        @endif
                        @if ($race->venue_name)
                            <div><dt class="text-white/55">สถานที่</dt><dd class="mt-0.5 font-semibold">{{ $race->venue_name }}</dd></div>
                        @endif
                    </dl>
                </div>
                <div class="relative">
                    <div class="race-ticket-cut -top-3.5"></div>
                    <div class="border-t-2 border-dashed border-white/15"></div>
                </div>
                <div class="flex flex-col items-center gap-5 bg-[#041c28] p-6 sm:flex-row sm:items-center">
                    <div class="rounded-2xl bg-white p-2.5">{!! \App\Support\QrCode::svg($e->reference, 132, '#041c28', '#ffffff') !!}</div>
                    <div class="text-center sm:text-start">
                        <p class="font-mono text-[22px] font-bold tracking-wider">{{ $e->reference }}</p>
                        <p class="mt-1 text-[13.5px] leading-relaxed text-white/65">แสดง QR นี้พร้อมบัตรประชาชนที่จุดรายงานตัว ผู้แข่งทุกคนในทีมใช้ QR เดียวกัน</p>
                        @if ($race->event_starts_at)
                            <a href="https://calendar.google.com/calendar/render?{{ http_build_query(['action' => 'TEMPLATE', 'text' => $race->title(), 'dates' => $race->event_starts_at->utc()->format('Ymd\THis\Z').'/'.$end->utc()->format('Ymd\THis\Z'), 'location' => trim(($race->venue_name ?? '').' '.($race->venue_address ?? '')), 'details' => 'ใบสมัคร '.$e->reference.' · '.$e->url()]) }}"
                               target="_blank" rel="noopener" class="mt-3 inline-flex items-center gap-1.5 text-[13.5px] font-semibold text-accent hover:underline">
                                @svg('lucide-calendar-plus', 'h-4 w-4') เพิ่มลงปฏิทิน Google
                            </a>
                        @endif
                    </div>
                </div>
            </section>
        @endif

        @if ($e->status === \App\Enums\RaceEntryStatus::Expired || ($e->isPending() && ! $pending))
            <section class="card p-6 text-center">
                <p class="font-display text-[18px] font-bold text-ink">ใบสมัครนี้หมดเวลาชำระแล้ว</p>
                <p class="mt-1 text-[14.5px] text-muted">ที่ถูกปล่อยให้คนอื่นแล้ว ถ้าชำระไปแล้วไม่ต้องกังวล ทีมงานจะตรวจและติดต่อกลับ</p>
                @if ($race->isOpen())
                    <a href="{{ route('race.register', $race->slug) }}" class="race-cta mt-5">สมัครใหม่</a>
                @endif
            </section>
        @endif

        @if ($e->status === \App\Enums\RaceEntryStatus::Cancelled)
            <section class="card p-6">
                <p class="font-display text-[18px] font-bold text-ink">ใบสมัครนี้ถูกยกเลิก</p>
                @if ($e->cancel_reason)<p class="mt-1 text-[14.5px] text-muted">เหตุผล: {{ $e->cancel_reason }}</p>@endif
            </section>
        @endif

        {{-- รายชื่อผู้แข่ง: สถานะยืนยันของแต่ละคน ลิงก์ยืนยัน และแก้ข้อมูล --}}
        <section class="card overflow-hidden">
            <div class="card-head flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="font-display text-[17px] font-bold text-grad">{{ $e->category->isTeam() ? 'รายชื่อผู้แข่ง ('.$e->athletes->count().' คน)' : 'ผู้แข่ง' }}</h2>
                    <p class="text-[12.5px] text-muted">{{ $e->category->requiresGuardian() ? 'ผู้ปกครอง' : 'ผู้สมัคร' }}: {{ $e->user->displayName() }}{{ $e->registrantRaces() ? '' : ' (ไม่ได้ลงแข่ง)' }}</p>
                </div>
                @if ($race->editDeadline() && $live)
                    <span class="text-[12.5px] text-muted">แก้ไขได้ถึง {{ \App\Support\ThaiDate::shortTime($race->editDeadline()) }}</span>
                @endif
            </div>
            <div class="divide-y divide-line">
                @foreach ($e->athletes->sortBy('position') as $a)
                    <div class="p-5" wire:key="ath-{{ $a->id }}">
                        @if ($editing === $a->id)
                            @php($namesLeft = $e->isConfirmed() ? $a->nameChangesLeft($race) : null)
                            <form wire:submit="saveAthlete" class="space-y-4">
                                @if ($namesLeft !== null)
                                    <p class="flex items-start gap-2 rounded-2xl bg-mist/70 px-3.5 py-2.5 text-[13.5px] text-ink">
                                        @svg('lucide-info', 'mt-0.5 h-4 w-4 shrink-0 text-brand-deep')
                                        <span>{{ $namesLeft > 0
                                            ? 'เปลี่ยนชื่อ-นามสกุลได้อีก '.$namesLeft.' ครั้ง'.($a->user_id ? ' ถ้าให้คนอื่นแข่งแทน ใส่ชื่อและอีเมลของคนใหม่ ระบบส่งลิงก์ให้เขายืนยันเอง' : '')
                                            : 'เปลี่ยนชื่อครบแล้ว แก้ข้อมูลอื่นได้ตามปกติ ติดต่อทีมงานถ้าจำเป็นต้องแก้ชื่อ' }}</span>
                                    </p>
                                @endif
                                @include('race.partials.athlete-form', ['prefix' => 'form', 'sizes' => $race->shirtOptions(), 'own' => $a->user_id === auth()->id(), 'minor' => $e->category->requiresGuardian(), 'lockName' => $namesLeft === 0])
                                @include('race.partials.athlete-photo', ['model' => 'photo', 'upload' => $photo, 'current' => $dropPhoto ? null : $a->photoUrl(), 'remove' => 'removePhoto'])
                                @if ($a->claimUrl())
                                    <p class="text-[13px] text-muted">เปลี่ยนอีเมลแล้วระบบออกลิงก์ยืนยันใหม่ ลิงก์เดิมจะใช้ไม่ได้{{ $e->isConfirmed() ? ' และส่งลิงก์ใหม่ไปที่อีเมลใหม่ให้ทันที' : '' }}</p>
                                @endif
                                <div class="flex justify-end gap-2">
                                    <button type="button" wire:click="cancelEdit" class="btn-ghost">ยกเลิก</button>
                                    <button type="submit" class="btn-primary">บันทึก</button>
                                </div>
                            </form>
                        @else
                            <div class="flex items-start gap-3.5">
                                @if ($a->photoUrl())
                                    <span class="relative mt-0.5 shrink-0">
                                        <img src="{{ $a->photoUrl() }}" alt="รูปของ {{ $a->first_name }}" class="h-11 w-11 rounded-full object-cover ring-2 ring-white">
                                        @if ($e->category->isTeam())<span class="absolute -bottom-1 -right-1 grid h-5 w-5 place-items-center rounded-full bg-[#041c28] font-display text-[11px] font-bold text-white ring-2 ring-white">{{ $a->position }}</span>@endif
                                    </span>
                                @else
                                    <span class="mt-0.5 grid h-11 w-11 shrink-0 place-items-center rounded-full bg-[#041c28] font-display text-[14px] font-bold text-white">{{ $a->position }}</span>
                                @endif
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <p class="font-display text-[16px] font-bold text-ink">{{ $a->fullName() }}{{ $a->nickname ? ' ('.$a->nickname.')' : '' }}</p>
                                        @if ($a->user_id === auth()->id())
                                            <span class="chip bg-mist text-muted">คุณ</span>
                                        @endif
                                        @if ($consentOn && $live)
                                            @if ($a->hasValidConsent($e))
                                                <span class="chip bg-emerald-50 text-emerald-700">@svg('lucide-check', 'h-3.5 w-3.5') {{ $a->acceptedByGuardian() ? 'ผู้ปกครองเซ็นแล้ว' : 'เซ็นแล้ว' }}</span>
                                            @else
                                                <a href="#consents" class="chip bg-accent-light text-accent-ink hover:underline">รอเซ็นแบบยินยอม</a>
                                            @endif
                                        @elseif ($a->acceptedByGuardian())
                                            <span class="chip bg-emerald-50 text-emerald-700">@svg('lucide-check', 'h-3.5 w-3.5') ผู้ปกครองยืนยันแล้ว</span>
                                        @elseif ($a->hasConfirmed())
                                            <span class="chip bg-emerald-50 text-emerald-700">@svg('lucide-check', 'h-3.5 w-3.5') ยืนยันแล้ว</span>
                                        @elseif ($live)
                                            <span class="chip bg-accent-light text-accent-ink">รอยืนยัน</span>
                                        @endif
                                    </div>
                                    <p class="mt-0.5 text-[13.5px] text-muted">{{ $a->genderLabel() }} · อายุ {{ $a->ageOn($race->event_starts_at ?? now()) }} ปี ณ วันแข่ง{{ $a->run_5k_minutes ? ' · วิ่ง 5 กม. '.$a->run_5k_minutes.' นาที' : '' }}{{ $race->givesShirt() ? ' · เสื้อ '.($a->shirt_size ?? '-') : '' }}</p>
                                    @if ($a->email || $a->phone)
                                        <p class="text-[13.5px] text-muted">{{ collect([$a->email, $a->phone])->filter()->implode(' · ') }}</p>
                                    @endif
                                    <p class="text-[13.5px] text-muted">{{ $e->category->requiresGuardian() ? 'ผู้ปกครอง' : 'ฉุกเฉิน' }}: {{ $a->emergency_name }} {{ $a->emergency_phone }}</p>

                                    @if ($live && $a->claimUrl() && $payer && ! $consentOn)
                                        <div class="mt-3 rounded-2xl bg-mist/60 p-3.5">
                                            <p class="text-[13.5px] text-ink">
                                                ให้ {{ $a->first_name }} เปิดลิงก์นี้ เข้าสู่ระบบหรือสร้างบัญชี แล้วยืนยันข้อมูลและยอมรับกติกาด้วยตนเอง
                                                <span class="text-muted">{{ $e->isConfirmed() ? '(ส่งไปที่ '.$a->email.' แล้ว)' : '(ระบบส่งให้ทางอีเมลเมื่อชำระเสร็จ)' }}</span>
                                            </p>
                                            <div x-data="{ copied: false }" class="mt-2.5 flex gap-2">
                                                <input type="text" readonly value="{{ $a->claimUrl() }}" class="min-h-[44px] min-w-0 flex-1 rounded-xl border-line bg-white/80 font-mono text-[12.5px] text-muted" aria-label="ลิงก์ยืนยันของ {{ $a->first_name }}">
                                                <button type="button" class="btn-ghost shrink-0" @click="navigator.clipboard.writeText(@js($a->claimUrl())); copied = true; setTimeout(() => copied = false, 2000)">
                                                    <span x-show="! copied">คัดลอก</span><span x-show="copied" x-cloak>คัดลอกแล้ว</span>
                                                </button>
                                            </div>
                                            @if ($e->isConfirmed())
                                                <button type="button" wire:click="resendInvite({{ $a->id }})" class="mt-2 text-[13.5px] font-medium text-brand-deep hover:underline">ส่งอีเมลอีกครั้ง</button>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                                @if ($this->canEdit($a))
                                    <button type="button" wire:click="edit({{ $a->id }})" class="inline-flex shrink-0 items-center gap-1.5 rounded-full px-3 py-1.5 text-[13.5px] font-medium text-brand-deep hover:bg-mist">@svg('lucide-pencil', 'h-3.5 w-3.5') แก้ไข</button>
                                @endif
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>

        {{-- แบบรับทราบความเสี่ยงของใบที่ชำระแล้ว หรือที่เซ็นครบแล้ว --}}
        @if ($consentOn && $live && ! $waiting)
            @include('livewire.race.partials.entry-consents', ['waiting' => false])
        @endif

        {{-- การชำระ --}}
        @if ($paid = $e->paidPayment())
            <section class="card p-5 text-[14.5px]">
                <div class="flex items-center justify-between gap-3">
                    <span class="text-muted">ชำระแล้ว · {{ $paid->methodLabel() }}</span>
                    <span class="font-display text-[18px] font-bold text-ink">฿{{ number_format((float) $paid->amount, 2) }}</span>
                </div>
                <p class="mt-1 text-[13px] text-muted">{{ \App\Support\ThaiDate::shortTime($paid->paid_at) }}{{ (float) $e->discount_amount > 0 ? ' · ส่วนลด ฿'.number_format((float) $e->discount_amount, 2) : '' }}{{ $paid->isRefunded() ? ' · คืนเงินแล้ว' : '' }}</p>
            </section>
        @elseif ($e->isConfirmed() && (float) $e->amount <= 0)
            <section class="card flex items-center justify-between gap-3 p-5 text-[14.5px]">
                <span class="text-muted">ค่าสมัคร</span>
                <span class="font-display text-[18px] font-bold text-emerald-700">
                    @if ((float) $e->category->list_price > 0)<span class="me-1.5 font-sans text-[14px] font-medium text-muted line-through">฿{{ number_format((float) $e->category->list_price, 2) }}</span>@endif
                    ฟรี
                </span>
            </section>
        @endif

        <p class="text-center text-[13.5px] text-muted">
            <a href="{{ route('race.rules', $race->slug) }}" class="font-medium text-brand-deep hover:underline">กติกาการแข่งขัน</a> ·
            <a href="{{ $race->url() }}" class="font-medium text-brand-deep hover:underline">หน้างานแข่ง</a>
        </p>
    </div>
</div>
