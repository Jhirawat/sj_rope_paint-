<?php

namespace App\Support;

use App\Models\{AttendanceRecord, DailyWorkSummary, Employee, StaffWarning, WorkOrder, WorkSegment};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The only place that writes clock times. */
class TimeClock
{
    private static function checkAssignment(Employee $employee, ?int $job): void
    {
        if ($job !== null && ! WorkOrder::whereKey($job)->lockForUpdate()->openFor($employee)->first()) {
            throw ValidationException::withMessages(['work_order_id'=>'ใบงานนี้ปิดแล้วหรือไม่ได้มอบหมายให้คุณ']);
        }
    }

    /** Starts a spell of work. A second one on the same day is a restart after a stop. */
    public static function start(Employee $employee, Carbon $at, array $details = [], bool $byStaff = false): AttendanceRecord
    {
        return DB::transaction(function () use ($employee, $at, $details, $byStaff) {
            $date = $at->toDateString();
            Payroll::assertOpen($date, $date);
            $employee = Employee::lockForUpdate()->findOrFail($employee->id);
            if ($byStaff) {
                self::checkAssignment($employee, $details['work_order_id'] ?? null);
            }
            $record = AttendanceRecord::where('employee_id', $employee->id)->whereDate('work_date', $date)->first();
            $segments = WorkSegment::where('employee_id', $employee->id)->whereDate('work_date', $date)->get();
            if ($at->isFuture()) {
                throw ValidationException::withMessages(['check_in_time' => 'เวลานี้ยังมาไม่ถึง']);
            }
            if ($record && ! $record->check_in_at) {
                $record->update(['check_in_at' => $at]);
            } elseif ($record && ! $record->check_out_at) {
                throw ValidationException::withMessages(['work_date' => 'วันนี้เข้างานแล้ว หากต้องการแก้ไขให้แจ้งหัวหน้าช่างหรือ Admin']);
            }
            if ($record?->check_out_at?->gt($at)) {
                throw ValidationException::withMessages(['work_date' => 'เวลาเริ่มต้องไม่ก่อนเวลาออกงานช่วงก่อนหน้า']);
            }
            if ($record?->check_out_at && $segments->isEmpty()) {
                // The first spell was kept before spells existed.
                WorkSegment::create(['employee_id' => $employee->id, 'work_order_id' => $record->work_order_id, 'work_date' => $date, 'started_at' => $record->check_in_at, 'ended_at' => $record->check_out_at]);
            }
            WorkSegment::create(['employee_id' => $employee->id, 'work_order_id' => $details['work_order_id'] ?? null, 'work_date' => $date, 'started_at' => $at, 'start_photo' => $details['check_in_photo'] ?? null]);
            if ($record) {
                $record->update(['check_out_at' => null, 'status' => 'checked_in', 'note' => self::note($record, $details['note'] ?? null)]);
            } else {
                $record = AttendanceRecord::create($details + ['employee_id' => $employee->id, 'work_date' => $date, 'check_in_at' => $at, 'status' => 'checked_in']);
            }
            self::syncLate($record);

            return $record;
        });
    }

    /** Compare the open segment under lock so that an old tap cannot move the worker twice. */
    public static function switchJob(Employee $employee, int $segmentId, ?int $job): void
    {
        DB::transaction(function () use ($employee, $segmentId, $job) {
            $date = today()->toDateString();
            Payroll::assertOpen($date, $date);
            $employee = Employee::lockForUpdate()->findOrFail($employee->id);
            self::checkAssignment($employee, $job);
            $record = AttendanceRecord::where('employee_id', $employee->id)->whereDate('work_date', $date)
                ->whereNotNull('check_in_at')->whereNull('check_out_at')->lockForUpdate()->first();
            $current = WorkSegment::where('employee_id', $employee->id)->whereDate('work_date', $date)
                ->whereNull('ended_at')->lockForUpdate()->first();
            if (! $record || ! $current || $current->id !== $segmentId || ($current->work_order_id === null ? null : (int) $current->work_order_id) === $job) {
                throw ValidationException::withMessages(['work_order_id' => 'งานปัจจุบันเปลี่ยนแล้ว กรุณาตรวจสอบอีกครั้ง']);
            }
            $at = now();
            if ($at->lte($current->started_at)) {
                throw ValidationException::withMessages(['work_order_id' => 'เพิ่งเริ่มช่วงนี้ กรุณารอสักครู่']);
            }
            $current->update(['ended_at' => $at]);
            WorkSegment::create(['employee_id' => $employee->id, 'work_date' => $date, 'started_at' => $at, 'work_order_id' => $job]);
        });
    }

