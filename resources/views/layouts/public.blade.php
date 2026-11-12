{{-- เลย์เอาต์หน้าสาธารณะ: หัวเรียบ ๆ เมนูข้อมูล ปุ่มเข้าสู่ระบบ/สมัคร และท้ายหน้าที่มีข้อมูลติดต่อครบ --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head', ['title' => ($title ?? '').' · '.config('app.name')])
        @if (! empty($description))<meta name="description" content="{{ $description }}">@endif
    </head>
    <body class="font-sans text-ink antialiased">
        <div class="flex min-h-screen flex-col bg-paper" x-data="{ menu: false }">
            <header class="sticky top-0 z-40 border-b border-line bg-white/85 backdrop-blur-md">
                <div class="mx-auto flex h-16 max-w-6xl items-center justify-between gap-4 px-4 sm:px-6">
                    <a href="{{ route('public.services') }}"><x-application-logo /></a>

                    <nav class="hidden items-center gap-1 md:flex" aria-label="เมนู">
                        @foreach ([['public.services', null, 'บริการและราคา'], ['public.contact', null, 'ติดต่อเรา'], ['public.policy', 'refund', 'การยกเลิกและคืนเงิน']] as [$name, $param, $label])
                            @php($active = request()->routeIs($name) && (! $param || request()->route('key') === $param))
                            <a href="{{ $param ? route($name, $param) : route($name) }}" class="rounded-full px-3.5 py-2 text-sm font-medium transition {{ $active ? 'bg-brand-dark text-white' : 'text-muted hover:bg-mist hover:text-ink' }}">{{ $label }}</a>
                        @endforeach
                    </nav>

                    <div class="flex items-center gap-2">
                        @auth
                            <a href="{{ route('dashboard') }}" class="btn-primary px-4 py-2 text-sm">ไปที่บัญชีของฉัน</a>
                        @else
                            <a href="{{ route('login') }}" class="hidden rounded-full px-4 py-2 text-sm font-medium text-ink hover:bg-mist sm:inline-flex">เข้าสู่ระบบ</a>
                            @if (\App\Support\RegistrationRules::publicRegistrationOpen())
                                <a href="{{ route('register') }}" class="btn-grad px-4 py-2 text-sm font-semibold">สมัครและจอง</a>
                            @endif
                        @endauth
                        <button type="button" class="grid h-10 w-10 place-items-center rounded-full text-ink hover:bg-mist md:hidden" @click="menu = ! menu" aria-label="เมนู">
                            @svg('lucide-menu', 'h-5 w-5')
                        </button>
                    </div>
                </div>
                <div x-show="menu" x-cloak class="border-t border-line bg-white px-4 py-3 md:hidden">
                    <x-site.policy-links class="flex-col !items-start gap-y-2.5 text-[14px] text-ink" />
                    @guest<a href="{{ route('login') }}" class="mt-3 inline-block text-[14px] font-semibold text-brand-deep">เข้าสู่ระบบ</a>@endguest
                </div>
            </header>

            <main class="flex-1">{{ $slot }}</main>

            <x-site.footer />
        </div>
    </body>
</html>
