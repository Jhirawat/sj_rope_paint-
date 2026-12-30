@php
    $current = $segments->firstWhere('ended_at', null);
    $working = $attendance?->check_in_at && !$attendance->check_out_at;
    $choices = $myWorkOrders->keyBy('id');
    $picked = old('work_order_id', $choices->count() < 2 ? ($choices->keys()->first() ?? 'other') : null);
    $label = fn ($order) => $order ? ($order->job_type ?: $order->work_order_no) : 'งานอื่น ไม่มีในรายการ';
    $summary = fn ($order) => $order->customer_name.' · '.$order->work_order_no.' · '.($order->last_worked && \Illuminate\Support\Carbon::parse($order->last_worked)->isYesterday() ? 'ทำล่าสุดเมื่อวาน' : $order->statusText());
@endphp
<style>
.job-clock { padding: 20px; scroll-margin-block: 80px; }
.job-clock button, .job-clock input, .job-clock label { scroll-margin-block: 90px; }
.job-clock button, .job-clock .job-photo { min-height: 56px; border-radius: 18px; font-size: 17px; font-weight: 700; }
.job-option { display:flex; align-items:center; gap:14px; min-height:66px; padding:10px 14px; border:2px solid #cbd5e1; border-radius:16px; cursor:pointer; overflow-wrap:anywhere; }
.job-option input { flex:none; width:24px; height:24px; accent-color:var(--navy); }
.job-option:has(:checked) { background:#eaf1fb; border-color:var(--navy); }
.job-option:focus-within, .job-photo:focus-within { outline:3px solid var(--blue); outline-offset:2px; }
.job-clock small { display:block; color:#526070; }
.job-clock .job-outline { color:var(--navy); border:2px solid var(--navy); display:flex; align-items:center; justify-content:center; cursor:pointer; }
.job-clock .job-outline:hover { background:var(--light); }
.job-clock[aria-busy] button[aria-busy]::after { content:' · กำลังบันทึก…'; }
.job-clock .job-go:disabled { background:#e2e8f0; color:#475569; opacity:1; }
.job-clock .job-history { background:var(--light); border-radius:16px; padding:16px; font-size:14px; }
.job-clock .job-move-panel button { min-height:48px; color:var(--navy); }
</style>
<div class="big-card bg-white job-clock mb-3">
    @if($working)
        <small>กำลังทำ</small>
        <h2 class="h5 fw-bold mt-2">{{ $label($current?->workOrder) }}</h2>
        @if($current?->workOrder)<small>{{ $current->workOrder->customer_name }} · {{ $current->workOrder->statusText() }}</small>@endif
        <div class="job-history my-3">
            <b>เวลาวันนี้</b>
            @foreach($segments as $segment)
                <div class="d-flex justify-content-between gap-2 mt-2">
                    <span>{{ $label($segment->workOrder) }}</span>
                    <span class="text-nowrap">{{ $segment->started_at->format('H:i') }}–{{ $segment->ended_at?->format('H:i') ?? 'ตอนนี้' }}</span>
                </div>
            @endforeach
        </div>
        @if($attendance->is_late)<p class="text-danger">เข้าสาย {{ $attendance->late_minutes }} นาที</p>@endif
        @if($current && ($current->work_order_id || $choices->isNotEmpty()))
            <button class="btn job-outline w-100 job-move mb-3" type="button" aria-controls="move-jobs" aria-expanded="false">ย้ายงาน</button>
            <form id="move-jobs" method="post" action="{{ route('staff.switch-job') }}" class="job-move-panel" @unless($errors->has('work_order_id')) hidden @endunless>
                @csrf
                <input type="hidden" name="segment_id" value="{{ $current->id }}">
                <h3 class="h5 fw-bold mb-3">ย้ายไปงานไหน</h3>
                @foreach($choices as $order)
                    @if($order->id != $current->work_order_id)
                        <button class="btn job-option text-start w-100 mb-2" name="work_order_id" value="{{ $order->id }}">
                            <span>{{ $label($order) }}<small class="fw-normal">{{ $summary($order) }}</small></span>
                        </button>
                    @endif
                @endforeach
                @if($current->work_order_id)
                    <button class="btn job-option w-100 mb-2" name="work_order_id" value="other">งานอื่น ไม่มีในรายการ</button>
                @endif
                @error('work_order_id')<p class="text-danger" role="alert">{{ $message }}</p>@enderror
                <button class="btn w-100" type="button" id="keep-job">ไม่ย้าย ทำงานเดิมต่อ</button>
            </form>
        @endif
    @else
        @if($attendance?->check_out_at)
            <div class="alert alert-info rounded-4">ออกงานล่าสุด {{ $attendance->check_out_at->format('H:i') }} · ถ้ากลับมาทำต่อวันนี้ ให้เข้างานอีกครั้ง</div>
        @endif
        <form method="post" action="{{ route('staff.check-in') }}" enctype="multipart/form-data" id="clock-in">
            @csrf
            <fieldset class="mb-3">
                <legend class="fs-5 fw-bold mb-1">วันนี้ทำงานไหน</legend>
                <small class="mb-3">{{ match($choices->count()) {0=>'ยังไม่มีใบงานของคุณ เข้างานได้ตามปกติ',1=>'วันนี้มีงานเดียว เลือกให้แล้ว',default=>'แตะเลือก 1 งาน ย้ายงานระหว่างวันได้'} }}</small>
                @foreach($choices->all() + ['other'=>null] as $id=>$order)
                    <label class="job-option mb-2">
                        <input type="radio" name="work_order_id" aria-describedby="job-error" value="{{ $id }}" required @checked((string)$picked === (string)$id)>
                        <span><b>{{ $label($order) }}</b><small>{{ $order ? $summary($order) : 'หัวหน้าจะเลือกใบงานให้ทีหลัง' }}</small></span>
                    </label>
                @endforeach
                <div id="job-error" class="text-danger" role="alert">@error('work_order_id'){{ $message }}@enderror</div>
            </fieldset>
            <label class="job-photo job-outline w-100 mb-2">
                <input class="visually-hidden" type="file" name="photo" accept="image/jpeg,image/png,image/webp" capture="environment" required>
                <span>ถ่ายรูปเข้างาน</span>
            </label>
            @error('photo')<p class="text-danger">{{ $message }}</p>@enderror
            <input type="hidden" name="latitude" class="lat"><input type="hidden" name="longitude" class="lng">
            <button type="button" class="btn btn-outline-primary w-100 mb-2 btn-big" onclick="fillGPS()"><i class="fa-solid fa-location-crosshairs"></i> ดึงตำแหน่ง</button>
            <button class="btn btn-sj w-100 btn-big job-go">เข้างานตอนนี้</button>
            <small class="text-center mt-2">ค่าแรงคิดจากเวลาที่ทำจริง</small>
        </form>
    @endif
    @if($working)
        <div id="clock-out">
            <form method="post" action="{{ route('staff.check-out') }}" enctype="multipart/form-data">@csrf<div class="mb-2"><label class="form-label">รูปหลังเลิกงาน / รูปเก็บของ</label><input type="file" name="photo" class="form-control" accept="image/*" capture="environment"></div><input type="hidden" name="latitude" class="lat"><input type="hidden" name="longitude" class="lng"><button type="button" class="btn btn-outline-primary w-100 mb-2 btn-big" onclick="fillGPS()"><i class="fa-solid fa-location-crosshairs"></i> ดึงตำแหน่ง</button><button class="btn btn-dark w-100 btn-big"><i class="fa-solid fa-right-from-bracket"></i> ออกงานตอนนี้</button></form>
        </div>
    @endif
</div>
<script>
(() => {
    const card = document.querySelector('.job-clock');
    const checkIn = card.querySelector('#clock-in');
    function refresh() {
        card.removeAttribute('aria-busy');
        card.querySelectorAll('[aria-busy]').forEach(b => b.removeAttribute('aria-busy'));
        card.querySelector('[data-move-value]')?.remove();
        card.querySelectorAll('button').forEach(b => b.disabled = false);
        if (!checkIn) return;
        const picked = checkIn.querySelector('input:checked');
        const ready = checkIn.photo.files.length > 0;
        const button = checkIn.querySelector('.job-go');
        checkIn.querySelector('.job-photo span').textContent = ready ? 'ถ่ายรูปแล้ว แตะเพื่อถ่ายใหม่' : 'ถ่ายรูปเข้างาน';
        button.disabled = !picked || !ready;
        button.textContent = !picked ? 'เลือกงานก่อนเข้างาน' : !ready ? 'ถ่ายรูปก่อนเข้างาน' : 'เข้างานตอนนี้';
        if (picked) checkIn.querySelector('#job-error').textContent = '';
    }
    if (checkIn) {
        checkIn.photo.addEventListener('change', () => {
            if (!checkIn.querySelector('input:checked')) checkIn.querySelector('#job-error').textContent = 'เลือกงานก่อนเข้างาน';
        });
    }
    const move = card.querySelector('.job-move');
    function moving(on) {
        move.hidden = on;
        move.setAttribute('aria-expanded', String(on));
        card.querySelector('#move-jobs').hidden = !on;
        card.querySelector('#clock-out').hidden = on;
    }
    if (move) {
        moving(!card.querySelector('#move-jobs').hidden);
        move.onclick = () => { moving(true); card.querySelector('#move-jobs button').focus(); };
        card.querySelector('#keep-job').onclick = () => { moving(false); move.focus(); };
    }
    card.addEventListener('change', () => {
        if (!card.hasAttribute('aria-busy')) refresh();
    });
    window.addEventListener('pageshow', refresh);
    refresh();
    card.addEventListener('submit', event => {
        if (card.hasAttribute('aria-busy')) { event.preventDefault(); return; }
        card.setAttribute('aria-busy', 'true');
        const button = event.submitter;
        if (button?.name) {
            const value = document.createElement('input');
            value.dataset.moveValue = '';
            value.type = 'hidden'; value.name = button.name; value.value = button.value;
            button.form.append(value);
        }
        card.querySelectorAll('button').forEach(b => b.disabled = true);
        if (button) button.setAttribute('aria-busy', 'true');
    });
})();
</script>
