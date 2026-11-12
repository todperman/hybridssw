@props(['class' => ''])

{{-- ลิงก์หน้าสาธารณะ ใช้ทั้งหน้าเข้าสู่ระบบ ท้ายหน้าแอป และท้ายหน้าสาธารณะ --}}
<nav {{ $attributes->merge(['class' => 'flex flex-wrap items-center gap-x-4 gap-y-1.5 text-[12.5px] '.$class]) }} aria-label="ข้อมูลผู้ให้บริการ">
    <a href="{{ route('public.services') }}" class="hover:text-brand-deep hover:underline">บริการและราคา</a>
    <a href="{{ route('public.contact') }}" class="hover:text-brand-deep hover:underline">ติดต่อเรา</a>
    <a href="{{ route('public.policy', 'refund') }}" class="hover:text-brand-deep hover:underline">การยกเลิกและคืนเงิน</a>
    <a href="{{ route('public.policy', 'privacy') }}" class="hover:text-brand-deep hover:underline">ความเป็นส่วนตัว</a>
    <a href="{{ route('public.policy', 'terms') }}" class="hover:text-brand-deep hover:underline">ข้อกำหนดการใช้บริการ</a>
</nav>
