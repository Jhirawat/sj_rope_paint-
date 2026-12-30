@extends('layouts.admin')
@section('content')
<h1 class="h3 mb-1">แก้ค่าใช้จ่าย</h1><div class="text-muted mb-3">ใบงาน {{ $workOrder->work_order_no }}</div>
<div class="row"><div class="col-lg-8">
<div class="card p-3 p-md-4 mb-3">@include('admin.work-orders._expense-form')</div>
<div class="card p-3 p-md-4"><details @if(request('cancel')) open @endif><summary class="text-danger fw-bold d-flex align-items-center" style="min-height:44px;cursor:pointer"><i class="fa-solid fa-ban me-2" aria-hidden="true"></i>ยกเลิกรายการ</summary>
@error('confirm','expense')<div class="alert alert-warning mt-2" role="alert">{{ $message }}</div>@enderror
<p class="mt-2 mb-1"><b>ยกเลิก "{{ $expense->detail }}" {{ number_format($expense->amount,2) }} บาท?</b></p>
<p class="text-muted">รายการนี้จะไม่นับในยอด และนำกลับมาไม่ได้ แต่ยังดูย้อนหลังในใบงานได้ว่าใครยกเลิกเมื่อไร</p>
<form method="post" action="{{ route('admin.work-orders.expenses.cancel',[$workOrder,$expense]) }}" onsubmit="this.querySelector('button').disabled=true">@csrf<input type="hidden" name="confirm" value="1"><button class="btn btn-danger px-4" style="min-height:46px">ยืนยันยกเลิกรายการ</button></form></details></div>
</div></div>
@endsection
