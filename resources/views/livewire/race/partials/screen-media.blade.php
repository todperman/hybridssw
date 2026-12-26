{{--
    รูปผู้แข่งบนจอในสนาม ทีมคู่ขึ้นสองคนคู่กัน คนที่ยังไม่มีรูปใช้อักษรแรกของชื่อ ทั้งใบไม่มีรูปเลยใช้เลข BIB
    รับ $entry ขนาดและการตัดเฉียงอยู่ที่ CSS ของที่วาง (.ls-hero .ls-row .ls-tile .ls-pass)
--}}
@php
    $people = $entry->athletes->sortBy('position')->values();
    $hasPhoto = $people->contains(fn ($a) => filled($a->photo));
@endphp
<div @class(['ls-media', 'is-pair' => $hasPhoto && $people->count() > 1])>
    @if ($hasPhoto || ! $entry->bib)
        @foreach ($hasPhoto ? $people : $people->take(1) as $a)
            @if ($a->photo)
                <img src="{{ $a->photoUrl() }}" alt="{{ $a->fullName() }}" loading="lazy" decoding="async">
            @else
                <span class="ls-initial" aria-hidden="true">{{ \App\Support\RaceAthletePhoto::initial($a->first_name) }}</span>
            @endif
        @endforeach
    @else
        <span class="ls-initial is-bib" aria-hidden="true">{{ $entry->bibLabel() }}</span>
    @endif
</div>
