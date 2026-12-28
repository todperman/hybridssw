{{-- เวลาของแถว: เข้าเส้นชัยแล้วเป็นเวลารวม กำลังแข่งเดินเอง (ตัวเดินอยู่ใน layouts/race-monitor) เวลาออกตัวเปลี่ยนได้ช่องใหม่ รับ $r --}}
@if ($r['status'] === 'finished')
    <span wire:key="t{{ $slot ?? '' }}-{{ $r['entry']->id }}-done" class="ls-clock">{{ \App\Support\RaceCourse::clock($r['total_ms']) }}</span>
@elseif ($r['elapsed_ms'] !== null)
    <span wire:key="t{{ $slot ?? '' }}-{{ $r['entry']->id }}-{{ $r['start_at']->getTimestampMs() }}" wire:ignore data-race-start="{{ $r['start_at']->getTimestampMs() }}" class="ls-clock is-running">{{ \App\Support\RaceCourse::clock($r['elapsed_ms']) }}</span>
@endif
