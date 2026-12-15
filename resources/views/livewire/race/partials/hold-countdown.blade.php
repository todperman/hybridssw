{{-- นับถอยหลังเวลาที่กันที่ไว้ เกินชั่วโมงแสดง ชม:นาที:วินาที --}}
<span x-data="{
          end: {{ $until->getTimestampMs() }},
          left: '',
          tick() {
              const s = Math.max(0, Math.floor((this.end - Date.now()) / 1000));
              const p = (n) => String(n).padStart(2, '0');
              const h = Math.floor(s / 3600);
              this.left = (h > 0 ? h + ':' + p(Math.floor((s % 3600) / 60)) : p(Math.floor(s / 60))) + ':' + p(s % 60);
          },
      }"
      x-init="tick(); setInterval(() => tick(), 1000)"
      title="กันที่ไว้ถึง {{ \App\Support\ThaiDate::shortTime($until) }}"
      class="chip bg-accent-light font-display text-sm tabular-nums text-accent-ink">
    เหลือ <span class="ml-1" x-text="left"></span>
</span>
