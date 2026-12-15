{{-- เลย์เอาต์พื้นเข้มเต็มจอ ของแดชบอร์ดทีมจัดงาน ผลสด และจอในสนาม ไม่มีเมนูของหน้าสาธารณะ --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="bg-[#041c28]">
    <head>
        @include('partials.head', ['title' => ($title ?? 'แดชบอร์ดงานแข่ง').' · Srisawan Hybrid'])
        <meta name="robots" content="noindex">
        @livewireStyles
        <script>
            // เวลาของคนที่ยังวิ่งอยู่: เดินเองทุกวินาทีจากค่าที่เซิร์ฟเวอร์ส่งมา ใช้นาฬิกาเดียวทั้งหน้า
            document.addEventListener('alpine:init', () => {
                const tick = Alpine.reactive({ t: performance.now() });
                setInterval(() => { tick.t = performance.now(); }, 1000);
                Alpine.data('raceElapsed', (ms) => ({
                    ms,
                    t0: performance.now(),
                    get text() {
                        const s = Math.max(0, Math.floor((this.ms + tick.t - this.t0) / 1000));
                        const pad = (n) => String(n).padStart(2, '0');
                        const h = Math.floor(s / 3600);
                        const m = Math.floor((s % 3600) / 60);
                        return h ? `${h}:${pad(m)}:${pad(s % 60)}` : `${m}:${pad(s % 60)}`;
                    },
                }));
            });
        </script>
    </head>
    <body class="monitor-page font-sans antialiased">
        {{ $slot }}
        @livewireScripts
    </body>
</html>
