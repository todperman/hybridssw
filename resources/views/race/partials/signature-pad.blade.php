{{--
    ช่องเซ็นชื่อ ผูกกับ property ของ Livewire ($model) เก็บเป็น PNG data URL
    $typeFrom: property ที่เก็บชื่อที่พิมพ์ไว้ กด "ใช้ชื่อที่พิมพ์" แล้ววาดชื่อนั้นเป็นลายเซ็นให้ (คนที่วาดบนจอไม่สะดวก)
--}}
<div>
    <div x-data="signaturePad(@js($model))" wire:ignore>
        <div class="relative overflow-hidden rounded-2xl border-2 bg-white transition-colors" :class="empty ? 'border-dashed border-line' : 'border-solid border-brand-deep/35'">
            <canvas width="900" height="260" role="img" aria-label="{{ $label }}"
                    class="block aspect-[90/26] w-full cursor-crosshair touch-none"
                    @pointerdown="start($event)" @pointermove="move($event)" @pointerup="end()" @pointercancel="end()"></canvas>
            <span class="pointer-events-none absolute inset-x-6 bottom-[24%] border-b border-line" aria-hidden="true"></span>
            <span class="pointer-events-none absolute bottom-[24%] left-6 mb-1 text-[15px] leading-none text-muted/70" aria-hidden="true">✕</span>
            <span x-show="empty" class="pointer-events-none absolute inset-x-0 top-[34%] text-center text-[14px] text-muted/80">เซ็นชื่อในกรอบนี้ ใช้นิ้วหรือเมาส์</span>
        </div>
        <div class="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-1 text-[13px]">
            <span class="font-medium text-ink">{{ $label }}</span>
            <span class="flex items-center gap-4">
                @if (! empty($typeFrom))
                    <button type="button" @click="typeName($wire.get(@js($typeFrom)))" class="font-medium text-brand-deep hover:underline">ใช้ชื่อที่พิมพ์เป็นลายเซ็น</button>
                @endif
                <button type="button" x-show="! empty" x-cloak @click="clear()" class="inline-flex items-center gap-1 font-medium text-muted hover:text-ink">@svg('lucide-eraser', 'h-3.5 w-3.5') ล้างแล้วเซ็นใหม่</button>
            </span>
        </div>
    </div>
    @error($model) <p class="field-error">{{ $message }}</p> @enderror
</div>
