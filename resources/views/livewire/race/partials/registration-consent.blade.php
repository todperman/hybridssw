{{--
    ขั้นที่ 3 ของการสมัคร เมื่องานตั้งแบบรับทราบความเสี่ยงไว้
    1) อ่านกติกาจนจบแล้วยอมรับ  2) เซ็นแบบของคนที่เซ็นที่นี่  3) คนที่เหลือเซ็นเองผ่านลิงก์
--}}
@php
    $signers = $this->signers();
    $linkSigners = $this->linkSigners();
    $nameOf = fn (int $i) => trim(($athletes[$i]['first_name'] ?? '').' '.($athletes[$i]['last_name'] ?? ''));
    $free = $q['amount'] <= 0;
    $holdMinutes = $race->consentHoldMinutes();
    $holdText = $holdMinutes % 60 === 0 ? ($holdMinutes / 60).' ชั่วโมง' : $holdMinutes.' นาที';
    $waitingNames = collect($linkSigners)->map(fn ($i) => $nameOf($i))->implode(' และ ');
    $guardian = $this->guardianMode();
    $self = $this->registrantRaces();
@endphp

@php
    $acceptLabel = 'ฉันอ่านและยอมรับกติกาการแข่งขันและนโยบายการยกเลิกและคืนเงิน'.match (true) {
        $guardian => ' และในฐานะผู้ปกครอง รับรองแทนผู้แข่งตามข้อรับรองของผู้แข่ง',
        $self => ' และรับรองตามข้อรับรองของผู้แข่ง',
        default => '',
    };
@endphp
@include('race.partials.rules-read', ['acceptLabel' => $acceptLabel])

{{-- แบบรับทราบความเสี่ยง --}}
<section class="space-y-4" aria-labelledby="consent-heading">
    <div class="pt-2">
        <h2 id="consent-heading" class="font-display text-[20px] font-extrabold leading-snug text-ink">แบบรับทราบความเสี่ยงและยืนยันเข้าร่วมการแข่งขัน</h2>
        <p class="mt-1 text-[14.5px] leading-relaxed text-muted">
            @if ($guardian)
                ผู้ปกครองเซ็นแทนเด็กคนละหนึ่งแบบ อ่านแต่ละแบบให้จบแล้วเซ็นก่อนกด{{ $free ? 'ยืนยันสิทธิ์' : 'ชำระเงิน' }}
            @elseif ($linkSigners && $signers)
                ผู้แข่งทุกคนเซ็นแบบของตัวเอง คุณเซ็นของคุณที่นี่ {{ $waitingNames }} เซ็นเองผ่านลิงก์ เซ็นครบทุกคนแล้วจึง{{ $free ? 'ยืนยันสิทธิ์' : 'ชำระเงิน' }}ได้
            @elseif ($linkSigners)
                {{ $waitingNames }} อ่านและเซ็นแบบของตัวเองผ่านลิงก์ที่ระบบส่งให้ เซ็นครบแล้วคุณจึง{{ $free ? 'ยืนยันสิทธิ์' : 'ชำระเงิน' }}ได้
            @else
                อ่านให้จบ ติ๊กยอมรับ แล้วเซ็นชื่อก่อน{{ $free ? 'ยืนยันสิทธิ์' : 'ชำระเงิน' }}
            @endif
        </p>
    </div>

    @foreach ($signers as $i => $requirement)
        @include('race.partials.consent-sign', [
            'prefix' => 'consents.'.$i,
            'requirement' => $requirement,
            'athleteName' => $nameOf($i),
            'categoryName' => $category->name,
            'form' => $consents[$i] ?? [],
            'shareFrom' => $i > 0 && $guardian ? $nameOf(0) : null,
        ])
    @endforeach

    @foreach ($linkSigners as $i)
        @php($minor = \App\Models\RaceAthlete::requirementFor(false, \App\Support\RaceAthleteForm::birthDate($athletes[$i])) === \App\Models\RaceConsent::SELF_GUARDIAN)
        <article class="card flex items-start gap-4 p-5" wire:key="consent-link-{{ $i }}">
            <span class="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-mist text-brand-deep">@svg('lucide-send', 'h-5 w-5')</span>
            <div class="min-w-0">
                <p class="font-display text-[16.5px] font-bold text-ink">{{ $nameOf($i) }}</p>
                <p class="mt-0.5 text-[14px] leading-relaxed text-muted">
                    เซ็นแบบของตัวเองผ่านลิงก์ ระบบส่งไปที่ <span class="font-medium text-ink">{{ $athletes[$i]['email'] ?? '' }}</span> ทันทีหลังกดยืนยัน
                    อยู่ด้วยกันตอนนี้ก็ให้เซ็นบนเครื่องนี้ได้จากหน้าใบสมัคร หรือคัดลอกลิงก์ ให้สแกน QR ก็ได้
                </p>
                @if ($minor)
                    <p class="mt-1.5 flex items-start gap-1.5 text-[13.5px] text-amber-800">@svg('lucide-users', 'mt-0.5 h-4 w-4 shrink-0') อายุยังไม่ถึง 20 ปี ผู้ปกครองต้องเซ็นร่วมด้วยตอนเปิดลิงก์</p>
                @endif
            </div>
        </article>
    @endforeach
</section>

<div class="flex flex-col-reverse gap-3 pt-1 sm:flex-row sm:items-center sm:justify-between">
    <button type="button" wire:click="back(2)" class="btn-ghost">ย้อนกลับ</button>
    <button type="button" wire:loading.attr="disabled" class="race-cta"
            x-on:click="$wire.submit().then(() => $nextTick(() => document.querySelector('.field-error')?.scrollIntoView({ behavior: 'smooth', block: 'center' })))">
        <span wire:loading.remove wire:target="submit">
            @if ($linkSigners)
                {{ $signers ? 'เซ็นและส่งลิงก์ให้'.(count($linkSigners) === 1 && $category->isTeam() ? 'คู่' : 'ผู้แข่ง').'เซ็น' : 'ยืนยันและส่งลิงก์ให้ผู้แข่งเซ็น' }}
            @else
                {{ $free ? 'ยืนยันสิทธิ์เข้าร่วมฟรี' : 'เซ็นและไปชำระเงิน' }}
            @endif
        </span>
        <span wire:loading wire:target="submit">กำลังบันทึก…</span>
    </button>
</div>
<p class="text-center text-[13px] leading-relaxed text-muted">
    @if ($linkSigners)
        ระบบกันที่ไว้ให้ {{ $holdText }} ระหว่างรอ {{ $waitingNames }} เซ็น เซ็นครบแล้ว{{ $free ? 'ยืนยันสิทธิ์ทันที' : 'ชำระภายใน '.$race->hold_minutes.' นาที' }}
    @elseif (! $free)
        ระบบจะกันที่ไว้ให้ {{ $race->hold_minutes }} นาทีระหว่างชำระเงิน
    @endif
</p>
