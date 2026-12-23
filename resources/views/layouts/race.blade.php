{{-- เลย์เอาต์ของงานแข่ง: แถบหัวสีเข้ม เมนูของงาน และท้ายหน้าที่มีข้อมูลติดต่อครบ (หน้าสาธารณะ + หน้าของผู้สมัคร) --}}
@php($race ??= null)
@php($title ??= $race?->title() ?? 'Srisawan Hybrid Race')
{{-- บัญชีเดียวกันใช้ฝั่งยิมได้ เทรนเนอร์ไปหน้าของเทรนเนอร์ ที่เหลือไปหน้าจอง (ยังไม่เป็นสมาชิก ระบบพาไปหน้าเริ่มใช้ยิม) --}}
@php($gymUrl = auth()->user()?->trainer ? route('dashboard') : route('member.book'))
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head', ['title' => $title.' · Srisawan Hybrid'])
        @if (! empty($description))
            <meta name="description" content="{{ $description }}">
            <meta property="og:description" content="{{ $description }}">
        @endif
        <meta property="og:type" content="website">
        <meta property="og:title" content="{{ $title }}">
        @if (! empty($ogImage))<meta property="og:image" content="{{ url($ogImage) }}">@endif
        @if (! empty($noindex))<meta name="robots" content="noindex">@endif
        @livewireStyles
    </head>
    <body class="font-sans text-ink antialiased">
        <div class="flex min-h-screen flex-col bg-paper" x-data="{ menu: false }">
            <header class="sticky top-0 z-40 border-b border-white/10 bg-[#041c28]/90 text-white backdrop-blur-md">
                <div class="mx-auto flex h-16 max-w-6xl items-center justify-between gap-3 px-4 sm:px-6">
                    <a href="{{ $race ? $race->url() : route('race.index') }}" class="flex min-w-0 items-center gap-3">
                        <img src="{{ asset('img/brand-light.png') }}" alt="Hybrid SSW" class="h-8 w-auto shrink-0">
                        <span class="hidden h-6 w-px bg-white/20 sm:block"></span>
                        <span class="race-kicker hidden truncate text-white/80 sm:block">Hybrid Race{{ $race ? ' · '.$race->edition : '' }}</span>
                    </a>

                    @if ($race)
                        <nav class="hidden items-center gap-0.5 xl:flex" aria-label="เมนูงานแข่ง">
                            @foreach ($race->navLinks() as [$hash, $label])
                                <a href="{{ $race->url().$hash }}" class="whitespace-nowrap rounded-full px-3 py-2 text-sm font-medium text-white/75 transition hover:bg-white/10 hover:text-white">{{ $label }}</a>
                            @endforeach
                            <a href="{{ route('race.rules', $race->slug) }}" class="whitespace-nowrap rounded-full px-3 py-2 text-sm font-medium transition {{ request()->routeIs('race.rules') ? 'bg-white/15 text-white' : 'text-white/75 hover:bg-white/10 hover:text-white' }}">กติกา</a>
                        </nav>
                    @endif

                    <div class="flex shrink-0 items-center gap-2">
                        @auth
                            @if (! auth()->user()->role?->canAccessAdminPanel())
                                <a href="{{ $gymUrl }}" class="hidden whitespace-nowrap rounded-full px-4 py-2 text-sm font-medium text-white/85 hover:bg-white/10 md:inline-flex">จองยิม</a>
                            @endif
                            <a href="{{ route('race.my') }}" class="hidden whitespace-nowrap rounded-full px-4 py-2 text-sm font-medium text-white/85 hover:bg-white/10 sm:inline-flex">งานแข่งของฉัน</a>
                            <form method="POST" action="{{ route('race.logout') }}" class="hidden sm:block">
                                @csrf
                                <button type="submit" class="whitespace-nowrap rounded-full px-3 py-2 text-sm text-white/60 hover:bg-white/10 hover:text-white">ออกจากระบบ</button>
                            </form>
                        @else
                            <a href="{{ route('login') }}" class="hidden whitespace-nowrap rounded-full px-4 py-2 text-sm font-medium text-white/85 hover:bg-white/10 sm:inline-flex">เข้าสู่ระบบ</a>
                        @endauth
                        @if ($race && $race->isOpen() && ! request()->routeIs('race.register', 'race.entry', 'race.athlete'))
                            <a href="{{ route('race.register', $race->slug) }}" class="inline-flex min-h-[40px] items-center whitespace-nowrap rounded-full bg-accent px-4 text-sm font-bold text-ink transition hover:bg-accent-light">สมัครแข่ง</a>
                        @endif
                        <button type="button" class="grid h-10 w-10 place-items-center rounded-full text-white hover:bg-white/10 xl:hidden" @click="menu = ! menu" aria-label="เมนู">
                            @svg('lucide-menu', 'h-5 w-5')
                        </button>
                    </div>
                </div>
                <div x-show="menu" x-cloak @click.outside="menu = false" class="border-t border-white/10 bg-[#041c28] px-4 py-3 xl:hidden">
                    <div class="flex flex-col gap-1 text-[15px]">
                        @if ($race)
                            @foreach ($race->navLinks() as [$hash, $label])
                                <a href="{{ $race->url().$hash }}" @click="menu = false" class="rounded-xl px-3 py-2.5 text-white/85 hover:bg-white/10">{{ $label }}</a>
                            @endforeach
                            <a href="{{ route('race.rules', $race->slug) }}" class="rounded-xl px-3 py-2.5 text-white/85 hover:bg-white/10">กติกาการแข่งขัน</a>
                        @endif
                        @auth
                            <a href="{{ route('race.my') }}" class="rounded-xl px-3 py-2.5 text-white/85 hover:bg-white/10">งานแข่งของฉัน</a>
                            @if (! auth()->user()->role?->canAccessAdminPanel())
                                <a href="{{ $gymUrl }}" class="rounded-xl px-3 py-2.5 text-white/85 hover:bg-white/10">จองยิมด้วยบัญชีนี้</a>
                            @endif
                            <form method="POST" action="{{ route('race.logout') }}">
                                @csrf
                                <button type="submit" class="w-full rounded-xl px-3 py-2.5 text-start text-white/60 hover:bg-white/10">ออกจากระบบ</button>
                            </form>
                        @else
                            <a href="{{ route('login') }}" class="rounded-xl px-3 py-2.5 text-white/85 hover:bg-white/10">เข้าสู่ระบบ</a>
                        @endauth
                    </div>
                </div>
            </header>

            <main class="flex-1">{{ $slot }}</main>

            <x-site.footer />
        </div>
        @livewireScripts
        @stack('scripts')
    </body>
</html>
