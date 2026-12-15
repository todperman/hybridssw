{{--
    ประเภทและราคาแบบ "บัตรผ่าน" หนึ่งใบต่อกลุ่ม (เดี่ยว · คู่ · เด็ก) แทนการ์ดแยกทุกประเภท
    ส่วนบน: ราคาต่อคนและสิ่งที่ได้ ส่วนล่างหลังรอยปรุ: ประเภทย่อยที่กดสมัครได้ (ชาย หญิง ผสม)
    ทุกบรรทัดมาจากการตั้งค่างานแข่ง ไม่มีข้อความขายที่ระบบไม่รู้จริง
    การ์ดใช้ subgrid รอยปรุของทุกใบจึงอยู่แนวเดียวกันเหมือนตั๋วที่ฉีกเป็นแถบ

    ใช้ทั้งหน้าโปรโมตและขั้นที่ 1 ของฟอร์มสมัคร
    รับ: $race, $cards (category, price, remaining), $state
         $mode   'link' (หน้าโปรโมต: แถวเป็นลิงก์ไปฟอร์ม) หรือ 'choose' (ฟอร์ม: แถวเรียก chooseCategory)
         $columns คลาสคอลัมน์เอง ถ้าที่วางแคบกว่าหน้าจอ (ไม่ส่ง = 2 คอลัมน์ที่ md สามคอลัมน์ที่ lg)
--}}
@php
    $groups = $cards->groupBy(fn ($c) => $c['category']->requiresGuardian() ? 'youth' : 'adult-'.$c['category']->team_size)->values();
    $perHead = fn ($c) => $c['category']->perPerson($c['price']['price']);
    // ราคาต่อคนของประเภทเดี่ยวผู้ใหญ่ ประเภททีมที่ถูกกว่าต่อคนได้บัตรสีเข้ม (ไม่ขึ้นป้ายส่วนต่าง เจ้าของงานให้เอาออก 15 ธ.ค. 2569)
    $soloFrom = $cards->filter(fn ($c) => ! $c['category']->isTeam() && ! $c['category']->requiresGuardian() && $c['price']['price'] > 0)->map($perHead)->min();
    $topPrize = $race->prizeList() ? max($race->prizeList()) : null;
    $stations = count($race->stationList());
    $open = $state === 'open';
    $mode ??= 'link';
    $choose = $mode === 'choose';
    $genderIcon = fn ($c) => match ($c->gender_rule?->value) {
        'male' => 'lucide-mars',
        'female' => 'lucide-venus',
        'mixed' => 'lucide-venus-and-mars',
        default => $c->isTeam() ? 'lucide-users' : 'lucide-user',
    };
@endphp

