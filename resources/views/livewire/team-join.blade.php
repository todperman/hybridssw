<div x-data="{ showPassword: false }">
@auth
    @php($blocker = $this->existingBlocker(app(\App\Services\TeamService::class)))
    <div class="fade-up">
        <h2 class="font-display text-3xl font-extrabold heading-th text-ink">เข้าร่วมทีม</h2>
        <p class="mt-2 text-[15px] text-muted">คุณล็อกอินเป็น <strong class="text-ink">{{ auth()->user()->displayName() }}</strong> อยู่แล้ว ไม่ต้องสมัครใหม่</p>
    </div>

    <div class="mt-8 space-y-4">
        <div class="flex items-center gap-4 rounded-2xl border border-line bg-white/70 p-4">
            <x-avatar :user="$trainer->user" size="h-14 w-14" text="text-base" />
            <div class="min-w-0">
                <p class="text-[12px] text-muted">เทรนเนอร์</p>
                <p class="truncate font-display text-[18px] font-bold text-ink">{{ $trainer->user->displayName() }}</p>
                <p class="text-[12.5px] text-muted">{{ $trainer->branch->name }}</p>
            </div>
        </div>

        @if ($blocker)
            <div class="rounded-2xl border border-amber-300/60 bg-amber-50 px-4 py-3 text-[14px] text-amber-900">{{ $blocker }}</div>
            <a href="{{ auth()->user()->member ? route('member.reservations') : route('dashboard') }}" wire:navigate class="btn-ghost w-full">ไปหน้าหลักของฉัน</a>
        @else
            <p class="text-[14px] leading-relaxed text-muted">กดยืนยันแล้ว {{ $trainer->user->displayName() }} จะเห็นคุณในทีมและจองยิมให้คุณได้ คุณยังจองเองได้เหมือนเดิม</p>
            @error('accept') <p class="field-error">{{ $message }}</p> @enderror
            <button type="button" wire:click="joinExisting" wire:loading.attr="disabled"
                    class="btn-grad w-full py-3.5 text-[15px] font-semibold">
                <span wire:loading.remove wire:target="joinExisting">เข้าร่วมทีมของ {{ $trainer->user->displayName() }}</span>
                <span wire:loading wire:target="joinExisting">กำลังเข้าทีม…</span>
            </button>
        @endif
    </div>
