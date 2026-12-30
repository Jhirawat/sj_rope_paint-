<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{AttendanceRecord,DailyWorkSummary,Employee,WorkOrder,WorkSegment};
use App\Support\{AuditTrail,Payroll,PrivatePhotos,TimeClock};
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AttendanceController extends Controller
{
    public function index(Request $request)
    {
        $date = $request->input('date', today()->toDateString());
        return view('admin.attendance.index', [
            'date' => $date,
            'employees' => Employee::activeOr(AttendanceRecord::whereDate('work_date', $date)->pluck('employee_id')->merge(DailyWorkSummary::whereDate('work_date', $date)->pluck('employee_id')))->orderBy('sort_order')->get(),
            'records' => AttendanceRecord::with('employee','workOrder')->whereDate('work_date', $date)->get()->keyBy('employee_id'),
            'summaries' => DailyWorkSummary::with('employee','workOrder')->whereDate('work_date', $date)->get()->keyBy('employee_id'),
            'segments' => WorkSegment::with('workOrder')->whereDate('work_date', $date)->orderBy('started_at')->get()->groupBy('employee_id'),
            'days' => array_map(fn ($d) => $d[Carbon::parse($date)->toDateString()] ?? null, Payroll::days($date, $date)),
            'workOrders' => WorkOrder::whereNotIn('status',['completed','cancelled'])->orderByDesc('id')->get(),
        ]);
    }

    public function checkIn(Request $request)
    {
        $data = $request->validate([
            'employee_id'=>'required|exists:employees,id',
            'work_order_id'=>'nullable|exists:work_orders,id',
            'work_date'=>'required|date',
            // Today may be left empty and means now. Another day always needs the real time.
            'check_in_time'=>[Rule::requiredIf(fn () => !Carbon::parse($request->input('work_date'))->isToday()),'nullable','date_format:H:i'],
            'check_in_photo'=>'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'latitude'=>'nullable|numeric',
            'longitude'=>'nullable|numeric',
            'morning_location_type'=>'required|in:company,site',
            'note'=>'nullable|string|max:1000',
        ]);
        $date = Carbon::parse($data['work_date'])->toDateString();
        $path = $request->file('check_in_photo')?->store('attendance/checkin',PrivatePhotos::DISK);
        $record = TimeClock::start(Employee::findOrFail($data['employee_id']), empty($data['check_in_time']) ? now() : Carbon::parse($date.' '.$data['check_in_time']), [
            'work_order_id'=>$data['work_order_id'] ?? null, 'check_in_photo'=>$path, 'check_in_latitude'=>$data['latitude'] ?? null, 'check_in_longitude'=>$data['longitude'] ?? null,
            'morning_location_type'=>$data['morning_location_type'], 'note'=>$data['note'] ?? null,
        ]);
        return back()->with('success', $record->is_late ? 'บันทึกเข้างานแล้ว: สาย '.$record->late_minutes.' นาที' : 'บันทึกเข้างานเรียบร้อยแล้ว');
    }

    public function checkOut(Request $request, AttendanceRecord $attendance)
    {
        if ($attendance->check_out_at) {
            return back()->withErrors('รายการนี้ออกงานแล้ว');
        }
        $data = $request->validate([
            'check_out_time'=>[Rule::requiredIf(!$attendance->work_date->isToday()),'nullable','date_format:H:i'],
            'check_out_photo'=>'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'latitude'=>'nullable|numeric',
            'longitude'=>'nullable|numeric',
            'note'=>'nullable|string|max:1000',
        ]);
        $path = $request->file('check_out_photo')?->store('attendance/checkout',PrivatePhotos::DISK);
        TimeClock::stop($attendance, empty($data['check_out_time']) ? now() : Carbon::parse($attendance->work_date->toDateString().' '.$data['check_out_time']), ['check_out_photo'=>$path, 'check_out_latitude'=>$data['latitude'] ?? null, 'check_out_longitude'=>$data['longitude'] ?? null, 'note'=>$data['note'] ?? null]);
        return back()->with('success','บันทึกออกงานเรียบร้อยแล้ว');
    }

    public function summarize(Request $request)
    {
        $data = $request->validate([
            'employee_id'=>'required|exists:employees,id',
            'work_order_id'=>'nullable|exists:work_orders,id',
            'work_date'=>'required|date',
            'times'=>'nullable|array|max:10',
            'times.*.id'=>'nullable|integer|distinct',
            'times.*.work_order_id'=>'nullable|integer|exists:work_orders,id',
            'times.*.start'=>'nullable|date_format:H:i',
            'times.*.end'=>'nullable|date_format:H:i',
            'approve_overtime'=>'nullable|boolean',
            'day_status'=>'required|in:full_day,half_day,three_quarter,absent,leave,late,weather_stop,site_issue',
            'reason'=>'nullable|string|max:255',
            'note'=>'nullable|string|max:1000',
            'weather_stop_photo'=>'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);
        $path = $request->file('weather_stop_photo')?->store('attendance/weather',PrivatePhotos::DISK);
        $date = Carbon::parse($data['work_date'])->toDateString();
        DB::transaction(function () use ($data, $date, $path) {
            Payroll::assertOpen($date, $date);
            Employee::lockForUpdate()->find($data['employee_id']);
            // A day kept the old way keeps its work_unit; hours of other days come from the clock.
            $summary = DailyWorkSummary::where('employee_id',$data['employee_id'])->whereDate('work_date',$date)->first() ?? new DailyWorkSummary(['employee_id'=>$data['employee_id'],'work_date'=>$date]);
            $times = fn () => WorkSegment::where('employee_id',$data['employee_id'])->whereDate('work_date',$date)->orderBy('started_at')->get()->map(fn ($s) => $s->started_at->format('H:i').'-'.$s->ended_at?->format('H:i'))->all();
            $old = $summary->toArray() + ['times'=>$times()];
            // Hours are sent only for days kept by the clock, so a day kept the old way does not lose its work_unit by accident.
            if (array_filter(array_merge(...array_map(fn ($t) => [$t['start'] ?? null, $t['end'] ?? null], $data['times'] ?? [])) ?: []) || $times() && isset($data['times'])) TimeClock::setDay($data['employee_id'], $date, $data['times']);
            $summary->fill(array_filter(['work_order_id'=>$data['work_order_id'] ?? null,'note'=>$data['note'] ?? null,'weather_stop_photo'=>$path]) + ['day_status'=>$data['day_status'],'reason'=>$data['reason'] ?? null,'approved_by'=>auth()->id(),'approved_at'=>now()]);
            if (isset($data['approve_overtime'])) {
                $day = Payroll::days($date, $date, (int) $data['employee_id'])[$data['employee_id']][$date] ?? null;
                $summary->overtime_minutes = $data['approve_overtime'] && $day ? $day['overtime'] + $day['holiday_overtime'] + $day['waiting'] : 0;
            }
            $summary->save();
            if ($record = AttendanceRecord::where('employee_id',$data['employee_id'])->whereDate('work_date',$date)->whereNotNull('check_in_at')->first()) TimeClock::syncLate($record);
            AuditTrail::log($summary->wasRecentlyCreated ? 'create' : 'update','work_days',$summary,$old,$summary->toArray() + ['times'=>$times()],'สรุปวันทำงาน');
        });
        return back()->with('success','บันทึกสรุปวันทำงานแล้ว');
    }

}
