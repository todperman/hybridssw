{{-- รูปโปรไฟล์ผู้แข่ง (ไม่บังคับ) ใช้แสดงบนจอในสนามวันแข่ง
     $model = ชื่อ property ของ Livewire เช่น photos.0 หรือ photo · $upload = ไฟล์ที่เพิ่งเลือก · $current = URL รูปเดิม · $remove = action ปุ่มเอาออก --}}
@php($id = 'photo_'.str_replace('.', '_', $model))
@php($preview = $upload && method_exists($upload, 'isPreviewable') && $upload->isPreviewable() ? $upload->temporaryUrl() : ($current ?? null))
<div class="flex items-start gap-4 rounded-2xl border border-dashed border-line bg-white/60 p-4">
    <label for="{{ $id }}" class="relative grid h-20 w-20 shrink-0 cursor-pointer place-items-center overflow-hidden rounded-full bg-mist text-muted ring-4 ring-white">
        @if ($preview)
            <img src="{{ $preview }}" alt="รูปโปรไฟล์" class="h-full w-full object-cover">
        @else
            @svg('lucide-user-round', 'h-9 w-9', ['stroke-width' => '1.6'])
        @endif
        <span wire:loading.flex wire:target="{{ $model }}" class="absolute inset-0 items-center justify-center bg-white/80">@svg('lucide-loader-circle', 'h-6 w-6 animate-spin text-brand-deep')</span>
    </label>
    <div class="min-w-0 flex-1">
        <p class="text-[14.5px] font-semibold text-ink">รูปโปรไฟล์<span class="text-brand-deep">*</span> <span class="font-normal text-muted">(ไม่บังคับ)</span></p>
        <div class="mt-2 flex flex-wrap items-center gap-2">
            <label for="{{ $id }}" class="inline-flex min-h-[38px] cursor-pointer items-center gap-1.5 rounded-full bg-[#041c28] px-4 text-[13.5px] font-semibold text-white transition hover:bg-brand-dark">
                @svg('lucide-camera', 'h-4 w-4') {{ $preview ? 'เปลี่ยนรูป' : 'เลือกรูป' }}
            </label>
            @if ($preview && ($remove ?? null))
                <button type="button" wire:click="{{ $remove }}" class="inline-flex min-h-[38px] items-center rounded-full px-3 text-[13.5px] font-medium text-muted hover:bg-mist hover:text-ink">เอาออก</button>
            @endif
        </div>
        <input id="{{ $id }}" type="file" wire:model="{{ $model }}" accept="image/jpeg,image/png,image/webp" class="sr-only">
        @error($model) <p class="field-error">{{ $message }}</p> @enderror
        <p class="mt-2.5 text-[12.5px] leading-relaxed text-muted">* {{ \App\Support\RaceAthletePhoto::NOTE }} · JPG, PNG หรือ WebP ไม่เกิน 8 MB</p>
    </div>
</div>
