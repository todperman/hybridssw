{{--
    หน้ารับสมัครช่างภาพ / ร้านค้าในงาน: ส่วนหัวบอกวันงาน ค่าธรรมเนียม (ราคาบูธซ่อนได้) และวันปิดรับ ตามด้วยขั้นตอน แล้วจึงฟอร์ม
    ผู้ที่ยังไม่มีบัญชีเห็นทุกอย่างยกเว้นฟอร์ม · มีใบอยู่แล้วเห็นลิงก์ไปใบนั้นแทนฟอร์ม
--}}
@php
    $vendor = $kindEnum === \App\Enums\RaceApplicationKind::Vendor;
    $open = $state === 'open';
    $packages = $race->vendorPackages();
    $fee = (float) ($settings['fee'] ?? 0);
    $fromPrice = $vendor ? collect($packages)->min('price') : $fee;
    // ราคาบูธซ่อนไว้จนกว่าเจ้าของงานเปิดในหลังบ้าน ร้านเห็นยอดตอนผ่านการพิจารณา
    $showPrices = ! $vendor || $race->showsBoothPrices();
    $existing = $this->existing;
    $total = $this->total();
    $payDays = (int) ($settings['pay_days'] ?? 3);
    $steps = array_values(array_filter([
        ['ส่งใบสมัคร', $vendor ? 'ข้อมูลร้าน สินค้า และแบบบูธ' : 'ข้อมูลติดต่อ ผลงาน และรูปสำหรับบัตร'],
        ['ทีมงานพิจารณา', 'ผลส่งทางอีเมล ไม่ผ่านไม่มีค่าใช้จ่าย'],
        ($vendor || $fee > 0) ? ['ชำระ'.$kindEnum->feeName(), 'ออนไลน์ภายใน '.$payDays.' วันหลังอนุมัติ'] : null,
        ['รับ'.$kindEnum->passName(), 'QR สำหรับลงทะเบียนวันงาน'],
    ]));
