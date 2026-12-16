<div x-data="{ showPassword: false }">
    {{-- มาจากหน้ารับสมัครช่างภาพ/ร้านค้า: เรียกบัญชีตามที่จะสมัคร และพากลับไปกรอกใบสมัครนั้น --}}
    @php($applying = $this->applyingAs())
    <div class="fade-up">
        <h2 class="font-display text-3xl font-extrabold heading-th text-ink">{{ $applying ? 'สร้างบัญชีเพื่อสมัคร'.$applying->label() : 'สร้างบัญชีนักกีฬา' }}</h2>
        <p class="mt-2 text-[15px] text-muted">{{ match (true) {
            (bool) $inviteNote => 'ใช้เวลาไม่ถึงนาที เติมข้อมูลที่ผู้สมัครกรอกไว้ให้แล้ว ตรวจให้ถูกแล้วตั้งรหัสผ่าน',
            (bool) $applying => 'ใช้เวลาไม่ถึงนาที แล้วกลับไปกรอกใบสมัคร'.$applying->label().'ต่อได้ทันที',
            default => 'ใช้เวลาไม่ถึงนาที แล้วไปเลือกประเภทการแข่งต่อได้ทันที',
        } }}</p>
    </div>

    @if ($inviteNote)
        <p class="fade-up d-1 mt-5 flex items-start gap-2.5 rounded-2xl bg-mist px-4 py-3 text-[14px] leading-relaxed text-ink">
            @svg('lucide-mail-open', 'mt-0.5 h-4 w-4 shrink-0 text-brand-deep') <span>{{ $inviteNote }}</span>
        </p>
    @endif

    <form wire:submit="register" class="mt-8 space-y-4">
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
            <div class="field fade-up d-2">
                <input wire:model.blur="phone" id="phone" type="tel" inputmode="numeric" placeholder=" " required autocomplete="tel"
                       class="peer field-input @error('phone') border-red-400 @enderror">
                <label for="phone" class="field-label">เบอร์มือถือ</label>
                @error('phone') <p class="field-error">{{ $message }}</p> @enderror
            </div>
        </div>

        <div class="field fade-up d-2">
            <input wire:model.blur="email" id="email" type="email" placeholder=" " required autocomplete="username"
                   class="peer field-input @error('email') border-red-400 @enderror">
            <label for="email" class="field-label">อีเมล (ใช้เข้าสู่ระบบและรับใบยืนยัน)</label>
            @error('email')
                <p class="field-error">{{ $message }} @if (str_contains($message, 'มีบัญชี'))<a href="{{ route('login') }}" class="font-semibold underline">เข้าสู่ระบบ</a>@endif</p>
            @enderror
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="field fade-up d-3">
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
            <div class="field fade-up d-3">
                <input wire:model="password_confirmation" id="password_confirmation" placeholder=" " required autocomplete="new-password"
                       x-bind:type="showPassword ? 'text' : 'password'" class="peer field-input">
                <label for="password_confirmation" class="field-label">ยืนยันรหัสผ่าน</label>
            </div>
        </div>

        <label class="fade-up d-4 flex cursor-pointer items-start gap-3 text-[13.5px] leading-relaxed text-muted">
            <input type="checkbox" wire:model="accept" class="mt-0.5 h-5 w-5 shrink-0 rounded border-line text-brand-deep focus:ring-brand-deep/30">
            <span>ยอมรับ<a href="{{ route('public.policy', 'terms') }}" target="_blank" class="font-medium text-brand-deep underline">ข้อกำหนดการใช้บริการ</a>และ<a href="{{ route('public.policy', 'privacy') }}" target="_blank" class="font-medium text-brand-deep underline">นโยบายความเป็นส่วนตัว</a></span>
        </label>
        @error('accept') <p class="field-error">{{ $message }}</p> @enderror

        <button type="submit" wire:loading.attr="disabled"
                class="fade-up d-5 mt-2 flex w-full items-center justify-center gap-2 rounded-2xl bg-[#041c28] px-6 py-3.5 text-[15px] font-semibold text-white shadow-soft transition hover:bg-brand-dark focus:outline-none focus:ring-4 focus:ring-brand-deep/25 disabled:opacity-60">
            <span wire:loading.remove wire:target="register">{{ $applying ? 'สร้างบัญชีและไปกรอกใบสมัคร'.$applying->label() : 'สร้างบัญชีและไปสมัครแข่ง' }}</span>
            <span wire:loading wire:target="register">กำลังสร้างบัญชี…</span>
        </button>
    </form>
</div>
