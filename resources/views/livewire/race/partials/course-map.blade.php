{{--
    แผนที่สนาม: หนึ่งช่องต่อหนึ่งสถานี จุดขาวหนึ่งจุดคือหนึ่งใบสมัครที่กำลังแข่ง (คู่นับเป็นหนึ่ง)
    แถวบนคือกำลังวิ่งมา แถวล่างคืออยู่ในสถานี สถานีที่ไม่มีเครื่องอ่านรวมอยู่ในช่วงวิ่ง
    รับ $legs จาก RaceLiveBoard::legs()
--}}
<ol class="course-map" style="--legs: {{ count($legs) }}">
    @foreach ($legs as $leg)
        <li class="course-leg">
            <p class="course-leg-title">{{ $leg['title'] }}</p>
            @foreach (['run' => 'lucide-footprints', 'station' => 'lucide-dumbbell'] as $key => $icon)
                @if ($seg = $leg[$key])
                    <div @class(['course-lane', 'is-station' => $key === 'station', 'is-empty' => ! $seg['count']])>
                        @svg($icon, 'h-3.5 w-3.5 shrink-0 text-[var(--m-muted)]')
                        <span class="sr-only">{{ $key === 'station' ? 'อยู่ในสถานี' : $seg['label'] }}</span>
                        <span class="course-dots" aria-hidden="true">@for ($i = 0; $i < min($seg['count'], 30); $i++)<i></i>@endfor</span>
                        <span class="course-count">{{ $seg['count'] }}</span>
                    </div>
                @endif
            @endforeach
        </li>
    @endforeach
</ol>
<p class="mt-3 text-[13px] text-[var(--m-muted)]">หนึ่งจุดคือหนึ่งคนหรือหนึ่งทีม @svg('lucide-footprints', 'inline h-3.5 w-3.5') กำลังวิ่งไปจุดนั้น @svg('lucide-dumbbell', 'inline h-3.5 w-3.5') อยู่ในสถานี</p>
