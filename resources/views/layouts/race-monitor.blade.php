{{-- เลย์เอาต์พื้นเข้มเต็มจอ ของแดชบอร์ดทีมจัดงาน ผลสด และจอในสนาม ไม่มีเมนูของหน้าสาธารณะ --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="bg-[#041c28]">
    <head>
        @include('partials.head', ['title' => ($title ?? 'แดชบอร์ดงานแข่ง').' · Srisawan Hybrid'])
        <meta name="robots" content="noindex">
        @livewireStyles
        <script>
            // เวลาของคนที่ยังวิ่งอยู่ = เวลาเซิร์ฟเวอร์ตอนนี้ลบเวลาออกตัว (data-race-start) เดินเองทั้งหน้าด้วยนาฬิกาเดียว
            // ช่องเวลาใช้ wire:ignore ข้อมูลที่รีเฟรชเข้ามาจึงไม่เขียนทับ ไม่อย่างนั้นเลขจะกระโดดกลับไปมา
            // data-race-now คือเวลาเซิร์ฟเวอร์ตอนตอบ มาถึงช้ากว่าจริงเสมอ จึงใช้ค่าต่างที่มากที่สุด เลขขยับไปข้างหน้าได้อย่างเดียว
            (() => {
                let ahead = -Infinity, seen = null;
                const pad = (n) => String(n).padStart(2, '0');

                setInterval(() => {
                    const now = document.querySelector('[data-race-now]')?.dataset.raceNow;

                    if (now && now !== seen) {
                        seen = now;
                        ahead = Math.max(ahead, Number(now) - performance.now());
                    }

                    if (ahead === -Infinity) return;

                    document.querySelectorAll('[data-race-start]').forEach((el) => {
                        const s = Math.max(0, Math.floor((performance.now() + ahead - Number(el.dataset.raceStart)) / 1000));
                        const h = Math.floor(s / 3600);
                        const m = Math.floor((s % 3600) / 60);
                        const text = h ? `${h}:${pad(m)}:${pad(s % 60)}` : `${m}:${pad(s % 60)}`;

                        if (el.textContent !== text) el.textContent = text;
                    });
                }, 100);
            })();
        </script>
    </head>
    <body class="monitor-page font-sans antialiased">
        {{ $slot }}
        @livewireScripts
    </body>
</html>
