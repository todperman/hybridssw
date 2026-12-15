{{-- ข้อความแบบรับทราบความเสี่ยง ส่วนที่ต้องอ่าน (ใช้ทั้งกล่องอ่านก่อนเซ็นและหน้าพิมพ์) --}}
<div class="space-y-3 text-[14.5px] leading-[1.8] text-ink">
    <header class="text-center">
        <p class="font-display text-[16.5px] font-extrabold leading-snug">แบบรับทราบความเสี่ยงและยืนยันเข้าร่วมการแข่งขัน</p>
        <p class="mt-0.5 text-[13px] leading-snug text-muted">{{ $race->consentHeading() }}</p>
    </header>
    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 rounded-xl border border-line bg-white px-4 py-2.5 text-[14px] leading-snug">
        <dt class="text-muted">ชื่อ–นามสกุลผู้เข้าแข่งขัน</dt>
        <dd class="font-semibold">{{ $athleteName }}</dd>
        <dt class="text-muted">ประเภทการแข่งขัน</dt>
        <dd class="font-semibold">{{ $categoryName }}</dd>
    </dl>
    @foreach ($race->consentParagraphs() as $paragraph)
        <p class="indent-8">{{ $paragraph }}</p>
    @endforeach
</div>
