<form method="post" action="{{ route('admin.payroll.adjust',$period) }}" class="card p-3 p-md-4 mt-4" onsubmit="this.querySelector('button').disabled=true">@csrf
    <input type="hidden" name="request_key" value="{{ old('request_key',(string) \Illuminate\Support\Str::uuid()) }}">
    <input type="hidden" name="target_start" value="{{ $target->start_date->toDateString() }}">
    <h2 class="h5 mb-1">ปรับยอด</h2>
    <p class="mb-3">งวดนี้ล็อกแล้ว รายการนี้จะไปรวมใน <strong>{{ $target->name }}</strong> ({{ $target->start_date->format('d/m/Y') }} - {{ $target->end_date->format('d/m/Y') }})</p>
    @error('target_start')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
    <div class="row g-3">
        <div class="col-md-4"><label class="form-label" for="adj_employee">พนักงาน</label><select id="adj_employee" name="employee_id" class="form-select" style="min-height:44px" required><option value="">เลือกพนักงาน</option>@foreach($employees as $e)<option value="{{ $e->id }}" @selected(old('employee_id')==$e->id)>{{ $e->name }}</option>@endforeach</select>@error('employee_id')<div class="text-danger small">{{ $message }}</div>@enderror</div>
        <div class="col-md-4"><label class="form-label" for="adj_direction">เพิ่มหรือลด</label><select id="adj_direction" name="direction" class="form-select" style="min-height:44px"><option value="add">จ่ายเพิ่ม</option><option value="subtract" @selected(old('direction')==='subtract')>ลดยอด</option></select>@error('direction')<div class="text-danger small">{{ $message }}</div>@enderror</div>
        <div class="col-md-4"><label class="form-label" for="adj_amount">จำนวนเงิน (บาท)</label><input id="adj_amount" type="number" inputmode="decimal" name="amount" min="0.01" max="100000" step="0.01" class="form-control" style="min-height:44px" value="{{ old('amount') }}" required>@error('amount')<div class="text-danger small">{{ $message }}</div>@enderror</div>
        <div class="col-12"><label class="form-label" for="adj_reason">เหตุผล</label><input id="adj_reason" name="reason" maxlength="255" class="form-control" style="min-height:44px" value="{{ old('reason') }}" required>@error('reason')<div class="text-danger small">{{ $message }}</div>@enderror</div>
    </div>
    <div class="mt-3"><button class="btn {{ $period->status==='confirmed' ? 'btn-outline-primary' : 'btn-sj' }}" style="min-height:44px">บันทึกรายการปรับยอด</button></div>
</form>
