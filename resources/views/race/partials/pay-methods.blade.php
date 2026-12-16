{{--
    ช่องทางชำระผ่าน Omise (พร้อมเพย์ บัตร Mobile Banking LINE Pay TrueMoney) หรือคำแนะนำการโอนเมื่อระบบตั้งเป็นโหมดบันทึกเอง
    ใช้ทั้งหน้าใบสมัครแข่ง (EntryPage) และใบสมัครช่างภาพ/ร้านค้า (ApplicationPage)
    component ต้องมี: omise, omiseMethods, activeQr, pendingRedirect, lastFailure (computed) · $method, $walletPhone, $error
                    และ setMethod(), startPayment(), payByCard(token), payRedirect(source)
    รับ: $amount, $reference, $race, $frameDescription (ไม่บังคับ)
--}}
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
                <img src="{{ $qr->payload['qr'] }}" alt="QR พร้อมเพย์ ยอด {{ number_format((float) $amount, 2) }} บาท สำหรับ {{ $reference }}" class="h-60 w-60 max-w-full" width="240" height="240">
                <p class="font-display text-xl font-bold text-ink">฿{{ number_format((float) $amount, 2) }}</p>
                <a href="{{ $qr->payload['qr'] }}" target="_blank" rel="noopener" download="promptpay-{{ $reference }}" class="btn-ghost inline-flex items-center gap-2 text-sm">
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
                            amount: {{ $this->omise->satang($amount) }},
                            currency: 'THB',
                            defaultPaymentMethod: 'credit_card',
                            otherPaymentMethods: [],
                            frameLabel: @js('Package Hybrid Race '.$race->edition),
                            frameDescription: @js($frameDescription ?? 'ใบสมัคร '.$reference),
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
                <span x-show="! busy">ชำระด้วยบัตร ฿{{ number_format((float) $amount, 2) }}</span>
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
            <p class="text-sm text-muted">เลือกธนาคาร แล้วแอปธนาคารจะเปิดขึ้นมาให้ยืนยันยอด ฿{{ number_format((float) $amount, 2) }}</p>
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
            <span wire:loading.remove wire:target="payRedirect">ชำระด้วย Rabbit LINE Pay ฿{{ number_format((float) $amount, 2) }}</span>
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
                <span wire:loading.remove wire:target="payRedirect">ชำระด้วย TrueMoney ฿{{ number_format((float) $amount, 2) }}</span>
                <span wire:loading wire:target="payRedirect">กำลังไปหน้ายืนยัน…</span>
            </button>
        </form>
    @endif
@else
    <div class="rounded-xl border border-line bg-mist/60 p-4 text-sm leading-relaxed text-ink">
        {!! filled($race->payment_instructions) ? nl2br(e($race->payment_instructions)) : 'ติดต่อทีมงานเพื่อชำระค่าสมัคร' !!}
        <p class="mt-2 text-muted">แจ้งเลขใบสมัคร <span class="font-mono font-semibold text-ink">{{ $reference }}</span> เมื่อชำระแล้ว ทีมงานจะยืนยันให้</p>
    </div>
@endif