@endphp
<div>
    {{-- ส่วนหัว --}}
    <section class="race-night relative isolate overflow-hidden text-white">
        <div class="absolute inset-0 -z-10 grid-lines opacity-[0.08]"></div>
        <div class="mx-auto max-w-5xl px-4 pb-10 pt-8 sm:px-6 sm:pb-14">
            <a href="{{ $race->url() }}" class="inline-flex items-center gap-1.5 text-[13.5px] text-white/70 hover:text-white">@svg('lucide-arrow-left', 'h-4 w-4') {{ $race->title() }}</a>

            <div class="mt-6 grid gap-8 lg:grid-cols-[1.4fr_1fr] lg:items-end">
                <div>
                    <span class="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1.5 text-[13px] font-semibold text-white/85 ring-1 ring-white/15">
                        @svg($kindEnum->icon(), 'h-4 w-4 text-accent') {{ $vendor ? 'ร้านค้าและบูธในงาน' : 'ช่างภาพในงาน' }}
                    </span>
                    <h1 class="mt-4 font-display text-[32px] font-extrabold leading-tight heading-th sm:text-[44px]">
                        {{ $vendor ? 'ออกร้านในวันแข่ง' : 'มาเก็บภาพวันแข่งกับเรา' }}
                    </h1>
                    <p class="mt-3 max-w-xl text-[15.5px] leading-relaxed text-white/75">{{ $settings['intro'] ?? '' }}</p>
                </div>

                <dl class="grid grid-cols-2 gap-px overflow-hidden rounded-[22px] bg-white/10 ring-1 ring-white/10">
                    <div class="bg-[#041c28]/70 p-4">
                        <dt class="text-[12.5px] text-white/55">วันงาน</dt>
                        <dd class="mt-1 font-semibold">{{ $race->event_starts_at ? \App\Support\ThaiDate::long($race->event_starts_at) : 'แจ้งภายหลัง' }}
                            @if ($race->event_starts_at && $race->scheduleSpan())<span class="block text-[13px] font-normal tabular-nums text-white/60">{{ $race->scheduleSpan() }} น.</span>@endif
                        </dd>
                    </div>
                    <div class="bg-[#041c28]/70 p-4">
                        <dt class="text-[12.5px] text-white/55">สถานที่</dt>
                        <dd class="mt-1 font-semibold leading-snug">{{ $race->venue_name ?: 'แจ้งภายหลัง' }}</dd>
                    </div>
                    <div class="bg-[#041c28]/70 p-4">
                        <dt class="text-[12.5px] text-white/55">{{ $kindEnum->feeName() }}</dt>
                        <dd @class(['mt-1', 'font-display text-[20px] font-extrabold text-accent' => $showPrices, 'font-semibold leading-snug' => ! $showPrices])>
                            @if ($vendor && ! $showPrices)
                                แจ้งพร้อมผลพิจารณา
                            @elseif ($vendor)
                                {{ $packages ? 'เริ่ม ฿'.number_format((float) $fromPrice) : '—' }}
                            @else
                                {{ $fee > 0 ? '฿'.number_format($fee) : 'ไม่มีค่าใช้จ่าย' }}
                            @endif
                        </dd>
                    </div>
                    <div class="bg-[#041c28]/70 p-4">
                        <dt class="text-[12.5px] text-white/55">ปิดรับสมัคร</dt>
                        <dd class="mt-1 font-semibold">{{ $closesAt ? \App\Support\ThaiDate::shortTime($closesAt) : 'ไม่กำหนด' }}</dd>
                    </div>
                </dl>
            </div>
        </div>
    </section>

    <div class="mx-auto max-w-5xl px-4 py-10 sm:px-6">
        {{-- ขั้นตอน (เรียงตามลำดับจริง) --}}
        <ol @class(['grid gap-3 sm:grid-cols-2', 'lg:grid-cols-3' => count($steps) === 3, 'lg:grid-cols-4' => count($steps) === 4]) aria-label="ขั้นตอนการสมัคร">
            @foreach ($steps as $i => [$label, $hint])
                <li class="flex items-start gap-3 rounded-2xl border border-line bg-white/80 p-4">
                    <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-[#041c28] font-display text-[14px] font-bold text-accent">{{ $i + 1 }}</span>
                    <span>
                        <span class="block text-[15px] font-semibold text-ink">{{ $label }}</span>
                        <span class="block text-[13px] leading-snug text-muted">{{ $hint }}</span>
                    </span>
                </li>
            @endforeach
        </ol>

        <div class="mt-10 grid gap-8 lg:grid-cols-[1fr_340px] lg:items-start">
            <div class="min-w-0 space-y-6" id="apply-form">
                @if (session('race_info'))
                    <div class="flex items-start gap-2.5 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-[14.5px] text-emerald-800" role="status">@svg('lucide-circle-check-big', 'mt-0.5 h-5 w-5 shrink-0') <span>{{ session('race_info') }}</span></div>
                @endif

                @if ($existing)
                    <section class="card p-6">
                        <p class="font-display text-[19px] font-bold text-ink">คุณสมัคร{{ $kindEnum->label() }}งานนี้แล้ว</p>
                        <p class="mt-1 text-[14.5px] text-muted">ใบสมัคร <span class="font-mono font-semibold text-ink">{{ $existing->reference }}</span> · {{ $existing->status->label() }}</p>
                        <a href="{{ $existing->url() }}" class="race-cta mt-5">ดูใบสมัคร @svg('lucide-arrow-right', 'h-5 w-5')</a>
                    </section>
                @elseif (! $open)
                    <section class="card p-6">
                        <p class="font-display text-[19px] font-bold text-ink">
                            {{ match ($state) { 'full' => ($vendor ? 'บูธเต็มแล้ว' : 'ช่างภาพครบจำนวนแล้ว'), 'draft' => 'ยังไม่เปิดรับสมัคร', default => 'ปิดรับสมัคร'.$kindEnum->label().'แล้ว' } }}
                        </p>
                        <p class="mt-1 text-[14.5px] text-muted">ติดตามประกาศรอบถัดไปได้ที่หน้างานแข่ง หรือติดต่อทีมงานตามช่องทางท้ายหน้า</p>
                        <a href="{{ $race->url() }}" class="btn-ghost mt-4">กลับหน้างานแข่ง</a>
                    </section>
                @elseif (! auth()->check())
                    <section class="card overflow-hidden">
                        <div class="race-night p-6 text-white sm:p-7">
                            <p class="font-display text-[20px] font-bold">สร้างบัญชีก่อนสมัคร</p>
                            <p class="mt-1.5 max-w-lg text-[14.5px] leading-relaxed text-white/75">บัญชีเดียวใช้ติดตามผลพิจารณา ชำระ{{ $kindEnum->feeName() }} และเปิด{{ $kindEnum->passName() }}ในวันงาน กรอกแค่ชื่อ อีเมล และเบอร์มือถือ</p>
                            <div class="mt-5 flex flex-wrap gap-3">
                                <a href="{{ route('race.signup') }}" class="race-cta">สร้างบัญชีแล้วสมัคร</a>
                                <a href="{{ route('login') }}" class="race-ghost">มีบัญชีแล้ว เข้าสู่ระบบ</a>
                            </div>
                        </div>
                    </section>
                @else
                    <form wire:submit="submit" class="space-y-6" novalidate>
                        @if ($error)
                            <div class="flex items-start gap-2.5 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-[14.5px] text-red-800" role="alert">
                                @svg('lucide-circle-alert', 'mt-0.5 h-5 w-5 shrink-0') <span>{{ $error }}</span>
                            </div>
                        @endif

                        @if ($vendor)
                            {{-- ร้าน --}}
                            <section class="card overflow-hidden">
                                <div class="card-head"><h2 class="font-display text-[17px] font-bold text-grad">ร้านของคุณ</h2></div>
                                <div class="space-y-4 p-4 sm:p-5">
                                    <div class="field">
                                        <input wire:model.blur="form.business_name" id="business_name" type="text" placeholder=" " autocomplete="organization" class="peer field-input @error('form.business_name') border-red-400 @enderror">
                                        <label for="business_name" class="field-label">ชื่อร้าน (แสดงบนบัตรและป้ายบูธ)</label>
                                        @error('form.business_name') <p class="field-error">{{ $message }}</p> @enderror
                                    </div>

                                    <div>
                                        <p class="mb-2 text-[13px] font-medium text-muted">ประเภทสินค้า</p>
                                        <div class="flex flex-wrap gap-2">
                                            @foreach ($race->vendorCategories() as $cat)
                                                <label wire:key="cat-{{ md5($cat) }}" class="cursor-pointer rounded-full border-2 border-line bg-white/70 px-4 py-2 text-[14px] font-medium text-ink transition hover:border-brand/50 has-[:checked]:border-brand-deep has-[:checked]:bg-brand-light/15 has-[:checked]:text-brand-dark">
                                                    <input type="radio" wire:model.live="form.category" value="{{ $cat }}" class="sr-only"> {{ $cat }}
                                                </label>
                                            @endforeach
                                        </div>
                                        @error('form.category') <p class="field-error">{{ $message }}</p> @enderror
                                    </div>

                                    <div>
                                        <label for="products" class="mb-1.5 block text-[13px] font-medium text-muted">สินค้าที่จะขาย</label>
                                        <textarea wire:model.blur="form.products" id="products" rows="3" placeholder="เช่น กาแฟสด ชาไทย น้ำผลไม้ปั่น" class="w-full rounded-2xl border-line bg-white/70 px-4 py-3 text-[15px] focus:border-brand-deep focus:ring-4 focus:ring-brand-deep/10 @error('form.products') border-red-400 @enderror"></textarea>
                                        @error('form.products') <p class="field-error">{{ $message }}</p> @enderror
                                    </div>

                                    <div class="grid gap-4 sm:grid-cols-2">
                                        <div class="field">
                                            <input wire:model.blur="form.price_range" id="price_range" type="text" placeholder=" " class="peer field-input">
                                            <label for="price_range" class="field-label">ช่วงราคาสินค้า (ไม่บังคับ) เช่น 40–120 บาท</label>
                                        </div>
                                        <div class="field">
                                            <input wire:model.blur="form.social_url" id="social_url" type="text" inputmode="url" placeholder=" " class="peer field-input @error('form.social_url') border-red-400 @enderror">
                                            <label for="social_url" class="field-label">เพจหรือ IG ของร้าน (ไม่บังคับ)</label>
                                            @error('form.social_url') <p class="field-error">{{ $message }}</p> @enderror
                                        </div>
                                    </div>

                                    {{-- รูปร้านและสินค้า ช่วยทีมงานพิจารณา --}}
                                    <div class="rounded-2xl border border-dashed border-line bg-white/60 p-4">
                                        <p class="text-[14.5px] font-semibold text-ink">รูปร้านและสินค้า <span class="font-normal text-muted">(ไม่บังคับ แต่ช่วยให้พิจารณาเร็วขึ้น)</span></p>
                                        <div class="mt-3 flex flex-wrap gap-3">
                                            @php($logo = \App\Support\RaceAthletePhoto::previewUrl($photo))
                                            <label for="photo" class="relative grid h-24 w-24 cursor-pointer place-items-center overflow-hidden rounded-2xl bg-mist text-center text-[12px] text-muted ring-1 ring-line">
                                                @if ($logo)
                                                    <img src="{{ $logo }}" alt="โลโก้ร้าน" class="h-full w-full object-cover">
                                                @else
                                                    <span class="px-2">@svg('lucide-store', 'mx-auto mb-1 h-6 w-6') โลโก้/หน้าร้าน</span>
                                                @endif
                                                <span wire:loading.flex wire:target="photo" class="absolute inset-0 items-center justify-center bg-white/80">@svg('lucide-loader-circle', 'h-6 w-6 animate-spin text-brand-deep')</span>
                                            </label>
                                            <input id="photo" type="file" wire:model="photo" accept="image/jpeg,image/png,image/webp" class="sr-only">
                                            @foreach ($gallery as $i => $g)
                                                <div wire:key="g-{{ $i }}" class="relative h-24 w-24 overflow-hidden rounded-2xl ring-1 ring-line">
                                                    @if ($u = \App\Support\RaceAthletePhoto::previewUrl($g))<img src="{{ $u }}" alt="รูปสินค้า {{ $i + 1 }}" class="h-full w-full object-cover">@endif
                                                    <button type="button" wire:click="removeGallery({{ $i }})" class="absolute right-1 top-1 grid h-7 w-7 place-items-center rounded-full bg-black/60 text-white" aria-label="เอารูปออก">@svg('lucide-x', 'h-4 w-4')</button>
                                                </div>
                                            @endforeach
                                            @if (count($gallery) < 3)
                                                <label for="gallery" class="relative grid h-24 w-24 cursor-pointer place-items-center rounded-2xl border-2 border-dashed border-line text-center text-[12px] text-muted hover:border-brand/50">
                                                    <span>@svg('lucide-image-plus', 'mx-auto mb-1 h-6 w-6') รูปสินค้า</span>
                                                    <span wire:loading.flex wire:target="gallery" class="absolute inset-0 items-center justify-center bg-white/80">@svg('lucide-loader-circle', 'h-6 w-6 animate-spin text-brand-deep')</span>
                                                </label>
                                                <input id="gallery" type="file" wire:model="gallery" multiple accept="image/jpeg,image/png,image/webp" class="sr-only">
                                            @endif
                                        </div>
                                        @error('photo') <p class="field-error">{{ $message }}</p> @enderror
                                        @foreach ($errors->get('gallery*') as $messages) <p class="field-error">{{ $messages[0] }}</p> @endforeach
                                        <p class="mt-2 text-[12.5px] text-muted">รูปสินค้าได้ 3 รูป · JPG, PNG หรือ WebP ไม่เกิน 8 MB</p>
                                    </div>
                                </div>
                            </section>

                            {{-- บูธ --}}
                            <section class="card overflow-hidden">
                                <div class="card-head"><h2 class="font-display text-[17px] font-bold text-grad">บูธ</h2></div>
                                <div class="space-y-4 p-4 sm:p-5">
                                    <div class="grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="แบบบูธ">
                                        @foreach ($packages as $p)
                                            @php($left = $race->packageRemaining($p['key']))
                                            @php($chosen = $form['package_key'] === $p['key'])
                                            <button type="button" role="radio" aria-checked="{{ $chosen ? 'true' : 'false' }}" wire:key="pkg-{{ $p['key'] }}"
                                                    @if ($left === 0) disabled @else wire:click="choosePackage('{{ $p['key'] }}')" @endif
                                                    @class(['choice-card text-start', 'choice-card-active' => $chosen, 'cursor-not-allowed opacity-55' => $left === 0])>
                                                <span class="flex items-start justify-between gap-3">
                                                    <span class="font-display text-[16.5px] font-bold text-ink">{{ $p['name'] }}</span>
                                                    @if ($showPrices)
                                                        <span class="font-display text-[18px] font-extrabold text-ink">{{ $p['price'] > 0 ? '฿'.number_format($p['price']) : 'ฟรี' }}</span>
                                                    @endif
                                                </span>
                                                @if ($p['size'])<span class="mt-1 block text-[13.5px] font-medium text-brand-dark">{{ $p['size'] }}</span>@endif
                                                @if ($p['includes'])<span class="mt-1 block text-[13px] leading-snug text-muted">{{ $p['includes'] }}</span>@endif
                                                @if ($left === 0)
                                                    <span class="chip mt-2 bg-mist text-muted">เต็มแล้ว</span>
                                                @elseif ($left !== null && $left <= 3)
                                                    <span class="chip mt-2 bg-accent-light text-accent-ink">ใกล้เต็ม</span>
                                                @endif
                                            </button>
                                        @endforeach
                                    </div>
                                    @error('form.package_key') <p class="field-error">{{ $message }}</p> @enderror

                                    @php($pkg = $this->selectedPackage())
                                    <div class="grid gap-4 sm:grid-cols-2">
                                        @if ($pkg && $pkg['max_units'] > 1)
                                            <div>
                                                <p class="mb-1.5 text-[13px] font-medium text-muted">จำนวนบูธ (สูงสุด {{ $pkg['max_units'] }})</p>
                                                <div class="flex items-center gap-2">
                                                    @foreach (range(1, $pkg['max_units']) as $n)
                                                        <label class="grid h-12 min-w-[3rem] cursor-pointer place-items-center rounded-2xl border-2 border-line bg-white/70 px-3 text-[15px] font-semibold transition has-[:checked]:border-brand-deep has-[:checked]:bg-brand-light/15">
                                                            <input type="radio" wire:model.live="form.units" value="{{ $n }}" class="sr-only"> {{ $n }}
                                                        </label>
                                                    @endforeach
                                                </div>
                                                @error('form.units') <p class="field-error">{{ $message }}</p> @enderror
                                            </div>
                                        @endif
                                        <div class="field">
                                            <input wire:model.blur="form.staff_count" id="staff_count" type="number" min="1" max="20" inputmode="numeric" placeholder=" " class="peer field-input @error('form.staff_count') border-red-400 @enderror">
                                            <label for="staff_count" class="field-label">จำนวนคนในร้าน (รับสายรัดข้อมือ)</label>
                                            @error('form.staff_count') <p class="field-error">{{ $message }}</p> @enderror
                                        </div>
                                    </div>

                                    <div class="field">
                                        <input wire:model.blur="form.power_note" id="power_note" type="text" placeholder=" " class="peer field-input">
                                        <label for="power_note" class="field-label">เครื่องใช้ไฟฟ้าที่จะใช้ (ไม่บังคับ) เช่น เครื่องปั่น 800W</label>
                                    </div>
                                    <label class="flex cursor-pointer items-start gap-3 rounded-2xl border border-line bg-white/70 p-3.5">
                                        <input type="checkbox" wire:model="form.cooking" class="mt-0.5 h-5 w-5 rounded border-line text-brand-deep focus:ring-brand-deep">
                                        <span class="text-[14.5px] text-ink">ประกอบอาหารหรือใช้แก๊ส/เตาในร้าน <span class="block text-[13px] text-muted">ต้องมีถังดับเพลิงประจำร้าน ทีมงานจะจัดตำแหน่งให้เหมาะ</span></span>
                                    </label>
                                </div>
                            </section>
                        @else
                            {{-- งานถ่ายภาพ --}}
                            <section class="card overflow-hidden">
                                <div class="card-head"><h2 class="font-display text-[17px] font-bold text-grad">งานถ่ายภาพ</h2></div>
                                <div class="space-y-4 p-4 sm:p-5">
                                    <div>
                                        <p class="mb-1.5 text-[13px] font-medium text-muted">ถ่ายอะไร</p>
                                        <div class="grid grid-cols-3 gap-2">
                                            @foreach (['photo' => 'ภาพนิ่ง', 'video' => 'วิดีโอ', 'both' => 'ทั้งสองอย่าง'] as $value => $label)
                                                <label class="flex min-h-[50px] cursor-pointer items-center justify-center rounded-2xl border-2 border-line bg-white/70 text-[14.5px] font-medium transition hover:border-brand/50 has-[:checked]:border-brand-deep has-[:checked]:bg-brand-light/15 has-[:checked]:text-brand-dark">
                                                    <input type="radio" wire:model.live="form.role" value="{{ $value }}" class="sr-only"> {{ $label }}
                                                </label>
                                            @endforeach
                                        </div>
                                    </div>

                                    <div class="grid gap-4 sm:grid-cols-2">
                                        <div class="field">
                                            <input wire:model.blur="form.business_name" id="business_name" type="text" placeholder=" " class="peer field-input">
                                            <label for="business_name" class="field-label">ชื่อเพจหรือสังกัด (ไม่บังคับ)</label>
                                        </div>
                                        <div class="field">
                                            <input wire:model.blur="form.portfolio_url" id="portfolio_url" type="text" inputmode="url" placeholder=" " class="peer field-input @error('form.portfolio_url') border-red-400 @enderror">
                                            <label for="portfolio_url" class="field-label">ลิงก์ผลงาน เช่น อัลบั้มงานกีฬาที่เคยถ่าย</label>
                                            @error('form.portfolio_url') <p class="field-error">{{ $message }}</p> @enderror
                                        </div>
                                    </div>

                                    <div>
                                        <p class="mb-1.5 text-[13px] font-medium text-muted">ภาพที่ถ่ายในงาน</p>
                                        <div class="grid gap-2 sm:grid-cols-3">
                                            @foreach (['free' => 'แจกฟรีให้นักกีฬา', 'sell' => 'ขายภาพ', 'both' => 'แจกและขาย'] as $value => $label)
                                                <label class="flex min-h-[50px] cursor-pointer items-center justify-center rounded-2xl border-2 border-line bg-white/70 px-2 text-center text-[14.5px] font-medium transition hover:border-brand/50 has-[:checked]:border-brand-deep has-[:checked]:bg-brand-light/15 has-[:checked]:text-brand-dark">
                                                    <input type="radio" wire:model.live="form.sale_mode" value="{{ $value }}" class="sr-only"> {{ $label }}
                                                </label>
                                            @endforeach
                                        </div>
                                    </div>
                                    @if (in_array($form['sale_mode'], ['sell', 'both'], true))
                                        <div class="field">
                                            <input wire:model.blur="form.sale_platform" id="sale_platform" type="text" placeholder=" " class="peer field-input @error('form.sale_platform') border-red-400 @enderror">
                                            <label for="sale_platform" class="field-label">ขายผ่านช่องทางไหน เช่น เว็บค้นหาภาพด้วยใบหน้า เพจของตัวเอง</label>
                                            @error('form.sale_platform') <p class="field-error">{{ $message }}</p> @enderror
                                        </div>
                                    @endif

                                    <div class="grid gap-4 sm:grid-cols-2">
                                        <div class="field">
                                            <input wire:model.blur="form.equipment" id="equipment" type="text" placeholder=" " class="peer field-input">
                                            <label for="equipment" class="field-label">กล้องและเลนส์ที่ใช้ (ไม่บังคับ)</label>
                                        </div>
                                        <div class="field">
                                            <input wire:model.blur="form.social_url" id="social_url" type="text" inputmode="url" placeholder=" " class="peer field-input @error('form.social_url') border-red-400 @enderror">
                                            <label for="social_url" class="field-label">เพจ IG หรือช่องทางติดตาม (ไม่บังคับ)</label>
                                            @error('form.social_url') <p class="field-error">{{ $message }}</p> @enderror
                                        </div>
                                    </div>

                                    <div>
                                        <label for="experience" class="mb-1.5 block text-[13px] font-medium text-muted">งานกีฬาที่เคยถ่าย (ไม่บังคับ)</label>
                                        <textarea wire:model.blur="form.experience" id="experience" rows="2" class="w-full rounded-2xl border-line bg-white/70 px-4 py-3 text-[15px] focus:border-brand-deep focus:ring-4 focus:ring-brand-deep/10"></textarea>
                                    </div>

                                    <label class="flex cursor-pointer items-start gap-3 rounded-2xl border border-line bg-white/70 p-3.5">
                                        <input type="checkbox" wire:model.live="form.drone" class="mt-0.5 h-5 w-5 rounded border-line text-brand-deep focus:ring-brand-deep">
                                        <span class="text-[14.5px] text-ink">จะบินโดรน <span class="block text-[13px] text-muted">ต้องขึ้นทะเบียนโดรนถูกต้อง และขออนุญาตทีมงานก่อนบินทุกครั้ง</span></span>
                                    </label>
                                    @if ($form['drone'])
                                        <div class="field">
                                            <input wire:model.blur="form.drone_reg" id="drone_reg" type="text" placeholder=" " class="peer field-input @error('form.drone_reg') border-red-400 @enderror">
                                            <label for="drone_reg" class="field-label">เลขทะเบียนโดรน</label>
                                            @error('form.drone_reg') <p class="field-error">{{ $message }}</p> @enderror
                                        </div>
                                    @endif

                                    {{-- รูปหน้าตรงสำหรับบัตรช่างภาพ --}}
                                    @php($preview = \App\Support\RaceAthletePhoto::previewUrl($photo))
                                    <div class="flex items-start gap-4 rounded-2xl border border-dashed border-line bg-white/60 p-4">
                                        <label for="photo" class="relative grid h-20 w-20 shrink-0 cursor-pointer place-items-center overflow-hidden rounded-full bg-mist text-muted ring-4 ring-white">
                                            @if ($preview)
                                                <img src="{{ $preview }}" alt="รูปสำหรับบัตรช่างภาพ" class="h-full w-full object-cover">
                                            @else
                                                @svg('lucide-user-round', 'h-9 w-9', ['stroke-width' => '1.6'])
                                            @endif
                                            <span wire:loading.flex wire:target="photo" class="absolute inset-0 items-center justify-center bg-white/80">@svg('lucide-loader-circle', 'h-6 w-6 animate-spin text-brand-deep')</span>
                                        </label>
                                        <div class="min-w-0 flex-1">
                                            <p class="text-[14.5px] font-semibold text-ink">รูปหน้าตรงสำหรับบัตรช่างภาพ</p>
                                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                                <label for="photo" class="inline-flex min-h-[38px] cursor-pointer items-center gap-1.5 rounded-full bg-[#041c28] px-4 text-[13.5px] font-semibold text-white transition hover:bg-brand-dark">
                                                    @svg('lucide-camera', 'h-4 w-4') {{ $preview ? 'เปลี่ยนรูป' : 'เลือกรูป' }}
                                                </label>
                                                @if ($preview)
                                                    <button type="button" wire:click="removePhoto" class="inline-flex min-h-[38px] items-center rounded-full px-3 text-[13.5px] font-medium text-muted hover:bg-mist hover:text-ink">เอาออก</button>
                                                @endif
                                            </div>
                                            <input id="photo" type="file" wire:model="photo" accept="image/jpeg,image/png,image/webp" class="sr-only">
                                            @error('photo') <p class="field-error">{{ $message }}</p> @enderror
                                            <p class="mt-2 text-[12.5px] leading-relaxed text-muted">ทีมงานใช้ตรวจตัวตนที่จุดลงทะเบียน เห็นหน้าชัด ไม่สวมแว่นกันแดดหรือหมวก · JPG, PNG หรือ WebP ไม่เกิน 8 MB</p>
                                        </div>
                                    </div>
                                </div>
                            </section>
                        @endif

                        {{-- ผู้ติดต่อ --}}
                        <section class="card overflow-hidden">
                            <div class="card-head">
                                <h2 class="font-display text-[17px] font-bold text-grad">{{ $vendor ? 'ผู้ติดต่อของร้าน' : 'ข้อมูลช่างภาพ' }}</h2>
                                <p class="text-[12.5px] text-muted">เติมจากบัญชีของคุณ แก้ได้ ทีมงานใช้ติดต่อเรื่องใบสมัครและวันงาน</p>
                            </div>
                            <div class="grid gap-4 p-4 sm:grid-cols-2 sm:p-5">
                                @foreach ([
                                    ['first_name', 'ชื่อจริง', 'text', 'given-name'],
                                    ['last_name', 'นามสกุล', 'text', 'family-name'],
                                    ['phone', 'เบอร์มือถือ', 'tel', 'tel'],
                                    ['email', 'อีเมล (รับผลการพิจารณา)', 'email', 'email'],
                                    ['nickname', 'ชื่อเล่น (ไม่บังคับ)', 'text', 'nickname'],
                                    ['line_id', 'LINE ID (ไม่บังคับ)', 'text', 'off'],
                                ] as [$key, $label, $type, $auto])
                                    <div class="field">
                                        <input wire:model.blur="form.{{ $key }}" id="c_{{ $key }}" type="{{ $type }}" placeholder=" " autocomplete="{{ $auto }}" @if ($type === 'tel') inputmode="tel" @endif
                                               class="peer field-input @error('form.'.$key) border-red-400 @enderror">
                                        <label for="c_{{ $key }}" class="field-label">{{ $label }}</label>
                                        @error('form.'.$key) <p class="field-error">{{ $message }}</p> @enderror
                                    </div>
                                @endforeach
                                @if ($vendor)
                                    <div class="sm:col-span-2">
                                        <label for="invoice_to" class="mb-1.5 block text-[13px] font-medium text-muted">ออกใบเสร็จในนาม (ไม่บังคับ) ชื่อบริษัท ที่อยู่ และเลขผู้เสียภาษี</label>
                                        <textarea wire:model.blur="form.invoice_to" id="invoice_to" rows="2" class="w-full rounded-2xl border-line bg-white/70 px-4 py-3 text-[15px] focus:border-brand-deep focus:ring-4 focus:ring-brand-deep/10"></textarea>
                                    </div>
                                @endif
                            </div>
                        </section>

                        {{-- ข้อตกลง --}}
                        <section class="card overflow-hidden">
                            <div class="card-head"><h2 class="font-display text-[17px] font-bold text-grad">ข้อตกลง{{ $vendor ? 'ร้านค้า' : 'ช่างภาพ' }}</h2></div>
                            <div class="space-y-4 p-4 sm:p-5">
                                <div class="policy-prose max-h-64 overflow-y-auto rounded-2xl border border-line bg-white/70 px-4 py-3 text-[14.5px] leading-relaxed">{!! $race->applicationTermsHtml($kindEnum) !!}</div>
                                <label class="flex cursor-pointer items-start gap-3">
                                    <input type="checkbox" wire:model="acceptTerms" class="mt-0.5 h-5 w-5 rounded border-line text-brand-deep focus:ring-brand-deep">
                                    <span class="text-[14.5px] text-ink">อ่านและยอมรับข้อตกลง{{ $vendor ? 'ร้านค้า' : 'ช่างภาพ' }}ของ {{ $race->title() }}</span>
                                </label>
                                @error('acceptTerms') <p class="field-error">{{ $message }}</p> @enderror
                            </div>
                        </section>

                        <div class="flex flex-col gap-3 rounded-[24px] bg-[#041c28] p-5 text-white sm:flex-row sm:items-center sm:justify-between">
                            @if ($showPrices)
                                <div>
                                    <p class="text-[13px] text-white/60">{{ $kindEnum->feeName() }}{{ $total > 0 ? ' (ชำระหลังผ่านการพิจารณา)' : '' }}</p>
                                    <p class="font-display text-[24px] font-extrabold">{{ $total > 0 ? '฿'.number_format($total, 2) : 'ไม่มีค่าใช้จ่าย' }}</p>
                                </div>
                            @else
                                <div>
                                    <p class="text-[13px] text-white/60">{{ $kindEnum->feeName() }}</p>
                                    <p class="text-[15px] font-semibold leading-snug">ทีมงานแจ้งยอดพร้อมผลพิจารณา ชำระออนไลน์หลังอนุมัติ</p>
                                </div>
                            @endif
                            <button type="submit" wire:loading.attr="disabled" wire:target="submit, photo, gallery" class="race-cta disabled:opacity-60">
                                <span wire:loading.remove wire:target="submit">ส่งใบสมัคร</span>
                                <span wire:loading wire:target="submit">กำลังส่ง…</span>
                            </button>
                        </div>
                    </form>
                @endif
            </div>

            {{-- ด้านข้าง: คำถาม --}}
            <aside class="space-y-4 lg:sticky lg:top-24">
                <div class="rounded-[24px] border border-line bg-white/85 p-5 text-[14px] leading-relaxed text-muted">
                    <p class="font-display text-[16px] font-bold text-ink">มีคำถาม?</p>
                    <p class="mt-1.5">ติดต่อทีมงานตามช่องทางท้ายหน้า{{ $race->contact_line ? ' หรือ LINE '.$race->contact_line : '' }}</p>
                    @if (! $vendor)
                        <p class="mt-3 border-t border-line pt-3">แข่งด้วย? <a href="{{ $race->url() }}#categories" class="font-semibold text-brand-deep hover:underline">ดูประเภทและสมัครแข่ง</a></p>
                    @endif
                </div>
            </aside>
        </div>
    </div>
</div>