@else
    <div class="fade-up">
        <h2 class="font-display text-3xl font-extrabold heading-th text-ink">สมัครเข้าทีม</h2>
        <p class="mt-2 text-[15px] text-muted">
            กรอกข้อมูลครั้งเดียว จากนั้น {{ $trainer->user->name }} จะจองยิมให้คุณได้เลย
        </p>
        <p class="mt-1 text-[13px] text-muted">มีบัญชีอยู่แล้ว? <a href="{{ route('login') }}" class="font-semibold text-brand-deep">เข้าสู่ระบบ</a> แล้วระบบจะพากลับมาหน้านี้ให้กดเข้าทีมด้วยบัญชีเดิม</p>
    </div>

    <form wire:submit="join" class="mt-8 space-y-4">

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="field fade-up d-1">
                <input wire:model.blur="first_name" id="first_name" type="text" placeholder=" " required autofocus autocomplete="given-name"
                       class="peer field-input @error('first_name') border-red-400 @enderror">
                <label for="first_name" class="field-label">ชื่อ</label>
                @error('first_name') <p class="field-error">{{ $message }}</p> @enderror
            </div>

            <div class="field fade-up d-1">
                <input wire:model.blur="last_name" id="last_name" type="text" placeholder=" " required autocomplete="family-name"
                       class="peer field-input @error('last_name') border-red-400 @enderror">
                <label for="last_name" class="field-label">นามสกุล</label>
                @error('last_name') <p class="field-error">{{ $message }}</p> @enderror
            </div>

            <div class="field fade-up d-2">
                <input wire:model.blur="nickname" id="nickname" type="text" placeholder=" " autocomplete="nickname"
                       class="peer field-input @error('nickname') border-red-400 @enderror">
                <label for="nickname" class="field-label">ชื่อเล่น (ไม่บังคับ)</label>
                @error('nickname') <p class="field-error">{{ $message }}</p> @enderror
            </div>

            {{-- เพศเป็นตัวเลือก ไม่บังคับ ใช้จัดกลุ่มและให้เทรนเนอร์รู้จักลูกเทรน --}}
            <div class="field fade-up d-2">
                <select wire:model="gender" id="gender" class="peer field-input appearance-none @error('gender') border-red-400 @enderror">
                    <option value="">ไม่ระบุ</option>
                    @foreach (\App\Enums\Gender::options() as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
                <label for="gender" class="field-label !top-3.5 !text-[11px] !font-medium">เพศ (ไม่บังคับ)</label>
                <span class="pointer-events-none absolute right-4 top-1/2 -translate-y-1/2 text-muted">@svg('lucide-chevron-down', 'h-4 w-4', ['stroke-width' => '2'])</span>
                @error('gender') <p class="field-error">{{ $message }}</p> @enderror
            </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="field fade-up d-2">
                <input wire:model.blur="phone" id="phone" type="tel" placeholder=" " required autocomplete="tel"
                       class="peer field-input @error('phone') border-red-400 @enderror">
                <label for="phone" class="field-label">เบอร์โทร</label>
                @error('phone') <p class="field-error">{{ $message }}</p> @enderror
            </div>

            <div class="field fade-up d-2">
                <input wire:model.blur="email" id="email" type="email" placeholder=" " required autocomplete="username"
                       class="peer field-input @error('email') border-red-400 @enderror">
                <label for="email" class="field-label">อีเมล</label>
                @error('email') <p class="field-error">{{ $message }}</p> @enderror
            </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="field fade-up d-2">
                <input wire:model="password" id="password" placeholder=" " required autocomplete="new-password"
                       x-bind:type="showPassword ? 'text' : 'password'"
                       class="peer field-input pr-12 @error('password') border-red-400 @enderror">
                <label for="password" class="field-label">รหัสผ่าน</label>

                <button type="button" @click="showPassword = ! showPassword" class="field-toggle"
                        x-bind:aria-label="showPassword ? 'ซ่อนรหัสผ่าน' : 'แสดงรหัสผ่าน'">
                    @svg('lucide-eye', '', ['x-show' => '! showPassword', 'style' => 'width:18px;height:18px', 'stroke-width' => '1.8'])
                    @svg('lucide-eye-off', '', ['x-show' => 'showPassword', 'style' => 'width:18px;height:18px', 'stroke-width' => '1.8'])
                </button>
                @error('password') <p class="field-error">{{ $message }}</p> @enderror
            </div>

            <div class="field fade-up d-2">
                <input wire:model="password_confirmation" id="password_confirmation" placeholder=" " required autocomplete="new-password"
                       x-bind:type="showPassword ? 'text' : 'password'"
                       class="peer field-input">
                <label for="password_confirmation" class="field-label">ยืนยันรหัสผ่าน</label>
            </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="field fade-up d-3">
                <input wire:model.blur="emergency_contact_name" id="emergency_contact_name" type="text" placeholder=" " required
                       class="peer field-input @error('emergency_contact_name') border-red-400 @enderror">
                <label for="emergency_contact_name" class="field-label">ผู้ติดต่อฉุกเฉิน</label>
                @error('emergency_contact_name') <p class="field-error">{{ $message }}</p> @enderror
            </div>

            <div class="field fade-up d-3">
                <input wire:model.blur="emergency_contact_phone" id="emergency_contact_phone" type="tel" placeholder=" " required
                       class="peer field-input @error('emergency_contact_phone') border-red-400 @enderror">
                <label for="emergency_contact_phone" class="field-label">เบอร์ผู้ติดต่อฉุกเฉิน</label>
                @error('emergency_contact_phone') <p class="field-error">{{ $message }}</p> @enderror
            </div>
        </div>

        <label class="fade-up d-5 flex cursor-pointer items-start gap-3 text-[13.5px] leading-relaxed text-muted">
            <input type="checkbox" wire:model="accept" class="mt-0.5 h-5 w-5 shrink-0 rounded border-line text-brand-deep focus:ring-brand-deep/30">
            <span>ข้าพเจ้ายืนยันว่าข้อมูลข้างต้นเป็นความจริง รับทราบความเสี่ยงจากการออกกำลังกาย และยอมรับ<a href="{{ route('public.policy', 'terms') }}" target="_blank" class="font-medium text-brand-deep underline">ข้อกำหนดการใช้บริการ</a>และ<a href="{{ route('public.policy', 'privacy') }}" target="_blank" class="font-medium text-brand-deep underline">นโยบายความเป็นส่วนตัว</a></span>
        </label>
        @error('accept') <p class="field-error">{{ $message }}</p> @enderror

        <button type="submit" wire:loading.attr="disabled"
                class="fade-up d-6 group relative mt-2 flex w-full items-center justify-center gap-2 overflow-hidden
                       rounded-2xl bg-brand-dark px-6 py-3.5 text-[15px] font-semibold text-white shadow-soft
                       transition duration-300 ease-out-soft hover:bg-brand-deep hover:shadow-lift
                       focus:outline-none focus:ring-4 focus:ring-brand-deep/25 disabled:opacity-60">
            <span class="pointer-events-none absolute inset-0 -translate-x-full bg-gradient-to-r from-transparent via-white/15 to-transparent transition-transform duration-700 group-hover:translate-x-full"></span>

            <span wire:loading.remove wire:target="join" class="relative">เข้าร่วมทีม</span>

            <span wire:loading wire:target="join" class="relative flex items-center gap-2">
                <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"/>
                    <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v3a5 5 0 00-5 5H4z"/>
                </svg>
                กำลังสมัคร…
            </span>
        </button>
    </form>
@endauth
</div>