<div @class([
    'grid gap-x-5 gap-y-6',
    $columns ?? '' => filled($columns ?? null),
    'md:grid-cols-2' => blank($columns ?? null) && $groups->count() > 1,
    'lg:grid-cols-3' => blank($columns ?? null) && $groups->count() > 2,
    'mx-auto max-w-md' => $groups->count() === 1,
])>
    @foreach ($groups as $group)
        @php
            $head = $group->first()['category'];
            $youth = $head->requiresGuardian();
            $label = $youth ? 'เด็ก' : $head->formatLabel();
            $prices = $group->map($perHead)->unique()->values();
            $from = $prices->min();
            $wasList = $group->map(fn ($c) => $c['price']['was'] ? $c['category']->perPerson($c['price']['was']) : null)->unique()->values();
            $sharedWas = $wasList->count() === 1 ? $wasList->first() : null;
            $teamTotals = $group->filter(fn ($c) => $c['category']->isTeam())->map(fn ($c) => (float) $c['price']['price'])->unique();
            $save = ! $youth && $head->isTeam() && $soloFrom && $from > 0 && $from < $soloFrom ? $soloFrom - $from : 0;
            $featured = $save > 0;
            $allFull = $group->every(fn ($c) => $c['remaining'] !== null && $c['remaining'] <= 0);
            $ages = $group->map(fn ($c) => $c['category']->ageLabel())->unique();
            // จำนวนรับของรุ่น (ผู้ใหญ่เดี่ยว ผู้ใหญ่คู่ เด็ก) ใช้ร่วมกันทุกแถวในบัตร
            $divisionCap = $race->divisionCapacity($head->division());
            $divisionLeft = $divisionCap !== null ? $race->divisionRemaining($head->division()) : null;
            $divisionUnit = $group->every(fn ($c) => $c['category']->isTeam()) ? 'ทีม' : ($group->contains(fn ($c) => $c['category']->isTeam()) ? 'ที่ ลงเดี่ยวหรือคู่' : 'คน');

            $features = array_values(array_filter([
                $divisionCap ? 'รับ '.number_format($divisionCap).' '.$divisionUnit.($divisionLeft > 0 && $divisionLeft <= 20 ? ' · เหลือ '.$divisionLeft : '') : null,
                $youth
                    ? ($ages->count() === 1 ? $ages->first().' ณ วันแข่ง' : null)
                    : ($head->isTeam()
                        ? 'ทีมละ '.$head->team_size.' คน สมัครและชำระในใบเดียว'
                        : 'ลุยคนเดียวครบ '.$stations.' สถานี วิ่งรวม '.$race->totalRunKm().' กม.'),
                $youth ? 'น้ำหนักอุปกรณ์เบากว่าผู้ใหญ่' : null,
                $youth ? 'ผู้ปกครองเป็นผู้สมัครและยอมรับกติกาแทน' : null,
                $youth && $group->contains(fn ($c) => $c['category']->isTeam() && $c['category']->gender_rule?->value === 'open')
                    ? 'คู่เด็กจับคู่ได้ไม่จำกัดเพศ' : null,
                ! $youth && $head->isTeam() ? 'คู่ได้ลิงก์ยืนยันข้อมูลของตัวเองทางอีเมล' : null,
                ! $youth && $ages->count() === 1 ? $ages->first().' ณ วันแข่ง' : null,
                $topPrize && $group->contains(fn ($c) => $c['category']->awards_prizes)
                    ? 'ชิงเงินรางวัล Overall สูงสุด ฿'.number_format($topPrize) : null,
                $race->ageGroupList() && $group->every(fn ($c) => $c['category']->age_grouped) ? 'จัดอันดับแยกตามกลุ่มอายุ' : null,
                $race->givesShirt() ? 'เสื้อที่ระลึก' : null,
            ]));
        @endphp

        <article @class(['race-pass row-span-5 grid grid-rows-subgrid gap-y-0', 'is-featured' => $featured, 'opacity-75' => $allFull])>
            {{-- 1 ชื่อกลุ่ม --}}
            <header class="flex items-start justify-between gap-3 px-6 pt-6 sm:px-7 sm:pt-7">
                <div class="flex items-center gap-3">
                    <span @class([
                        'grid h-10 w-10 shrink-0 place-items-center rounded-[14px]',
                        'bg-accent text-ink' => $youth,
                        'bg-white/10 text-accent ring-1 ring-white/15' => $featured,
                        'bg-[#041c28] text-white' => ! $youth && ! $featured,
                    ])>@svg($youth ? 'lucide-baby' : ($head->isTeam() ? 'lucide-users' : 'lucide-user'), 'h-[19px] w-[19px]', ['stroke-width' => '1.9'])</span>
                    <h3 class="font-display text-[23px] font-extrabold leading-none">{{ $label }}</h3>
                </div>
                @if ($allFull)
                    <span class="chip shrink-0 bg-red-50 text-red-700">เต็มแล้ว</span>
                @endif
            </header>

            {{-- 2 ราคาต่อคน --}}
            <div class="px-6 pt-6 sm:px-7">
                @if ($from <= 0)
                    <p class="flex flex-wrap items-baseline gap-x-2.5">
                        <span class="race-pass-price {{ $featured ? 'text-accent' : 'text-emerald-700' }}">ฟรี</span>
                        @if ($sharedWas)
                            <span class="text-[18px] font-semibold text-muted line-through decoration-2">฿{{ number_format($sharedWas) }}</span>
                            <span class="race-pass-unit">ต่อคน</span>
                        @endif
                    </p>
                @else
                    <p class="flex flex-wrap items-baseline gap-x-2">
                        @if ($prices->count() > 1)<span class="race-pass-unit">เริ่ม</span>@endif
                        <span class="race-pass-price"><span class="race-pass-baht">฿</span>{{ number_format($from) }}</span>
                        @if ($sharedWas)
                            <span class="text-[18px] font-semibold text-muted line-through decoration-2">฿{{ number_format($sharedWas) }}</span>
                        @endif
                        <span class="race-pass-unit">ต่อคน</span>
                    </p>
                    @if ($teamTotals->count() === 1)
                        <p class="race-pass-note mt-2">ทีม {{ $head->team_size }} คน ชำระรวม ฿{{ number_format($teamTotals->first()) }}</p>
                    @endif
                @endif
            </div>

            {{-- 3 สิ่งที่ได้ --}}
            <ul class="space-y-2.5 px-6 pb-2 pt-6 sm:px-7">
                @foreach ($features as $f)
                    <li class="flex gap-2.5 text-[14.5px] leading-snug">
                        @svg('lucide-check', 'race-pass-tick mt-[3px] h-4 w-4 shrink-0', ['stroke-width' => '2.6'])
                        <span>{{ $f }}</span>
                    </li>
                @endforeach
            </ul>

            {{-- 4 รอยปรุ --}}
            <div class="race-pass-cut" aria-hidden="true"></div>

            {{-- 5 ประเภทย่อย กดสมัคร (หรือเลือกในฟอร์ม) ทีละแถว --}}
            <ul class="space-y-2 px-4 pb-4 sm:px-5 sm:pb-5">
                @foreach ($group as $card)
                    @php
                        $c = $card['category'];
                        $p = $card['price'];
                        $full = $card['remaining'] !== null && $card['remaining'] <= 0;
                        $name = ! $youth && str_starts_with($c->name, $label.' ') ? trim(mb_substr($c->name, mb_strlen($label) + 1)) : $c->name;
                        $meta = array_values(array_filter([
                            $youth ? null : $c->description,
                            $prices->count() > 1 && $p['price'] > 0 ? '฿'.number_format($c->perPerson($p['price'])).' ต่อคน' : null,
                            $p['label'] ? $p['label'].($p['until'] ? ' ถึง '.\App\Support\ThaiDate::shortTime($p['until']) : '').($p['left'] !== null ? ' เหลือ '.$p['left'].' '.($c->isTeam() ? 'ทีม' : 'ที่') : '') : null,
                            // ประเภทที่จำกัดจำนวนแยก หรือที่ว่างรวมของงานใกล้หมด
                            ! $full && $card['remaining'] !== null && ($c->capacity !== null || $card['remaining'] <= 10) ? 'เหลือ '.$card['remaining'].' '.($c->isTeam() ? 'ทีม' : 'ที่') : null,
                        ]));
                        $rowWas = ! $sharedWas && $p['was'] ? $c->perPerson($p['was']) : null;
                        $live = $open && ! $full;
                        $tag = $live ? ($choose ? 'button' : 'a') : 'div';
                    @endphp
                    <li>
                        <{{ $tag }}
                            @if ($live && $choose) type="button" wire:click="chooseCategory({{ $c->id }})" wire:key="cat-{{ $c->id }}" aria-label="เลือก {{ $c->name }}"
                            @elseif ($live) href="{{ route('race.register', ['slug' => $race->slug, 'category' => $c->id]) }}" aria-label="สมัคร {{ $c->name }}" @endif
                            @class(['race-pass-option group', 'w-full text-start' => $choose, 'is-live' => $live])>
                            <span class="race-pass-option-icon">@svg($youth ? ($c->isTeam() ? 'lucide-users' : 'lucide-user') : $genderIcon($c), 'h-[17px] w-[17px]', ['stroke-width' => '2'])</span>
                            <span class="min-w-0 flex-1">
                                <span class="block font-display text-[16px] font-bold leading-tight">{{ $name }}</span>
                                @if ($meta || $rowWas)
                                    <span class="race-pass-option-meta mt-0.5 block">
                                        @if ($rowWas)<span class="line-through">฿{{ number_format($rowWas) }}</span> ต่อคน{{ $meta ? ' · ' : '' }}@endif{{ implode(' · ', $meta) }}
                                    </span>
                                @endif
                            </span>
                            @if ($full)
                                <span class="chip shrink-0 bg-red-50 text-red-700">เต็มแล้ว</span>
                            @elseif ($live)
                                <span class="race-pass-go">
                                    {{ $choose ? 'เลือก' : 'สมัคร' }}
                                    @svg('lucide-chevron-right', 'h-4 w-4 transition-transform duration-200 motion-safe:group-hover:translate-x-0.5', ['stroke-width' => '2.4'])
                                </span>
                            @endif
                        </{{ $tag }}>
                    </li>
                @endforeach
            </ul>
        </article>
    @endforeach
</div>
