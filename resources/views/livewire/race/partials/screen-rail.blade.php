{{-- แถบสถานี: หนึ่งช่องต่อหนึ่งสถานี เอียงตามโลโก้ รับ $stations จาก RaceLiveBoard::stationStates() --}}
<span class="ls-rail" role="img" aria-label="ผ่านแล้ว {{ collect($stations)->where('state', 'done')->count() }} จาก {{ count($stations) }} สถานี">@foreach ($stations as $s)<i class="is-{{ $s['state'] }}"></i>@endforeach</span>
