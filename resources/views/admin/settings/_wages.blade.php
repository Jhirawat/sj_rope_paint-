@php
$rules = [
    'work_start'=>['เริ่มงาน','time'], 'work_end'=>['เลิกงาน','time'], 'break_start'=>['เริ่มพัก','time'], 'break_minutes'=>['พัก (นาที)','number'],
    'ot_rate'=>['OT (เท่า)','number'], 'holiday_rate'=>['วันหยุด (เท่า)','number'], 'holiday_ot_rate'=>['OT วันหยุด (เท่า)','number'],
];
@endphp
{{-- No required or min here: a browser cannot point at a field inside a closed tab, so the server checks. --}}
<div class="tab-pane fade" id="wages"><p class="small-help">ใช้กับงวดที่ยังเป็นร่างทั้งงวด งวดที่ยืนยันแล้วไม่เปลี่ยน</p>@unless($owner)<p class="alert alert-info py-2">ดูได้อย่างเดียว เวลางานและอัตราค่าแรงแก้ได้เฉพาะเจ้าของ (super_admin)</p>@endunless<div class="row g-3">
@foreach($rules as $key=>[$label,$type])<div class="col-6 {{ $loop->index<4 ? 'col-md-3' : 'col-md-4' }}"><label for="{{ $key }}">{{ $label }}</label><input type="{{ $type }}" id="{{ $key }}" name="{{ $key }}" @if($type==='number') step="any" inputmode="decimal" @endif @isset(\App\Support\WorkRules::MINIMUM_RATES[$key]) data-minimum="{{ \App\Support\WorkRules::MINIMUM_RATES[$key] }}" data-label="{{ \Illuminate\Support\Str::before($label,' (') }}" @endisset class="form-control" style="min-height:44px" @disabled(! $owner) value="{{ old($key,$settings[$key] ?? \App\Support\WorkRules::DEFAULTS[$key]) }}" @error($key) aria-describedby="{{ $key }}_error" @enderror>@error($key)<div class="text-danger small" id="{{ $key }}_error" data-wage-error>{{ $message }}</div>@enderror</div>@endforeach
</div><p class="mt-3 mb-0 fw-bold" id="rateWarning" aria-live="polite"></p></div>
