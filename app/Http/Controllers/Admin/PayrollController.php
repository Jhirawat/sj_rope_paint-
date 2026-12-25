<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PayrollPeriod;
use App\Support\Payroll;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class PayrollController extends Controller
{
    public function index(Request $request)
    {
        $month = $request->input('month', now()->format('Y-m'));
        $periods = PayrollPeriod::where('start_date','like',$month.'%')->orderBy('start_date')->get();
        if ($periods->isEmpty()) {
            $this->ensurePeriods($month);
            $periods = PayrollPeriod::where('start_date','like',$month.'%')->orderBy('start_date')->get();
        }
        return view('admin.payroll.index', compact('periods','month'));
    }

    public function show(PayrollPeriod $period)
    {
        Payroll::refresh($period);
        return view('admin.payroll.show', ['period'=>$period->load('items.employee')]);
    }

    public function confirm(PayrollPeriod $period)
    {
        Payroll::refresh($period);
        $period->update(['status'=>'confirmed']);
        return back()->with('success','ยืนยันรอบจ่ายแล้ว');
    }

    public function markPaid(PayrollPeriod $period)
    {
        $period->update(['status'=>'paid','paid_at'=>now()]);
        return back()->with('success','บันทึกจ่ายค่าแรงแล้ว');
    }

    public function exportCsv(PayrollPeriod $period)
    {
        Payroll::refresh($period);
        $filename = 'payroll_'.$period->start_date->format('Ymd').'_to_'.$period->end_date->format('Ymd').'.csv';
        return response()->streamDownload(function() use ($period) {
            $out = fopen('php://output','w');
            fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($out, ['พนักงาน','ค่าแรง/วัน','เวลาทำงานรวม','ปกติ (ชม.)','OT (ชม.)','วันหยุด (ชม.)','OT วันหยุด (ชม.)','ค่าแรงรวม','โบนัส','หัก','เงินเบิก','ยอดสุทธิ','สาย','ใบเตือน']);
            foreach($period->items()->with('employee')->get() as $item){
                fputcsv($out, [$item->employee?->name,$item->daily_wage,$item->timeLabel(),...array_map(fn($m)=>$m===null ? '' : Payroll::hours($m),[$item->regular_minutes,$item->overtime_minutes,$item->holiday_minutes,$item->holiday_overtime_minutes]),$item->gross_amount,$item->bonus_amount,$item->deduction_amount,$item->advance_amount,$item->net_amount,$item->late_count,$item->warning_count]);
            }
            fclose($out);
        }, $filename);
    }

    private function ensurePeriods(string $month): void
    {
        $first = Carbon::createFromFormat('Y-m-d', $month.'-01');
        PayrollPeriod::firstOrCreate(['start_date'=>$first->copy()->startOfMonth()->toDateString(),'end_date'=>$first->copy()->day(15)->toDateString()], ['name'=>'รอบจ่าย 1-15 '.$first->format('m/Y')]);
        PayrollPeriod::firstOrCreate(['start_date'=>$first->copy()->day(16)->toDateString(),'end_date'=>$first->copy()->endOfMonth()->toDateString()], ['name'=>'รอบจ่าย 16-'.$first->copy()->endOfMonth()->day.' '.$first->format('m/Y')]);
    }
}
