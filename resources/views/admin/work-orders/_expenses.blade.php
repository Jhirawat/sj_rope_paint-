@php([$gone, $entries] = $workOrder->expenses->partition('cancelled_at'))
@if(session('expense_saved'))<div class="alert alert-success" role="status">{{ session('expense_saved') }}</div>@endif
@error('cancelled','expense')<div class="alert alert-warning" role="alert">{{ $message }}</div>@enderror
@php($typed = count(array_diff($errors->expense->keys(), ['cancelled'])))
<style>.cost-row{display:grid;grid-template-columns:minmax(0,1fr) auto 44px;gap:2px 12px;align-items:center;padding:10px 0;border-bottom:1px solid var(--admin-border);overflow-wrap:anywhere}.cost-row .btn{min-height:44px;padding:0}.cost-more>summary{min-height:46px;list-style:none;cursor:pointer}.cost-more>summary::-webkit-details-marker{display:none}.cost-more[open]>summary.btn-sj{display:none}</style>
@if($entries->isNotEmpty())
<h6 class="fw-bold mb-1">รายการค่าใช้จ่าย</h6>
@foreach($entries as $e)<div class="cost-row"><div>{{ $e->detail }}<div class="small text-muted">{{ $e->carried_from && $e->updated_at->eq($e->created_at) ? 'วันเปิดใบงาน ' : '' }}{{ $e->spent_on->format('d/m/Y') }} · {{ \App\Models\WorkOrderExpense::KINDS[$e->kind] }}</div></div><b>{{ number_format($e->amount,2) }}</b><a class="btn btn-outline-secondary" href="{{ route('admin.work-orders.expenses.edit',[$workOrder,$e]) }}" aria-label="แก้หรือยกเลิก {{ $e->detail }}"><i class="fa-solid fa-pen" aria-hidden="true"></i></a></div>@endforeach
<div class="cost-row border-0 mb-3"><b>รวมค่าใช้จ่าย</b><b>{{ number_format($profit['material']+$profit['other'],2) }}</b><span></span></div>
@endif
<details class="cost-more" @if($entries->isEmpty() || $typed) open @endif><summary class="btn btn-sj w-100"><i class="fa-solid fa-plus" aria-hidden="true"></i> เพิ่มค่าใช้จ่าย</summary><h6 class="fw-bold mb-3">เพิ่มค่าใช้จ่าย</h6>@include('admin.work-orders._expense-form',['expense'=>null])</details>
@if($gone->isNotEmpty())
<details class="cost-more mt-3"><summary class="d-flex align-items-center text-muted"><i class="fa-solid fa-clock-rotate-left me-2" aria-hidden="true"></i>รายการที่ยกเลิก ({{ $gone->count() }})</summary>
@foreach($gone as $e)<div class="cost-row"><div><s>{{ $e->detail }}</s><div class="small text-muted">{{ $e->spent_on->format('d/m/Y') }} · {{ \App\Models\WorkOrderExpense::KINDS[$e->kind] }}<br>ยกเลิกโดย {{ $e->cancelled_by_name ?: '-' }} {{ $e->cancelled_at->format('d/m/Y H:i') }}</div></div><s class="text-muted">{{ number_format($e->amount,2) }}</s><span></span></div>@endforeach</details>
@endif
