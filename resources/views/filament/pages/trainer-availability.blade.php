<x-filament-panels::page>
    @php($grid = $this->grid)
    @php($selected = \Carbon\CarbonImmutable::parse($date))
    @php($branches = $this->branches())
    @php($labels = ['free' => 'ว่าง', 'booked' => 'มีงาน', 'pending' => 'รอชำระ', 'leave' => 'ลา', 'off' => 'ไม่ได้เปิดเวลา', 'blocked' => 'รับงานไม่ได้', 'past' => 'ผ่านไปแล้ว'])

    {{-- แถบเลือกวัน + ตัวกรอง --}}
    <div class="rc-toolbar">
        <div class="te-month">
            <button type="button" wire:click="shiftDay(-1)" class="rc-nav" aria-label="วันก่อนหน้า">‹</button>
            <strong>{{ $selected->locale('th')->isoFormat('ddd D MMMM YYYY') }}</strong>
            <button type="button" wire:click="shiftDay(1)" class="rc-nav" aria-label="วันถัดไป">›</button>
        </div>

        <x-filament::input.wrapper class="rc-filter" style="min-width: 11rem">
            <x-filament::input type="date" wire:model.live="date" />
        </x-filament::input.wrapper>

        @if ($branches->count() > 1)
            <x-filament::input.wrapper class="rc-filter">
                <x-filament::input.select wire:model.live="branchId">
                    @foreach ($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        @endif

        <div class="rc-legend">
            <span><i class="ta-sw is-free"></i>ว่าง</span>
            <span><i class="ta-sw is-booked"></i>มีงาน</span>
            <span><i class="ta-sw is-pending"></i>รอชำระ</span>
            <span><i class="ta-sw is-leave"></i>ลา</span>
            <span><i class="ta-sw is-blocked"></i>รับงานไม่ได้</span>
            <span><i class="ta-sw is-off"></i>ไม่ได้เปิดเวลา</span>
        </div>
    </div>

    <div class="ta-strip" role="tablist" aria-label="เลือกวัน">
        @foreach ($this->strip as $ymd => $s)
            @php($d = \Carbon\CarbonImmutable::parse($ymd))
            <button type="button" wire:click="selectDay('{{ $ymd }}')" wire:key="strip-{{ $ymd }}" role="tab" aria-selected="{{ $ymd === $date ? 'true' : 'false' }}"
                    class="ta-day {{ $ymd === $date ? 'is-selected' : '' }} {{ $d->isToday() ? 'is-today' : '' }} {{ $s['closed'] ? 'is-closed' : '' }}">
                <span class="ta-day__dow">{{ $d->locale('th')->isoFormat('dd') }}</span>
                <span class="ta-day__num">{{ $d->day }}</span>
                <span class="ta-day__free {{ $s['free'] === 0 && ! $s['closed'] ? 'is-zero' : '' }}">{{ $s['closed'] ? 'ปิด' : $s['free'].' ชม.' }}</span>
            </button>
        @endforeach
    </div>

    {{-- สรุป --}}
    <div class="te-stats">
        <div class="te-stat"><p class="te-stat__label">Trainer ทั้งหมด</p><p class="te-stat__value">{{ $grid['totals']['trainers'] }} คน</p><p class="te-stat__meta">อนุมัติแล้วในสาขานี้</p></div>
        <div class="te-stat"><p class="te-stat__label">ชั่วโมงว่างรวม</p><p class="te-stat__value">{{ $grid['totals']['free'] }} ชม.</p><p class="te-stat__meta">ลูกค้าเลือก Trainer ได้</p></div>
        <div class="te-stat"><p class="te-stat__label">ชั่วโมงที่มีงาน</p><p class="te-stat__value">{{ $grid['totals']['booked'] }} ชม.</p><p class="te-stat__meta">ยืนยันแล้วและรอชำระ</p></div>
    </div>

    @if ($grid['slots'] === [])
        <div class="rc-card"><p class="rc-empty">ยิมปิดวันนี้ (ไม่มีช่วงเวลาเปิดตามตาราง)</p></div>
    @elseif ($grid['rows'] === [])
        <div class="rc-card"><p class="rc-empty">ยังไม่มี Trainer ที่อนุมัติแล้วในสาขานี้</p></div>
    @else
        <div class="rc-card ta-wrap">
            <table class="ta-grid">
                <thead>
                    <tr>
                        <th class="ta-name">Trainer</th>
                        @foreach ($grid['slots'] as $slot)<th>{{ $slot->format('H:i') }}</th>@endforeach
                        <th class="ta-sum">ว่าง</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($grid['rows'] as $row)
                        @php($t = $row['trainer'])
                        <tr wire:key="ta-{{ $t->id }}">
                            <th class="ta-name">
                                <a href="{{ $this->trainerUrl($t) }}" class="ta-link">{{ $t->user?->name }}</a>
                                <span class="ta-meta">{{ $t->type?->label() }}</span>
                                @if ($row['reason'])<span class="ta-flag is-warn">{{ $row['reason'] }}</span>@endif
                                @if ($row['noSchedule'])<span class="ta-flag is-warn">ยังไม่ตั้งเวลาว่าง</span>@endif
                            </th>
                            @foreach ($grid['slots'] as $slot)
                                @php($cell = $row['cells'][$slot->format('H:i')])
                                @php($r = $cell['reservation'])
                                <td class="ta-cell is-{{ $cell['status'] }}" title="{{ $t->user?->name }} · {{ $slot->format('H:i') }} · {{ $labels[$cell['status']] }}{{ $r ? ' · '.$r->reference.' · '.$r->payer?->user?->name.' · '.$r->peopleLabel() : '' }}">
                                    @if ($r)
                                        <a href="{{ $this->reservationUrl($r) }}" class="ta-res">{{ $cell['first'] ? ($r->payer?->user?->nickname ?: $r->payer?->user?->first_name ?: $r->reference) : '·' }}</a>
                                    @endif
                                </td>
                            @endforeach
                            <td class="ta-sum"><strong>{{ $row['free'] }}</strong></td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <th class="ta-name">Trainer ว่าง</th>
                        @foreach ($grid['slots'] as $slot)
                            @php($n = $grid['freeBySlot'][$slot->format('H:i')] ?? 0)
                            <td class="ta-count {{ $n === 0 ? 'is-zero' : '' }}">{{ $n }}</td>
                        @endforeach
                        <td class="ta-sum"><strong>{{ $grid['totals']['free'] }}</strong></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <p class="ta-note">ช่อง "Trainer ว่าง" = 0 คือชั่วโมงที่ลูกค้าจองแบบมี Trainer ไม่ได้ · กดชื่อเพื่อแก้ข้อมูลเทรนเนอร์ · กดช่องที่มีงานเพื่อเปิดการจอง · เวลาว่างและวันลาเทรนเนอร์ตั้งเองที่เมนู "เวลาว่าง" บนหน้าเว็บ</p>
    @endif
</x-filament-panels::page>
