<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\{Employee,DailyWorkSummary,AttendanceRecord,AdvancePayment,WorkOrder};
use App\Support\Payroll;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
class OwnerReportController extends Controller
{
    public function index(Request $request)
    {
        $month = $request->input('month', now()->format('Y-m'));
        $start = Carbon::parse($month.'-01')->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $days = Payroll::days($start, $end);
        $hours = Payroll::hoursOf($days);
        $employees = Employee::activeOr(array_keys($hours))->orderBy('sort_order')->get();
        $lateCounts = AttendanceRecord::selectRaw('employee_id, count(*) as total')->whereBetween('work_date',[$start,$end])->where('is_late',1)->groupBy('employee_id')->pluck('total','employee_id');
        $absentCounts = DailyWorkSummary::selectRaw('employee_id, count(*) as total')->whereBetween('work_date',[$start,$end])->where('day_status','absent')->groupBy('employee_id')->pluck('total','employee_id');
        $advanceTotals = AdvancePayment::selectRaw('employee_id, sum(amount) as total')->whereBetween('request_date',[$start,$end])->whereIn('status',['pending','approved','paid'])->groupBy('employee_id')->pluck('total','employee_id');
        $rows = $employees->map(function($e) use($hours,$lateCounts,$absentCounts,$advanceTotals){
            return (object)['employee'=>$e,'hours'=>$hours[$e->id]??0,'late_count'=>(int)($lateCounts[$e->id]??0),'absent_count'=>(int)($absentCounts[$e->id]??0),'advance_total'=>(float)($advanceTotals[$e->id]??0),'score'=>100-((int)($lateCounts[$e->id]??0)*2)-((int)($absentCounts[$e->id]??0)*10)];
        });
        $workOrders = WorkOrder::with('workTeam')->latest()->take(10)->get();
        return view('admin.owner-reports.index', [
            'month'=>$month,'start'=>$start,'end'=>$end,'rows'=>$rows,
            'topHardWorkers'=>$rows->sortByDesc('hours')->take(5),
            'topLate'=>$rows->sortByDesc('late_count')->take(5),
            'topAbsent'=>$rows->sortByDesc('absent_count')->take(5),
            'topAdvance'=>$rows->sortByDesc('advance_total')->take(5),
            'hallOfFame'=>$rows->filter(fn($r)=>$r->late_count==0 && $r->absent_count==0 && $r->hours>0)->sortByDesc('hours')->take(5),
            'workOrders'=>$workOrders,'profits'=>Payroll::profits($workOrders),
            'noJob'=>Payroll::labour($days)[0] ?? 0,
        ]);
    }
}
