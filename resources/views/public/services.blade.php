<x-layouts.public-page title="บริการและราคา" description="ยิมส่วนตัวรายชั่วโมง จองออนไลน์ พร้อม Trainer ราคาเป็นบาท ชำระผ่านพร้อมเพย์ บัตร และ Mobile Banking">
    @php($c = $contact)

    {{-- หัวหน้า --}}
    <section class="relative overflow-hidden bg-[#00334a] text-white">
        <div class="hero-surface absolute inset-0"></div>
        <div class="absolute inset-0 grid-lines opacity-[0.25]"></div>
        <div class="relative mx-auto max-w-6xl px-4 pb-20 pt-14 sm:px-6">
            <span class="chip border border-white/25 bg-white/10 text-white">{{ $c['business_name'] }}</span>
            <h1 class="mt-4 max-w-2xl font-display text-4xl font-extrabold leading-tight heading-th sm:text-5xl">ยิมส่วนตัวรายชั่วโมง<br><span class="text-brand-light">ทั้งยิมเป็นของกลุ่มคุณ</span></h1>
            <p class="mt-4 max-w-xl text-[16px] leading-relaxed text-white/80">จองออนไลน์ เลือกวันเวลาที่ว่าง มา 1–{{ $branch?->max_trainees ?? 6 }} คน มี Trainer ดูแลตลอดชั่วโมง ชำระเงินออนไลน์และได้รับการยืนยันทันที</p>
            <div class="mt-7 flex flex-wrap gap-3">
                @guest
                    @if (\App\Support\RegistrationRules::publicRegistrationOpen())
                        <a href="{{ route('register') }}" class="inline-flex min-h-[48px] items-center rounded-full bg-accent px-6 text-[15px] font-semibold text-ink shadow-soft transition hover:bg-accent-light">สมัครสมาชิกและจอง</a>
                    @endif
                    <a href="{{ route('login') }}" class="inline-flex min-h-[48px] items-center rounded-full border border-white/30 bg-white/10 px-6 text-[15px] font-medium text-white hover:bg-white/20">เข้าสู่ระบบ</a>
                @else
                    <a href="{{ route('dashboard') }}" class="inline-flex min-h-[48px] items-center rounded-full bg-accent px-6 text-[15px] font-semibold text-ink shadow-soft transition hover:bg-accent-light">จองยิม</a>
                @endguest
                <a href="#prices" class="inline-flex min-h-[48px] items-center rounded-full px-4 text-[15px] font-medium text-white/85 underline-offset-4 hover:underline">ดูราคา ↓</a>
            </div>
        </div>
        <x-wave-divider />
    </section>

    <div class="mx-auto max-w-6xl space-y-14 px-4 py-12 sm:px-6">

        {{-- บริการ --}}
        <section>
            <h2 class="font-display text-2xl font-extrabold text-ink">บริการของเรา</h2>
            <div class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    ['building-2', 'ใช้ทั้งยิมแบบส่วนตัว', 'หนึ่งการจองได้ใช้ยิมทั้งหมดในช่วงเวลานั้น ไม่มีคนนอกกลุ่มเข้ามาใช้ร่วม'],
                    ['dumbbell', 'มี Trainer ดูแล', 'เลือก Trainer ที่ว่างในช่วงเวลานั้น ดูแลโปรแกรมและความปลอดภัยตลอดชั่วโมง'],
                    ['users', 'มาเป็นกลุ่มได้', 'จองให้ 1–'.($branch?->max_trainees ?? 6).' คน ราคาคิดทั้งกลุ่ม ยิ่งมากันยิ่งถูกต่อคน'],
                    ['calendar-check', 'จองและยืนยันออนไลน์', 'ดูปฏิทินว่าง จองล่วงหน้าได้ '.($branch?->booking_window_days ?? 30).' วัน ชำระแล้วยืนยันทันที เลื่อนเองได้'],
                ] as [$icon, $title, $desc])
                    <div class="card p-5">
                        <span class="grid h-11 w-11 place-items-center rounded-2xl bg-brand-light/20 text-brand-dark"><x-dynamic-component :component="'lucide-'.$icon" class="h-5 w-5" stroke-width="1.9" /></span>
                        <p class="mt-3 font-display text-[16px] font-bold text-ink">{{ $title }}</p>
                        <p class="mt-1 text-[14px] leading-relaxed text-muted">{{ $desc }}</p>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- ราคา --}}
        <section id="prices" class="scroll-mt-24">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h2 class="font-display text-2xl font-extrabold text-ink">ราคา</h2>
                    <p class="mt-1 text-[14px] text-muted">บาท (THB) ต่อชั่วโมง ราคารวมของทั้งกลุ่ม · จองหลายชั่วโมงคูณตามจำนวนชั่วโมง</p>
                </div>
                <span class="chip bg-brand-light/25 text-brand-dark">สกุลเงินบาท (THB)</span>
            </div>

            @if ($prices)
                <div class="card mt-5 overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[34rem] text-[14.5px]">
                            <thead class="bg-mist/70 text-[12.5px] font-semibold text-muted">
                                <tr>
                                    <th class="px-5 py-3 text-start">จำนวนผู้เข้าร่วม</th>
                                    <th class="px-4 py-3 text-end">มี Trainer<br><span class="font-normal">บาท/ชม. (ทั้งกลุ่ม)</span></th>
                                    <th class="px-4 py-3 text-end">เฉลี่ยต่อคน</th>
                                    <th class="px-4 py-3 text-end">ไม่มี Trainer*<br><span class="font-normal">บาท/ชม. (ทั้งกลุ่ม)</span></th>
                                    <th class="px-5 py-3 text-end">เฉลี่ยต่อคน</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-line">
                                @foreach ($prices as $row)
                                    <tr>
                                        <td class="px-5 py-3 font-display font-bold text-ink">{{ $row['people'] }} คน</td>
                                        <td class="px-4 py-3 text-end font-display text-[16px] font-bold text-brand-deep">฿{{ number_format($row['with']) }}</td>
                                        <td class="px-4 py-3 text-end text-muted">฿{{ number_format($row['with'] / $row['people']) }}</td>
                                        <td class="px-4 py-3 text-end font-display font-bold text-ink">฿{{ number_format($row['without']) }}</td>
                                        <td class="px-5 py-3 text-end text-muted">฿{{ number_format($row['without'] / $row['people']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="space-y-1 border-t border-line bg-white/60 px-5 py-4 text-[13px] leading-relaxed text-muted">
                        @if ($extraWith > 0)<p>มากกว่า {{ count($prices) }} คน: แบบมี Trainer เพิ่มคนละ ฿{{ number_format($extraWith) }} ต่อชั่วโมง · แบบไม่มี Trainer เพิ่มคนละ ฿{{ number_format($extraWithout) }} ต่อชั่วโมง</p>@endif
                        <p>* แบบไม่มี Trainer: {{ $branch?->allow_no_trainer ? 'สมาชิกทุกคนเลือกเข้าใช้ยิมเองได้' : 'สำหรับสมาชิกที่ได้รับสิทธิ์เข้าใช้เองจากเจ้าหน้าที่เท่านั้น' }}</p>
                        <p>ยอดที่ต้องชำระแสดงก่อนยืนยันการจองทุกครั้ง ราคาไม่มีค่าธรรมเนียมแอบแฝง · บุคลากรโรงพยาบาลและแพทย์ที่ได้รับสิทธิ์ ใช้ฟรีตามโควตา</p>
                    </div>
                </div>
            @endif
        </section>

        {{-- ขั้นตอนจองและชำระ (ตะกร้าและหน้าชำระเงิน) --}}
        <section>
            <h2 class="font-display text-2xl font-extrabold text-ink">จองและชำระเงินอย่างไร</h2>
            <p class="mt-1 text-[14px] text-muted">ทุกขั้นตอนทำบนเว็บไซต์ ไม่ต้องโทรจอง</p>

            <ol class="mt-5 grid gap-4 md:grid-cols-4">
                @foreach ([
                    ['สมัครสมาชิก', 'กรอกชื่อ เบอร์โทร อีเมล และผู้ติดต่อฉุกเฉิน'],
                    ['เลือกวัน เวลา คน และ Trainer', 'ระบบแสดงเฉพาะช่วงที่ว่างจริง พร้อมราคารวมทันที'],
                    ['ตรวจสรุปรายการ แล้วกดจอง', 'ระบบกันเวลาไว้ให้ '.$holdMinutes.' นาทีเพื่อชำระเงิน'],
                    ['ชำระเงินออนไลน์', 'ได้รับการยืนยันทันทีทางหน้าเว็บและอีเมล'],
                ] as $i => [$title, $desc])
                    <li class="card relative p-5">
                        <span class="grid h-9 w-9 place-items-center rounded-full bg-brand-dark font-display text-[15px] font-bold text-white">{{ $i + 1 }}</span>
                        <p class="mt-3 font-display text-[15px] font-bold text-ink">{{ $title }}</p>
                        <p class="mt-1 text-[13.5px] leading-relaxed text-muted">{{ $desc }}</p>
                    </li>
                @endforeach
            </ol>

            {{-- ตัวอย่างหน้าสรุปรายการและหน้าชำระเงิน (ภาพประกอบ ไม่ใช่ข้อมูลจริง) --}}
            <div class="mt-6 grid gap-4 lg:grid-cols-2">
                <div class="card overflow-hidden">
                    <div class="card-head flex items-center justify-between">
                        <h3 class="font-display text-[16px] font-bold text-grad">สรุปรายการจอง</h3>
                        <span class="chip bg-mist text-muted">ตัวอย่าง</span>
                    </div>
                    @php($ex = $prices[1] ?? ($prices[0] ?? null))
                    <dl class="divide-y divide-line text-[14px]">
                        <div class="flex justify-between px-5 py-2.5"><dt class="text-muted">บริการ</dt><dd class="text-ink">ใช้ยิมส่วนตัว มี Trainer</dd></div>
                        <div class="flex justify-between px-5 py-2.5"><dt class="text-muted">วันเวลา</dt><dd class="text-ink">เสาร์ 18:00–20:00 (2 ชม.)</dd></div>
                        <div class="flex justify-between px-5 py-2.5"><dt class="text-muted">ผู้เข้าร่วม</dt><dd class="text-ink">{{ $ex['people'] ?? 2 }} คน</dd></div>
                        <div class="flex justify-between px-5 py-2.5"><dt class="text-muted">ราคา</dt><dd class="text-ink">฿{{ number_format($ex['with'] ?? 0) }} × 2 ชม.</dd></div>
                        <div class="flex items-baseline justify-between bg-mist/50 px-5 py-3"><dt class="font-semibold text-ink">ยอดชำระ</dt><dd class="font-display text-xl font-bold text-ink">฿{{ number_format(($ex['with'] ?? 0) * 2, 2) }}</dd></div>
                    </dl>
                </div>
                <div class="card overflow-hidden">
                    <div class="card-head flex items-center justify-between">
                        <h3 class="font-display text-[16px] font-bold text-grad">หน้าชำระเงิน</h3>
                        <span class="chip bg-accent-light text-accent-ink">เหลือ {{ $holdMinutes }}:00</span>
                    </div>
                    <div class="space-y-3 p-5">
                        @forelse ($methods as $key => $m)
                            <div class="flex items-center gap-3 rounded-2xl border border-line bg-white/70 px-3.5 py-2.5">
                                <div class="flex -space-x-1.5">
                                    @foreach (array_slice($m['logos'], 0, 3) as $logo)
                                        <img src="{{ \App\Services\Payments\Omise\PaymentMethods::logoUrl($logo) }}" alt="" class="h-8 w-8 rounded-full border border-line bg-white object-contain p-1">
                                    @endforeach
                                </div>
                                <div class="min-w-0"><p class="font-medium text-ink">{{ $m['label'] }}</p><p class="text-[12.5px] text-muted">{{ $m['hint'] }}</p></div>
                            </div>
                        @empty
                            <p class="text-[14px] text-muted">โอนเงินตามบัญชีที่แจ้ง แล้วเจ้าหน้าที่ยืนยันการจองให้</p>
                        @endforelse
                        <p class="text-[12.5px] text-muted">การชำระเงินถือว่ายอมรับ <a href="{{ route('public.policy', 'terms') }}" class="text-brand-deep underline">ข้อกำหนดการใช้บริการ</a> และ <a href="{{ route('public.policy', 'refund') }}" class="text-brand-deep underline">นโยบายการยกเลิกและคืนเงิน</a></p>
                    </div>
                </div>
            </div>
        </section>

        {{-- เวลาเปิด + นโยบายย่อ --}}
        <section class="grid gap-4 lg:grid-cols-2">
            <div class="card overflow-hidden">
                <div class="card-head"><h2 class="font-display text-[17px] font-bold text-grad">เวลาเปิดให้จอง</h2></div>
                <ul class="divide-y divide-line text-[14px]">
                    @foreach ($hours as $h)
                        <li class="flex justify-between px-5 py-2.5"><span class="text-ink">{{ $h['day'] }}</span><span class="{{ $h['ranges'] ? 'text-ink' : 'text-muted' }}">{{ $h['ranges'] ? implode(', ', $h['ranges']) : 'ปิด' }}</span></li>
                    @endforeach
                </ul>
                @if ($c['hours_note'])<p class="border-t border-line px-5 py-3 text-[13px] text-muted">{{ $c['hours_note'] }}</p>@endif
            </div>
            <div class="card p-6">
                <h2 class="font-display text-[17px] font-bold text-grad">ยกเลิก เลื่อน และคืนเงิน</h2>
                <ul class="mt-3 space-y-2 text-[14px] leading-relaxed text-muted">
                    <li class="flex gap-2">@svg('lucide-check', 'mt-1 h-4 w-4 shrink-0 text-emerald-600') ไม่ชำระภายใน {{ $holdMinutes }} นาที การจองหมดอายุเอง ไม่มีการเรียกเก็บเงิน</li>
                    <li class="flex gap-2">@svg('lucide-check', 'mt-1 h-4 w-4 shrink-0 text-emerald-600') เลื่อนวันเวลาได้เองฟรีจนถึงเที่ยงคืนก่อนวันใช้บริการ</li>
                    <li class="flex gap-2">@svg('lucide-check', 'mt-1 h-4 w-4 shrink-0 text-emerald-600') ยิมให้บริการไม่ได้ คืนเงินเต็มจำนวนผ่านช่องทางเดิม</li>
                </ul>
                <a href="{{ route('public.policy', 'refund') }}" class="mt-4 inline-flex text-[14px] font-semibold text-brand-deep">อ่านนโยบายการยกเลิกและคืนเงินฉบับเต็ม →</a>
            </div>
        </section>
    </div>
</x-layouts.public-page>
