{{-- เลย์เอาต์โต๊ะทำงานวันแข่ง (ลงทะเบียนการ์ด) พื้นสว่าง ตัวใหญ่ อ่านกลางแจ้งได้ ไม่มีเมนูของหน้าสาธารณะ --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head', ['title' => ($title ?? 'ลงทะเบียนการ์ด').' · Srisawan Hybrid'])
        <meta name="robots" content="noindex">
        @livewireStyles
    </head>
    <body class="desk-page font-sans antialiased">
        {{ $slot }}
        @livewireScripts
    </body>
</html>
