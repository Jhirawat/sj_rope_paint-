<div class="card p-3 p-md-4 mb-4">
    <h2 class="h5">ตรวจก่อนยืนยันงวด</h2>
    @if($pending['open'])
        <h3 class="h6 mt-3 text-danger">ยังไม่ได้ลงเวลาออก ({{ count($pending['open']) }}) ต้องแก้ก่อนจึงยืนยันได้</h3>
        <ul class="mb-0">@foreach($pending['open'] as $r)<li>{{ $r['name'] }} · <a href="{{ route('admin.attendance.index',['date'=>$r['day']]) }}">{{ $r['date'] }}</a></li>@endforeach</ul>
    @endif
    @if($pending['overtime'])
        <h3 class="h6 mt-3">OT ที่ยังไม่อนุมัติ ({{ count($pending['overtime']) }}) ถ้ายืนยันเลยจะไม่ได้ค่าแรงส่วนนี้</h3>
        <ul class="mb-0">@foreach($pending['overtime'] as $r)<li>{{ $r['name'] }} · <a href="{{ route('admin.attendance.index',['date'=>$r['day']]) }}">{{ $r['date'] }}</a> · {{ \App\Support\Payroll::hours($r['minutes']) }} ชม.</li>@endforeach</ul>
    @endif
    @if($pending['advances'])
        <h3 class="h6 mt-3">เงินเบิกที่ยังรออนุมัติ ({{ count($pending['advances']) }}) หลังยืนยันงวดจะอนุมัติไม่ได้</h3>
        <ul class="mb-1">@foreach($pending['advances'] as $r)<li>{{ $r['name'] }} · {{ $r['date'] }} · {{ number_format($r['amount'],2) }} บาท</li>@endforeach</ul>
        <a href="{{ route('admin.advances.index') }}">ไปหน้าเงินเบิก</a>
    @endif
    @if($pending['last_day'])
        <p class="mt-3 mb-0"><strong>วันนี้เป็นวันสุดท้ายของงวด</strong> ({{ $period->end_date->format('d/m/Y') }}) หลังยืนยันแล้วช่างจะลงเวลาของวันนี้ไม่ได้</p>
    @endif
    @if($pending['key'] && !$pending['open'])
        <form method="post" action="{{ route('admin.payroll.confirm',$period) }}" class="border-top mt-3 pt-3" onsubmit="return confirm('ยืนยันงวดนี้? ตัวเลขจะถูกล็อก และแก้ได้ด้วยรายการปรับยอดในงวดถัดไปเท่านั้น') && (this.querySelector('button').disabled=true)">@csrf
            <input type="hidden" name="pending_key" value="{{ $pending['key'] }}">
            <label class="d-flex align-items-center gap-2 mb-2" style="min-height:44px"><input type="checkbox" name="reviewed" value="1" class="form-check-input border-secondary m-0 flex-shrink-0" style="width:24px;height:24px" required @error('reviewed') aria-describedby="reviewed_error" @enderror> ตรวจแล้ว ยืนยันต่อ</label>
            @error('reviewed')<div class="text-danger small mb-2" id="reviewed_error">{{ $message }}</div>@enderror
            <button class="btn btn-sj" style="min-height:44px">ยืนยันงวด</button>
        </form>
    @endif
</div>
