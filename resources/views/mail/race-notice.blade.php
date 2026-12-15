{{-- อีเมลงานแข่ง (App\Notifications\RaceNotice) · HTML ในไฟล์นี้ห้ามย่อหน้าและห้ามเว้นบรรทัดกลางตาราง ไม่งั้น Markdown จะตีเป็นโค้ด --}}
<x-mail::message>
@if ($notice->kicker)
<p class="race-kicker">{{ $notice->kicker }}</p>
@endif

# {{ $notice->title }}

@if ($notice->adminCopy)
<x-mail::panel>
สำเนาถึงผู้ดูแล · ต้นฉบับส่งถึง {{ implode(', ', $notice->recipients) ?: 'ไม่มีผู้รับโดยตรง' }}
</x-mail::panel>
@elseif ($greeting)
{{ $greeting }}
@endif

{{ $notice->body }}

@if ($notice->progress)
<table class="race-progress" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
@foreach ($notice->progress as $i => $step)
<td class="race-step race-step-{{ $step['state'] }}" align="center" valign="top">
<span class="race-step-dot">{{ $step['state'] === 'done' ? '✓' : $i + 1 }}</span><br>
<span class="race-step-label">{{ $step['label'] }}</span>
</td>
@endforeach
</tr>
</table>
@endif

@if ($url)
<x-mail::button :url="$url">
{{ $actionLabel }}
</x-mail::button>
@endif

@if ($notice->details)
<table class="race-details" width="100%" cellpadding="0" cellspacing="0" role="presentation">
@foreach ($notice->details as $label => $value)
<tr>
<th class="race-details-label" align="left" valign="top">{{ $label }}</th>
<td class="race-details-value" align="left" valign="top">{!! collect((array) $value)->map(fn ($v) => e($v))->implode('<br>') !!}</td>
</tr>
@endforeach
</table>
@endif

@if ($notice->next)
<p class="race-next-title">ขั้นตอนถัดไป</p>
<ul class="race-next">
@foreach ($notice->next as $line)
<li>{{ $line }}</li>
@endforeach
</ul>
@endif

<p class="race-help">อีเมลนี้ส่งจากระบบอัตโนมัติ มีคำถามตอบกลับอีเมลนี้ได้เลย ทีมงานจะติดต่อกลับ</p>

ทีมงาน {{ $notice->kicker ?: config('app.name') }}

@if ($url)
<x-mail::subcopy>
ถ้ากดปุ่ม "{{ $actionLabel }}" ไม่ได้ คัดลอกลิงก์นี้ไปเปิดในเบราว์เซอร์: <span class="break-all">[{{ $url }}]({{ $url }})</span>
</x-mail::subcopy>
@endif
</x-mail::message>
