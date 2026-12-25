<?php

namespace App\Support;

use App\Models\{AdvancePayment, AttendanceRecord, CompanyHoliday, DailyWorkSummary, Employee, PayrollItem, PayrollPeriod, StaffWarning, WorkSegment};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The only place that turns clock times into hours and money. Every page and the CSV read from here. */
class Payroll
{
    public const KINDS = ['regular', 'overtime', 'holiday', 'holiday_overtime'];

    private const DAY = 480; // A day's wage is for eight hours.
    private const STEP = 15;

    /** Minutes per employee and day: [employee_id => ['2026-12-01' => ['regular' => 480, ..., 'total', 'waiting', 'open']]]. */
    public static function days($from, $to, ?int $employeeId = null): array
    {
        $rules = new WorkRules;
        $in = fn ($model) => $model::whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))->get();
        $key = fn ($row) => $row->employee_id.'|'.$row->work_date->toDateString();
        $segments = $in(WorkSegment::class)->groupBy($key);
        $summaries = $in(DailyWorkSummary::class)->keyBy($key);
        $holidays = CompanyHoliday::where('is_active', true)->whereIn('type', ['public_holiday', 'company_holiday'])
            ->whereDate('holiday_date', '>=', $from)->whereDate('holiday_date', '<=', $to)->get()->map(fn ($h) => $h->holiday_date->toDateString())->flip();
        $days = [];
        foreach ($segments->keys()->merge($summaries->keys())->unique() as $id) {
            [$employee, $date] = explode('|', $id);
            $days[$employee][$date] = isset($segments[$id])
                ? self::fromClock($segments[$id], (int) ($summaries[$id]->overtime_minutes ?? 0), isset($holidays[$date]), $rules)
                : self::day(['regular' => (int) round((float) $summaries[$id]->work_unit * self::DAY)]);
        }

        return $days;
    }

    private static function day(array $minutes, int $waiting = 0, bool $open = false): array
    {
        $day = array_merge(array_fill_keys(self::KINDS, 0), $minutes);

        return $day + ['total' => array_sum($day), 'waiting' => $waiting, 'open' => $open];
    }

    private static function fromClock(Collection $segments, int $approved, bool $holiday, WorkRules $rules): array
    {
        // Starts round down and ends round up, both in the worker's favour. Spells that then touch are joined, never counted twice.
        $spells = $segments->whereNotNull('ended_at')->filter(fn ($s) => $s->ended_at->gt($s->started_at))->map(fn ($s) => [
            max($rules->start, intdiv(WorkRules::minutes($s->started_at->format('H:i')), self::STEP) * self::STEP),
            intdiv(WorkRules::minutes($s->ended_at->format('H:i')) + self::STEP - 1, self::STEP) * self::STEP,
        ])->filter(fn ($s) => $s[1] > $s[0])->sort()->values();
        $joined = [];
        foreach ($spells as [$from, $to]) {
            $last = count($joined) - 1;
            if ($last >= 0 && $from <= $joined[$last][1]) {
                $joined[$last][1] = max($joined[$last][1], $to);
            } else {
                $joined[] = [$from, $to];
            }
        }
        $inside = fn (int $a, int $b) => array_sum(array_map(fn ($s) => max(0, min($s[1], $b) - max($s[0], $a)), $joined));
        $regular = $inside($rules->start, $rules->end) - $inside(max($rules->breakStart, $rules->start), min($rules->breakEnd, $rules->end));
        $after = $inside($rules->end, 24 * 60);
        $overtime = min($after, $approved);

        return self::day($holiday ? ['holiday' => $regular, 'holiday_overtime' => $overtime] : ['regular' => $regular, 'overtime' => $overtime],
            $after - $overtime, $segments->contains('ended_at', null));
    }

    /** Adds up one employee's days: minutes of each kind, total, waiting and gross pay in baht. */
    public static function totals(Employee $employee, array $days): array
    {
        $rates = (new WorkRules)->rates;
        $sum = array_fill_keys([...self::KINDS, 'total', 'waiting'], 0);
        $parts = array_fill_keys(self::KINDS, 0);
        foreach ($days as $date => $day) {
            foreach ($sum as $kind => $minutes) {
                $sum[$kind] = $minutes + $day[$kind];
            }
            $satang = (int) round((float) $employee->wageOn($date) * 100);
            foreach (self::KINDS as $kind) {
                $parts[$kind] += $satang * $day[$kind] * $rates[$kind];
            }
        }
        // Whole numbers all the way; the last fraction of a satang goes to the worker.
        $sum['gross'] = array_sum(array_map(fn ($part) => intdiv($part + self::DAY * 100 - 1, self::DAY * 100), $parts)) / 100;

        return $sum;
    }

    /** Works out a draft period again. A period that is no longer a draft keeps the figures it has. */
    public static function refresh(PayrollPeriod $period): void
    {
        DB::transaction(function () use ($period) {
            $locked = PayrollPeriod::lockForUpdate()->findOrFail($period->id);
            if ($locked->status === 'draft') {
                self::calculate($locked);
            }
        });
    }

    private static function calculate(PayrollPeriod $period): void
    {
        [$from, $to] = [$period->start_date->toDateString(), $period->end_date->toDateString()];
        $days = self::days($from, $to);
        $within = fn ($model, $column) => $model::whereDate($column, '>=', $from)->whereDate($column, '<=', $to);
        $late = $within(AttendanceRecord::class, 'work_date')->where('is_late', true)->get()->countBy('employee_id');
        $warnings = $within(StaffWarning::class, 'warning_date')->get()->countBy('employee_id');
        $advances = $within(AdvancePayment::class, 'request_date')->whereIn('status', ['approved', 'paid'])->get()->groupBy('employee_id')->map->sum('amount');
        foreach (Employee::with('wages')->where('is_active', true)->get() as $employee) {
            $t = self::totals($employee, $days[$employee->id] ?? []);
            $advance = (float) ($advances[$employee->id] ?? 0);
            PayrollItem::updateOrCreate(['payroll_period_id' => $period->id, 'employee_id' => $employee->id], [
                'daily_wage' => $employee->wageOn($to), 'work_units' => round($t['total'] / self::DAY, 2),
                'regular_minutes' => $t['regular'], 'overtime_minutes' => $t['overtime'], 'holiday_minutes' => $t['holiday'], 'holiday_overtime_minutes' => $t['holiday_overtime'],
                'gross_amount' => $t['gross'], 'bonus_amount' => 0, 'deduction_amount' => 0, 'advance_amount' => $advance, 'net_amount' => round($t['gross'] - $advance, 2),
                'late_count' => $late[$employee->id] ?? 0, 'warning_count' => $warnings[$employee->id] ?? 0,
            ]);
        }
    }

    /** Hours worked, for the reports. */
    public static function hoursByEmployee($from, $to): array
    {
        return array_map(fn ($days) => round(array_sum(array_column($days, 'total')) / 60, 2), self::days($from, $to));
    }

    public static function hours(int $minutes): string
    {
        return number_format($minutes / 60, 2);
    }
}
