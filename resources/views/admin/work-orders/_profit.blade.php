<div class="card p-3 p-md-4 mb-3"><h5>กำไรประมาณ</h5>
<table class="table mb-0"><tbody>
<tr><td>รายรับ</td><td class="text-end">{{ number_format($workOrder->income_amount,2) }}</td></tr>
<tr><td>ค่าแรง <div class="small text-muted">{{ $profit['note'] ?? 'จากเวลาที่ลงจริง' }}</div></td><td class="text-end">{{ number_format($profit['labour'],2) }}</td></tr>
<tr><td>วัสดุ</td><td class="text-end">{{ number_format($workOrder->material_cost,2) }}</td></tr>
<tr><td>อื่น ๆ</td><td class="text-end">{{ number_format($workOrder->other_cost,2) }}</td></tr>
<tr><th>กำไรประมาณ (บาท)</th><td class="text-end"><b class="{{ $profit['profit']>=0?'text-success':'text-danger' }}">{{ number_format($profit['profit'],2) }}</b></td></tr>
</tbody></table></div>
