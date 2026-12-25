<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Employee,PayrollPeriod};
use App\Support\Payroll;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class PayrollController extends Controller
{
    public function index(Request $request)
    {
        $month = $request->input('month', now()->format('Y-m'));
        Payroll::ensurePeriods(Carbon::parse($month.'-01'));
        $periods = PayrollPeriod::where('start_date','like',$month.'%')->orderBy('start_date')->get();
        return view('admin.payroll.index', compact('periods','month'));
    }

    public function show(PayrollPeriod $period)
    {
        Payroll::refresh($period);
        $period->refresh()->load('items.employee','adjustments.employee','adjustments.source');
        $draft = $period->status === 'draft';
        return view('admin.payroll.show', [
            'period'=>$period,
            'pending'=>$draft ? Payroll::pending($period) : null,
            'target'=>$draft ? null : Payroll::nextOpen($period),
            'employees'=>$draft ? collect() : Employee::activeOr($period->items->pluck('employee_id'))->orderBy('sort_order')->get(),
        ]);
    }

    public function confirm(Request $request, PayrollPeriod $period)
    {
        $reviewed = $request->boolean('reviewed') ? $request->string('pending_key')->toString() : null;
        return back()->with('success', Payroll::advance($period,'confirmed',$reviewed) ? 'ยืนยันงวดแล้ว ตัวเลขถูกล็อก' : 'งวดนี้ยืนยันไปแล้ว');
    }

    public function markPaid(PayrollPeriod $period)
    {
        return back()->with('success', Payroll::advance($period,'paid') ? 'บันทึกจ่ายค่าแรงแล้ว' : 'งวดนี้บันทึกจ่ายไปแล้ว');
    }

    public function adjust(Request $request, PayrollPeriod $period)
    {
        $data = $request->validate([
            'employee_id'=>'required|exists:employees,id',
            'direction'=>'required|in:add,subtract',
            'amount'=>'required|numeric|decimal:0,2|between:0.01,100000',
            'reason'=>'required|string|max:255',
            'request_key'=>'required|uuid',
            'target_start'=>'required|date_format:Y-m-d',
        ], ['employee_id.*'=>'เลือกพนักงาน','direction.*'=>'เลือกจ่ายเพิ่มหรือลดยอด','amount.*'=>'กรอกจำนวนเงินมากกว่า 0 ทศนิยมไม่เกิน 2 ตำแหน่ง','reason.required'=>'กรอกเหตุผล','reason.max'=>'เหตุผลยาวเกิน 255 ตัวอักษร']);
        if ($data['direction'] === 'subtract') $data['amount'] = -$data['amount'];
        unset($data['direction']);
        $target = PayrollPeriod::find(Payroll::adjust($period, $data)->payroll_period_id);
        return back()->with('success','บันทึกรายการปรับยอดใน '.$target->name.' แล้ว');
    }

    public function exportCsv(PayrollPeriod $period)
    {
        Payroll::refresh($period);
        $filename = 'payroll_'.$period->start_date->format('Ymd').'_to_'.$period->end_date->format('Ymd').'.csv';
        return response()->streamDownload(function() use ($period) {
            $out = fopen('php://output','w');
            fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($out, ['พนักงาน','ค่าแรง/วัน','เวลาทำงานรวม','ปกติ (ชม.)','OT (ชม.)','วันหยุด (ชม.)','OT วันหยุด (ชม.)','ค่าแรงรวม','โบนัส','หัก','ปรับยอด','เงินเบิก','ยอดสุทธิ','สาย','ใบเตือน']);
            foreach($period->items()->with('employee')->get() as $item){
                fputcsv($out, [$item->employee?->name,$item->daily_wage,$item->timeLabel(),...array_map(fn($m)=>$m===null ? '' : Payroll::hours($m),[$item->regular_minutes,$item->overtime_minutes,$item->holiday_minutes,$item->holiday_overtime_minutes]),$item->gross_amount,$item->bonus_amount,$item->deduction_amount,$item->adjustment_amount,$item->advance_amount,$item->net_amount,$item->late_count,$item->warning_count]);
            }
            fclose($out);
        }, $filename);
    }
}