    public static function stop(AttendanceRecord $record, Carbon $at, array $details = []): void
    {
        DB::transaction(function () use ($record, $at, $details) {
            Payroll::assertOpen($record->work_date->toDateString(), $record->work_date->toDateString());
            $record = AttendanceRecord::lockForUpdate()->findOrFail($record->id);
            if ($record->check_out_at) {
                throw ValidationException::withMessages(['work_date' => 'รายการนี้ออกงานแล้ว']);
            }
            $date = $record->work_date->toDateString();
            $segment = WorkSegment::where('employee_id', $record->employee_id)->whereDate('work_date', $date)->whereNull('ended_at')->latest('started_at')->first()
                ?? new WorkSegment(['employee_id' => $record->employee_id, 'work_order_id' => $record->work_order_id, 'work_date' => $date, 'started_at' => $record->check_in_at]);
            if ($at->toDateString() !== $date || $at->lt($segment->started_at) || $at->isFuture()) {
                throw ValidationException::withMessages(['work_date' => 'เวลาออกงานต้องอยู่ในวันเดียวกันและไม่ก่อนเวลาเข้างาน']);
            }
            $segment->fill(['ended_at' => $at, 'end_photo' => $details['check_out_photo'] ?? null])->save();
            $record->update(['note' => self::note($record, $details['note'] ?? null), 'check_out_at' => $at, 'status' => 'checked_out'] + $details);
        });
    }

    /** Replaces the spells of one day with the times an admin typed: [['id' => 5, 'start' => '07:30', 'end' => '16:30'], ...]. */
    public static function setDay(int $employeeId, string $date, array $times): void
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['times' => $message]);
        $spells = collect($times)->filter(fn ($t) => ($t['start'] ?? null) || ($t['end'] ?? null))->sortBy('start')->values();
        $previous = null;
        foreach ($spells as $i => $t) {
            if (empty($t['start'])) {
                $fail('กรอกเวลาเริ่มของทุกช่วง');
            }
            if (empty($t['end']) && $i < $spells->count() - 1) {
                $fail('มีได้เฉพาะช่วงสุดท้ายที่ยังไม่ออกงาน');
            }
            if (! empty($t['end']) && $t['end'] <= $t['start']) {
                $fail('เวลาออกต้องหลังเวลาเข้า');
            }
            if ($previous && $t['start'] < $previous) {
                $fail('ช่วงเวลาทับกัน');
            }
            if (Carbon::parse("$date ".($t['end'] ?? null ?: $t['start']))->isFuture()) {
                $fail('เวลานี้ยังมาไม่ถึง');
            }
            $previous = $t['end'] ?? null;
        }
        $kept = WorkSegment::where('employee_id', $employeeId)->whereDate('work_date', $date)->get()->keyBy('id');
        $record = AttendanceRecord::where('employee_id', $employeeId)->whereDate('work_date', $date)->first();
        foreach ($spells as $t) {
            $segment = isset($t['id']) ? $kept->pull((int) $t['id']) : null;
            if (isset($t['id']) && ! $segment) {
                $fail('ช่วงเวลามีการเปลี่ยนแปลง กรุณาเปิดหน้านี้ใหม่');
            }
            $segment ??= new WorkSegment(['employee_id' => $employeeId, 'work_date' => $date, 'work_order_id' => $record?->work_order_id]);
            // Missing input preserves the old link. Explicitly clearing the selection removes it.
            if (array_key_exists('work_order_id', $t)) {
                $job = $t['work_order_id'] === null ? null : (int) $t['work_order_id'];
                if ($job && $segment->work_order_id != $job && ! WorkOrder::whereKey($job)->whereNotIn('status', ['completed', 'cancelled'])->lockForUpdate()->exists()) {
                    $fail('เลือกใบงานที่ยังเปิดอยู่');
                }
                $segment->work_order_id = $job;
            }
            $segment->fill(['started_at' => "$date {$t['start']}", 'ended_at' => empty($t['end']) ? null : "$date {$t['end']}"])->save();
        }
        $kept->each->delete();
        if ($spells->isEmpty()) {
            $record?->update(['check_in_at' => null, 'check_out_at' => null, 'is_late' => false, 'late_minutes' => 0]);
            self::syncLateWarnings($employeeId, $date);

            return;
        }
        $end = $spells->last()['end'] ?? null;
        ($record ?? new AttendanceRecord(['employee_id' => $employeeId, 'work_date' => $date]))->fill([
            'check_in_at' => "$date {$spells->first()['start']}", 'check_out_at' => $end ? "$date $end" : null, 'status' => 'manual_adjusted',
        ])->save();
    }

    private static function note(AttendanceRecord $record, ?string $more): ?string
    {
        return trim($record->note."\n".$more) ?: null;
    }

    /** Late is measured from the owner's start time. A day stopped by rain or by the site is nobody's fault. */
    public static function syncLate(AttendanceRecord $record): void
    {
        $date = $record->work_date->toDateString();
        $excused = DailyWorkSummary::where('employee_id', $record->employee_id)->whereDate('work_date', $date)->whereIn('day_status', ['weather_stop', 'site_issue', 'leave'])->exists();
        $minutes = max(0, WorkRules::minutes($record->check_in_at->format('H:i')) - (new WorkRules)->start);
        $record->update(['is_late' => ! $excused && $minutes > 0, 'late_minutes' => $excused ? 0 : $minutes]);
        self::syncLateWarnings($record->employee_id, $date);
    }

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
