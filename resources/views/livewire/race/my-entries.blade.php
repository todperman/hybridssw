<div>
    <section class="race-night text-white">
        <div class="mx-auto max-w-3xl px-4 pb-8 pt-10 sm:px-6">
            <p class="race-kicker text-brand-light">สวัสดี {{ auth()->user()->displayName() }}</p>
            <h1 class="mt-2 font-display text-[30px] font-extrabold heading-th">งานแข่งของฉัน</h1>
        </div>
    </section>

    <div class="mx-auto max-w-3xl space-y-4 px-4 py-8 sm:px-6">
        @if (session('race_info'))
            <div class="flex items-start gap-2.5 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-[14.5px] text-emerald-800" role="status">@svg('lucide-circle-check-big', 'mt-0.5 h-5 w-5 shrink-0') <span>{{ session('race_info') }}</span></div>
        @endif

        @if ($current)
            <a href="{{ route('race.register', $current->slug) }}" class="race-night group flex items-center justify-between gap-4 rounded-[24px] p-5 text-white transition hover:brightness-110">
                <span>
                    <span class="race-kicker text-accent">เปิดรับสมัคร</span>
                    <span class="mt-1 block font-display text-[19px] font-extrabold">{{ $current->title() }}</span>
                    @if ($current->event_starts_at)<span class="block text-[13.5px] text-white/70">{{ \App\Support\ThaiDate::long($current->event_starts_at) }}</span>@endif
                </span>
                <span class="race-cta !min-h-[44px] !px-5 !text-[14px]">{{ $racingBoth ? 'สมัครให้คนอื่น' : ($racing ? 'สมัครเพิ่ม' : 'สมัคร') }}</span>
            </a>
        @endif

        @forelse ($entries as $e)
            <a href="{{ $e->url() }}" wire:key="e-{{ $e->id }}" class="card flex items-center justify-between gap-4 p-5 transition hover:shadow-lift">
                <div class="min-w-0">
                    <p class="font-display text-[17px] font-bold text-ink">{{ $e->race->title() }}</p>
                    <p class="mt-0.5 text-[15px] font-semibold text-ink">{{ $e->athleteNames() }}</p>
                    <p class="text-[13.5px] text-muted">{{ $e->category->name }}{{ $e->age_group ? ' · '.$e->ageGroupText() : '' }}{{ $e->team_name ? ' · ทีม '.$e->team_name : '' }} · <span class="whitespace-nowrap font-mono">{{ $e->reference }}</span>{{ $e->isOwnedBy(auth()->user()) && ! $e->athletes->contains('user_id', auth()->id()) ? ' · คุณเป็นผู้สมัคร' : '' }}</p>
                    @if ($e->race->event_starts_at)<p class="text-[13px] text-muted">{{ \App\Support\ThaiDate::long($e->race->event_starts_at) }}</p>@endif
                </div>
                <span @class([
                    'chip shrink-0',
                    'bg-emerald-50 text-emerald-700' => $e->isConfirmed(),
                    'bg-accent-light text-accent-ink' => $e->isPending(),
                    'bg-mist text-muted' => ! $e->isConfirmed() && ! $e->isPending(),
                ])>{{ $e->isPending() && $e->hold_expires_at?->isFuture() && $e->awaitingConsent() ? 'รอเซ็นแบบยินยอม' : $e->status->label() }}</span>
            </a>
        @empty
            <div class="card p-8 text-center">
                <p class="font-display text-[18px] font-bold text-ink">ยังไม่มีใบสมัคร</p>
                <p class="mt-1 text-[14.5px] text-muted">สมัครงานแข่งแล้วใบสมัครและ E-ticket จะอยู่ที่นี่</p>
                <a href="{{ route('race.index') }}" class="race-cta mt-5">ดูงานแข่ง</a>
            </div>
        @endforelse
    </div>
</div>
