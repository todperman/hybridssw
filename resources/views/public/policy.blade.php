<x-layouts.public-page :title="$title" :description="$title.' ของ '.$contact['business_name']">
    <div class="mx-auto max-w-3xl px-4 py-12 sm:px-6">
        <nav class="flex flex-wrap gap-2 text-[13px]" aria-label="นโยบาย">
            @foreach (\App\Support\SiteInfo::POLICIES as $k => $label)
                <a href="{{ route('public.policy', $k) }}" class="rounded-full px-3.5 py-1.5 font-medium transition {{ $k === $key ? 'bg-brand-dark text-white' : 'bg-white/70 text-muted ring-1 ring-line hover:text-ink' }}">{{ $label }}</a>
            @endforeach
        </nav>
        <h1 class="mt-6 font-display text-3xl font-extrabold text-ink heading-th">{{ $title }}</h1>
        <article class="policy-prose card mt-6 px-6 py-7 sm:px-9">{!! $html !!}</article>
    </div>
</x-layouts.public-page>
