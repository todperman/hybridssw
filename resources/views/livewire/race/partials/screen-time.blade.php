{{-- เวลาของแถว: เข้าเส้นชัยแล้วเป็นเวลารวม กำลังแข่งเดินเองทุกวินาที รับ $r --}}
@if ($r['status'] === 'finished')
    <span wire:key="t{{ $slot ?? '' }}-{{ $r['entry']->id }}-done" class="ls-clock">{{ \App\Support\RaceCourse::clock($r['total_ms']) }}</span>
@elseif ($r['elapsed_ms'] !== null)
    <span wire:key="t{{ $slot ?? '' }}-{{ $r['entry']->id }}-run" class="ls-clock is-running" x-data="raceElapsed({{ (int) $r['elapsed_ms'] }})" x-text="text">{{ \App\Support\RaceCourse::clock($r['elapsed_ms']) }}</span>
@endif
