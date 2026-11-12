<x-filament-panels::page>
    @php($missing = $this->missingItems())
    <div class="rounded-xl px-4 py-3 text-sm" style="{{ $missing ? 'background:#fff7ed;color:#9a3412;border:1px solid #fed7aa' : 'background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0' }}">
        @if ($missing)
            ยังขาดข้อมูลที่ผู้ตรวจร้านค้าต้องเห็น: <strong>{{ implode(', ', $missing) }}</strong>
        @else
            ข้อมูลติดต่อครบ · หน้าที่ส่งให้ผู้ตรวจ:
            <a href="{{ route('public.services') }}" target="_blank" style="text-decoration:underline">บริการและราคา</a> ·
            <a href="{{ route('public.contact') }}" target="_blank" style="text-decoration:underline">ติดต่อเรา</a> ·
            <a href="{{ route('public.policy', 'refund') }}" target="_blank" style="text-decoration:underline">ยกเลิกและคืนเงิน</a> ·
            <a href="{{ route('public.policy', 'privacy') }}" target="_blank" style="text-decoration:underline">ความเป็นส่วนตัว</a> ·
            <a href="{{ route('public.policy', 'terms') }}" target="_blank" style="text-decoration:underline">ข้อกำหนด</a>
        @endif
    </div>

    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}

        <x-filament::button type="submit" wire:loading.attr="disabled">บันทึก</x-filament::button>
    </form>
</x-filament-panels::page>
