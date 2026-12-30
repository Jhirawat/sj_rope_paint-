<div class="card p-3 p-md-4 mb-3" id="expenses"><h5 class="mb-1">กำไรประมาณ</h5><div class="small text-muted mb-2"><i class="fa-solid fa-lock" aria-hidden="true"></i> เห็นเฉพาะเจ้าของและแอดมิน</div>
<table class="table mb-4"><tbody>
<tr><td>รายรับ</td><td class="text-end">{{ number_format($workOrder->income_amount,2) }}</td></tr>
<tr><td>ค่าแรง <div class="small text-muted">{{ $profit['note'] ?? 'จากเวลาที่ลงจริง' }}</div></td><td class="text-end">{{ number_format($profit['labour'],2) }}</td></tr>
<tr><td>วัสดุ</td><td class="text-end">@if($profit['material']===null)@include('admin.work-orders._no-material')@else{{ number_format($profit['material'],2) }}@endif</td></tr>
<tr><td>อื่น ๆ</td><td class="text-end">{{ number_format($profit['other'],2) }}</td></tr>
@if($profit['material']===null)
<tr><th>เหลือก่อนหักค่าวัสดุ (บาท)<div class="small text-muted fw-normal">ยังไม่ใช่กำไร ใส่ค่าวัสดุก่อน</div></th><td class="text-end"><b>{{ number_format($profit['profit'],2) }}</b></td></tr>
@else
<tr><th>กำไรประมาณ (บาท)</th><td class="text-end"><b class="fs-5 {{ $profit['profit']>=0?'text-success':'text-danger' }}">{{ number_format($profit['profit'],2) }}</b></td></tr>
@endif
</tbody></table>
@include('admin.work-orders._expenses')</div>
