{{-- ฟอร์มข้อมูลผู้แข่งหนึ่งคน ใช้ทั้งหน้าสมัคร หน้าผู้แข่งยืนยันเอง และหน้าแก้ไขข้อมูล
     $prefix = ชื่อ property ของ Livewire เช่น athletes.0 หรือ form · $sizes = ไซซ์เสื้อที่เลือกได้
     $own = ข้อมูลของเจ้าของบัญชีเอง · $minor = ผู้แข่งประเภทเด็ก (อีเมล/เบอร์ไม่บังคับ ติดต่อผ่านผู้ปกครอง)
     $lockName = เปลี่ยนชื่อครบจำนวนครั้งแล้ว ช่องชื่อแก้ไม่ได้ --}}
@php($id = str_replace('.', '_', $prefix))
@php($years = range(now()->year + 543 - 5, now()->year + 543 - 80))
@php($minor = $minor ?? false)
@php($lockName = $lockName ?? false)
<div class="grid gap-4 sm:grid-cols-2">
    <div class="field">
        <input wire:model.blur="{{ $prefix }}.first_name" id="{{ $id }}_first" type="text" placeholder=" " autocomplete="{{ ($own ?? false) ? 'given-name' : 'off' }}" @readonly($lockName)
               class="peer field-input @error($prefix.'.first_name') border-red-400 @enderror {{ $lockName ? 'cursor-not-allowed bg-mist/70 text-muted' : '' }}">
        <label for="{{ $id }}_first" class="field-label">ชื่อจริง</label>
        @error($prefix.'.first_name') <p class="field-error">{{ $message }}</p> @enderror
    </div>
    <div class="field">
        <input wire:model.blur="{{ $prefix }}.last_name" id="{{ $id }}_last" type="text" placeholder=" " autocomplete="{{ ($own ?? false) ? 'family-name' : 'off' }}" @readonly($lockName)
               class="peer field-input @error($prefix.'.last_name') border-red-400 @enderror {{ $lockName ? 'cursor-not-allowed bg-mist/70 text-muted' : '' }}">
        <label for="{{ $id }}_last" class="field-label">นามสกุล</label>
        @error($prefix.'.last_name') <p class="field-error">{{ $message }}</p> @enderror
    </div>
    <div class="field">
        <input wire:model.blur="{{ $prefix }}.nickname" id="{{ $id }}_nick" type="text" placeholder=" " autocomplete="off"
               class="peer field-input">
        <label for="{{ $id }}_nick" class="field-label">ชื่อเล่น (ไม่บังคับ · ใช้เรียกในสนาม)</label>
    </div>

    <div>
        <p class="mb-1.5 text-[12.5px] font-medium text-muted">เพศ (ใช้จัดประเภทและน้ำหนัก)</p>
        <div class="grid grid-cols-2 gap-2">
            @foreach (['male' => 'ชาย', 'female' => 'หญิง'] as $value => $label)
                <label class="flex min-h-[52px] cursor-pointer items-center justify-center gap-2 rounded-2xl border-2 text-[15px] font-medium transition has-[:checked]:border-brand-deep has-[:checked]:bg-brand-light/10 has-[:checked]:text-brand-dark border-line bg-white/70 text-ink hover:border-brand/50">
                    <input type="radio" wire:model.live="{{ $prefix }}.gender" value="{{ $value }}" class="sr-only">
                    {{ $label }}
                </label>
            @endforeach
        </div>
        @error($prefix.'.gender') <p class="field-error">{{ $message }}</p> @enderror
    </div>

    <div class="sm:col-span-2">
        <p class="mb-1.5 text-[12.5px] font-medium text-muted">วันเกิด (ปี พ.ศ.)</p>
        <div class="grid grid-cols-[1fr_1.6fr_1.3fr] gap-2">
            <select wire:model="{{ $prefix }}.bd_day" aria-label="วันที่" class="min-h-[52px] rounded-2xl border-line bg-white/70 text-[15px] @error($prefix.'.bd_day') border-red-400 @enderror">
                <option value="">วัน</option>
                @foreach (range(1, 31) as $d)<option value="{{ $d }}">{{ $d }}</option>@endforeach
            </select>
            <select wire:model="{{ $prefix }}.bd_month" aria-label="เดือน" class="min-h-[52px] rounded-2xl border-line bg-white/70 text-[15px] @error($prefix.'.bd_month') border-red-400 @enderror">
                <option value="">เดือน</option>
                @foreach (\App\Support\ThaiDate::MONTHS as $m => $name)<option value="{{ $m + 1 }}">{{ $name }}</option>@endforeach
            </select>
            <select wire:model="{{ $prefix }}.bd_year" aria-label="ปี พ.ศ." class="min-h-[52px] rounded-2xl border-line bg-white/70 text-[15px] @error($prefix.'.bd_year') border-red-400 @enderror">
                <option value="">ปี พ.ศ.</option>
                @foreach ($years as $y)<option value="{{ $y }}">{{ $y }}</option>@endforeach
            </select>
        </div>
        @if ($errors->has($prefix.'.bd_day') || $errors->has($prefix.'.bd_month') || $errors->has($prefix.'.bd_year'))
            <p class="field-error">{{ $errors->first($prefix.'.bd_year') ?: 'กรุณาเลือกวันเกิดให้ครบ' }}</p>
        @endif
    </div>

    <div class="field">
        <input wire:model.blur="{{ $prefix }}.email" id="{{ $id }}_email" type="email" placeholder=" " autocomplete="{{ ($own ?? false) ? 'email' : 'off' }}"
               class="peer field-input @error($prefix.'.email') border-red-400 @enderror">
        <label for="{{ $id }}_email" class="field-label">{{ $minor ? 'อีเมลของผู้แข่ง (ไม่บังคับ)' : (($own ?? false) ? 'อีเมล' : 'อีเมลของผู้แข่ง (ส่งลิงก์ยืนยันไปที่นี่)') }}</label>
        @error($prefix.'.email') <p class="field-error">{{ $message }}</p> @enderror
    </div>
    <div class="field">
        <input wire:model.blur="{{ $prefix }}.phone" id="{{ $id }}_phone" type="tel" inputmode="numeric" placeholder=" " autocomplete="{{ ($own ?? false) ? 'tel' : 'off' }}"
               class="peer field-input @error($prefix.'.phone') border-red-400 @enderror">
        <label for="{{ $id }}_phone" class="field-label">{{ $minor ? 'เบอร์มือถือของผู้แข่ง (ไม่บังคับ)' : 'เบอร์มือถือ' }}</label>
        @error($prefix.'.phone') <p class="field-error">{{ $message }}</p> @enderror
    </div>

    {{-- เวลาวิ่ง 5 กม. ปกติ (race pace) เป็นนาที แสดงเพซต่อกิโลให้เห็นว่ากรอกถูกหน่วย --}}
    <div class="sm:col-span-2" x-data="{ m: @js((string) data_get($this, $prefix.'.run_5k_minutes')) }">
        <div class="field sm:max-w-sm">
            <input wire:model.blur="{{ $prefix }}.run_5k_minutes" x-on:input="m = $event.target.value" id="{{ $id }}_run5k" type="number" inputmode="numeric"
                   min="{{ \App\Support\RaceAthleteForm::RUN_5K_MIN }}" max="{{ \App\Support\RaceAthleteForm::RUN_5K_MAX }}" step="1" placeholder=" " autocomplete="off"
                   class="peer field-input pe-16 @error($prefix.'.run_5k_minutes') border-red-400 @enderror">
            <label for="{{ $id }}_run5k" class="field-label">{{ $minor ? 'ปกติวิ่ง 5 กม. ใช้เวลากี่นาที (ไม่บังคับ)' : 'ปกติวิ่ง 5 กม. ใช้เวลากี่นาที' }}</label>
            <span class="pointer-events-none absolute right-4 top-1/2 -translate-y-1/2 text-[14px] text-muted">นาที</span>
        </div>
        <p class="mt-1.5 text-[12.5px] text-muted">
            เวลาเต็มที่ (race pace) กะประมาณได้
            <template x-if="m >= {{ \App\Support\RaceAthleteForm::RUN_5K_MIN }} && m <= {{ \App\Support\RaceAthleteForm::RUN_5K_MAX }}">
                <span>· เพซราว <span class="font-semibold text-ink" x-text="(() => { const s = Math.round(m * 12); return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); })()"></span> นาทีต่อกิโล</span>
            </template>
        </p>
        @error($prefix.'.run_5k_minutes') <p class="field-error">{{ $message }}</p> @enderror
    </div>

    @if ($sizes)
    <div class="sm:col-span-2">
        <p class="mb-1.5 text-[12.5px] font-medium text-muted">ไซซ์เสื้อ</p>
        <div class="flex flex-wrap gap-2">
            @foreach ($sizes as $size)
                <label class="grid h-12 min-w-[56px] cursor-pointer place-items-center rounded-2xl border-2 px-3 font-display text-[15px] font-bold transition has-[:checked]:border-brand-deep has-[:checked]:bg-brand-light/10 has-[:checked]:text-brand-dark border-line bg-white/70 text-ink hover:border-brand/50">
                    <input type="radio" wire:model="{{ $prefix }}.shirt_size" value="{{ $size }}" class="sr-only">
                    {{ $size }}
                </label>
            @endforeach
        </div>
        @error($prefix.'.shirt_size') <p class="field-error">{{ $message }}</p> @enderror
    </div>
    @endif

    <div class="field">
        <input wire:model.blur="{{ $prefix }}.emergency_name" id="{{ $id }}_ename" type="text" placeholder=" " autocomplete="off"
               class="peer field-input @error($prefix.'.emergency_name') border-red-400 @enderror">
        <label for="{{ $id }}_ename" class="field-label">{{ $minor ? 'ผู้ปกครองที่อยู่ในงาน (ชื่อ · ความเกี่ยวข้อง)' : 'ผู้ติดต่อฉุกเฉิน (ชื่อ · ความเกี่ยวข้อง)' }}</label>
        @error($prefix.'.emergency_name') <p class="field-error">{{ $message }}</p> @enderror
    </div>
    <div class="field">
        <input wire:model.blur="{{ $prefix }}.emergency_phone" id="{{ $id }}_ephone" type="tel" inputmode="numeric" placeholder=" " autocomplete="off"
               class="peer field-input @error($prefix.'.emergency_phone') border-red-400 @enderror">
        <label for="{{ $id }}_ephone" class="field-label">{{ $minor ? 'เบอร์ผู้ปกครอง' : 'เบอร์ผู้ติดต่อฉุกเฉิน' }}</label>
        @error($prefix.'.emergency_phone') <p class="field-error">{{ $message }}</p> @enderror
    </div>

    <div class="field sm:col-span-2">
        <textarea wire:model.blur="{{ $prefix }}.medical_note" id="{{ $id }}_med" rows="2" placeholder=" "
                  class="peer field-input min-h-[84px] resize-none"></textarea>
        <label for="{{ $id }}_med" class="field-label !top-5">โรคประจำตัว ยาที่ใช้ หรือการแพ้ (ไม่บังคับ · ทีมแพทย์เห็นเท่านั้น)</label>
    </div>
</div>
