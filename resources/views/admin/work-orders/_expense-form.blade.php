{{-- $expense is null for a new entry. --}}
@php($bad = $errors->expense)
@php($kind = old('kind', $expense->kind ?? 'material'))
<style>
.cost-type{display:grid;grid-template-columns:1fr 1fr;gap:8px}.cost-type label{position:relative}.cost-type input{position:absolute;opacity:0}
.cost-type span{display:flex;align-items:center;justify-content:center;min-height:46px;border:1px solid var(--admin-muted);border-radius:12px;cursor:pointer}
.cost-type input:checked+span{border:2px solid var(--admin-secondary);font-weight:700;box-shadow:inset 0 0 0 100px rgba(30,107,255,.08)}
.cost-type input:focus-visible+span{outline:3px solid var(--admin-secondary);outline-offset:2px}
.cost-form .form-control,.cost-form .btn{min-height:46px}.cost-form legend{font-size:1rem;margin-bottom:0}.cost-form .form-control:not(.is-invalid){border-color:var(--admin-muted)}
</style>
<form method="post" action="{{ $expense ? route('admin.work-orders.expenses.update',[$workOrder,$expense]) : route('admin.work-orders.expenses.store',$workOrder) }}" class="cost-form" novalidate onsubmit="const b=this.querySelector('button');setTimeout(()=>b.disabled=true)">@csrf
@if($expense)@method('patch')@else<input type="hidden" name="request_key" value="{{ $bad->has('request_key') ? Str::uuid() : old('request_key',(string) Str::uuid()) }}">@endif
@if($fields = count(array_diff($bad->keys(), ['confirm','cancelled'])))<div class="alert alert-danger" role="alert">ยังไม่ได้บันทึก {{ $bad->has('request_key') ? $bad->first('request_key') : 'กรุณาแก้ '.$fields.' ช่องที่มีข้อความสีแดง' }}</div>@endif
<div class="row g-3">
<fieldset class="col-12 col-md-5"><legend>ประเภท</legend><div class="cost-type">@foreach(\App\Models\WorkOrderExpense::KINDS as $key=>$label)<label><input type="radio" name="kind" value="{{ $key }}" @checked($kind===$key)><span>{{ $label }}</span></label>@endforeach</div>@error('kind','expense')<div class="text-danger small mt-1">{{ $message }}</div>@enderror</fieldset>
@foreach(['detail'=>['รายละเอียด','col-12 col-md-7','type=text maxlength=255',$expense?->detail,'เช่น สีทาภายนอก 2 ถัง'],'amount'=>['จำนวนเงิน (บาท)','col-6 col-md-5','type=text inputmode=decimal autocomplete=off',$expense?->amount,'0.00'],'spent_on'=>['วันที่จ่าย','col-6 col-md-4','type=date max='.today()->toDateString(),($expense?->spent_on ?? today())->toDateString(),'']] as $name=>[$label,$col,$attributes,$value,$hint])
<div class="{{ $col }}"><label for="cost-{{ $name }}">{{ $label }}</label><input id="cost-{{ $name }}" name="{{ $name }}" {{ $attributes }} class="form-control {{ $name==='amount'?'text-end':'' }} {{ $bad->has($name)?'is-invalid':'' }}" style="background-image:none" value="{{ old($name,$value) }}" placeholder="{{ $hint }}" @if($bad->has($name)) aria-invalid="true" aria-describedby="cost-{{ $name }}-error" @endif>@error($name,'expense')<div id="cost-{{ $name }}-error" class="text-danger small mt-1">{{ $message }}</div>@enderror</div>
@endforeach
<div class="col-12 d-flex flex-column flex-md-row align-items-md-center gap-2"><button class="btn btn-sj px-4">{{ $expense ? 'บันทึกการแก้ไข' : 'บันทึกรายการ' }}</button>@if($expense)<a href="{{ route('admin.work-orders.show',$workOrder) }}#expenses" class="btn btn-outline-secondary px-4">กลับใบงาน</a>@else<span class="small text-muted">งานที่ไม่ใช้วัสดุ ให้เลือกวัสดุแล้วใส่ 0</span>@endif</div>
</div></form>
<script>addEventListener('pageshow',()=>document.querySelectorAll('.cost-form button').forEach(b=>b.disabled=false))</script>
