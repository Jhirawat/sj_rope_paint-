<?php

namespace App\Support;

use App\Models\{AttendanceRecord, StaffWarning};
use Illuminate\Support\Carbon;

class TimeClock
{
    /** Every third late day of a month gives one warning. It is a notice only and never takes money. */
    public static function syncLateWarnings(int $employeeId, string $date): void
    {
        $month = Carbon::parse($date);
        $range = [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()];
        $due = AttendanceRecord::where('employee_id', $employeeId)->whereBetween('work_date', $range)->where('is_late', true)
            ->orderBy('work_date')->get()->map(fn ($r) => $r->work_date->toDateString())->filter(fn ($d, $i) => ($i + 1) % 3 === 0);
        $given = StaffWarning::where('employee_id', $employeeId)->where('warning_type', 'late_3_times')->whereBetween('warning_date', $range)->get();
        foreach ($due->diff($given->map(fn ($w) => $w->warning_date->toDateString())) as $day) {
            StaffWarning::create([
                'employee_id' => $employeeId, 'warning_date' => $day, 'warning_type' => 'late_3_times',
                'title' => 'สายครบ 3 ครั้ง', 'description' => 'ใบเตือนอัตโนมัติ ไม่หักค่าแรง',
                'deduction_units' => 0, 'created_by' => auth()->id(),
            ]);
        }
        $given->reject(fn ($w) => $due->contains($w->warning_date->toDateString()))->each->delete();
    }
}
