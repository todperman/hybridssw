{{-- ตารางน้ำหนัก: แถว = สถานี คอลัมน์ = กลุ่มประเภทที่ใช้น้ำหนักเหมือนกัน --}}
<table class="w-full min-w-[36rem] text-[14px]">
    <thead class="bg-mist/70 text-[12.5px] font-semibold text-muted">
        <tr>
            <th class="px-5 py-3 text-start">สถานี</th>
            <th class="px-4 py-3 text-start">ระยะ / จำนวน</th>
            @foreach ($columns as $col)
                <th class="px-4 py-3 text-start">{{ $col['label'] }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody class="divide-y divide-line">
        @foreach ($race->stationList() as $i => $s)
            <tr>
                <td class="px-5 py-3">
                    <span class="font-semibold text-ink">{{ $i + 1 }}. {{ $s['name'] }}</span>
                    <span class="block text-[12.5px] text-muted">{{ $s['thai'] ?? '' }}</span>
                </td>
                <td class="px-4 py-3 text-ink">{{ $s['spec'] ?? '-' }}</td>
                @foreach ($columns as $col)
                    <td class="px-4 py-3 font-medium text-ink">{{ filled($col['weights'][$s['key']] ?? null) ? $col['weights'][$s['key']] : '-' }}</td>
                @endforeach
            </tr>
        @endforeach
    </tbody>
</table>
