<?php

namespace App\Support;

use App\Models\{AdvancePayment, AttendanceRecord, CompanyHoliday, DailyWorkSummary, Employee, PayrollAdjustment, PayrollItem, PayrollPeriod, StaffWarning, WorkOrder, WorkOrderExpense, WorkSegment};
use Illuminate\Support\{Arr, Carbon, Collection};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The only place that turns clock times into hours and money. Every page and the CSV read from here. */
class Payroll
{
    public const KINDS = ['regular', 'overtime', 'holiday', 'holiday_overtime'];

    private const DAY = 480; // A day's wage is for eight hours.
    private const STEP = 15;

    /** Minutes per employee and day: [employee_id => ['2026-12-01' => ['regular' => 480, ..., 'total', 'waiting', 'open', 'jobs' => [work_order_id => paid minutes, 0 => with no job]]]]. */
    public static function days($from, $to, ?int $employeeId = null): array
    {
        $in = fn ($model) => $model::whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))->get();

        return self::calculateDays($in(WorkSegment::class), $in(DailyWorkSummary::class));
    }

    private static function calculateDays(Collection $segments, Collection $summaries): array
    {
        if ($segments->isEmpty() && $summaries->isEmpty()) {
            return [];
        }
        $rules = new WorkRules;
        $key = fn ($row) => $row->employee_id.'|'.$row->work_date->toDateString();
        $segments = $segments->groupBy($key);
        $summaries = $summaries->keyBy($key);
        $dates = $segments->keys()->merge($summaries->keys())->unique();
        $workDates = $dates->map(fn ($pair) => explode('|', $pair)[1])->all();
        $holidays = CompanyHoliday::where('is_active', true)->whereIn('type', ['public_holiday', 'company_holiday'])
            ->whereDate('holiday_date', '>=', min($workDates))->whereDate('holiday_date', '<=', max($workDates))
            ->get()->map(fn ($h) => $h->holiday_date->toDateString())->flip();
        $days = [];
        foreach ($dates as $id) {
            [$employee, $date] = explode('|', $id);
            $days[$employee][$date] = isset($segments[$id])
                ? self::fromClock($segments[$id], (int) ($summaries[$id]->overtime_minutes ?? 0), isset($holidays[$date]), $rules)
                : self::day(['regular' => (int) round((float) $summaries[$id]->work_unit * self::DAY)]);
        }

        return $days;
    }

    private static function day(array $minutes, int $waiting = 0, bool $open = false, ?array $jobs = null): array
    {
        $day = array_merge(array_fill_keys(self::KINDS, 0), $minutes);

        return $day + ['total' => array_sum($day), 'waiting' => $waiting, 'open' => $open, 'jobs' => $jobs ?? [array_sum($day)]];
    }

    private static function fromClock(Collection $segments, int $approved, bool $holiday, WorkRules $rules): array
    {
        // Starts round down and ends round up, both in the worker's favour. Where spells then overlap, the earlier one keeps the time, so it is never counted twice.
        $spells = $segments->whereNotNull('ended_at')->filter(fn ($s) => $s->ended_at->gt($s->started_at))->map(fn ($s) => [
            max($rules->start, intdiv(WorkRules::minutes($s->started_at->format('H:i')), self::STEP) * self::STEP),
            intdiv(WorkRules::minutes($s->ended_at->format('H:i')) + self::STEP - 1, self::STEP) * self::STEP,
            (int) $s->work_order_id,
        ])->filter(fn ($s) => $s[1] > $s[0])->sort()->values();
        $regular = $after = $overtime = $done = 0;
        $jobs = $jobOvertime = [];
        foreach ($spells as [$from, $to, $job]) {
            $inside = fn (int $a, int $b) => max(0, min($to, $b) - max($from, $done, $a));
            $normal = $inside($rules->start, $rules->end) - $inside(max($rules->breakStart, $rules->start), min($rules->breakEnd, $rules->end));
            $late = $inside($rules->end, 24 * 60);
            $paid = min($late, $approved - $overtime); // Approved overtime goes to the earliest minutes.
            $regular += $normal;
            $after += $late;
            $overtime += $paid;
            $jobs[$job] = ($jobs[$job] ?? 0) + $normal + $paid;
            if ($paid) {
                $jobOvertime[$job] = ($jobOvertime[$job] ?? 0) + $paid;
            }
            $done = max($done, $to);
        }

        return self::day($holiday ? ['holiday' => $regular, 'holiday_overtime' => $overtime] : ['regular' => $regular, 'overtime' => $overtime],
            $after - $overtime, $segments->contains('ended_at', null), $jobs) + ['jobOvertime' => $jobOvertime];
    }

    /** Adds up one employee's days: minutes of each kind, total, waiting and gross pay in baht. */
    public static function totals(Employee $employee, array $days, ?WorkRules $rules = null): array
    {
        $rates = ($rules ?? new WorkRules)->rates;
        $sum = array_fill_keys([...self::KINDS, 'total', 'waiting'], 0);
        $parts = array_fill_keys(self::KINDS, 0);
        foreach ($days as $date => $day) {
            foreach ($sum as $kind => $minutes) {
                $sum[$kind] = $minutes + $day[$kind];
            }
            foreach (self::amounts($employee, $date, $day, $rates) as $kind => $amount) {
                $parts[$kind] += $amount;
            }
        }
        $sum['gross'] = array_sum(self::satangByKind($parts)) / 100;

        return $sum;
    }

    private static function amounts(Employee $employee, string $date, array $day, array $rates): array
    {
        $wage = (int) round((float) $employee->wageOn($date) * 100);
        $parts = [];
        foreach (self::KINDS as $kind) {
            $parts[$kind] = $wage * $day[$kind] * $rates[$kind];
        }

        return $parts;
    }

    // Whole numbers all the way; the last fraction of a satang goes to the worker.
    private static function satangByKind(array $parts): array
    {
        return array_map(fn ($part) => intdiv($part + self::DAY * 100 - 1, self::DAY * 100), $parts);
    }

    /**
     * Labour of each job in baht: [work_order_id => 187.5, 0 => with no job]. Takes what days() gives.
     * Share each rate separately. The last job of that kind gets the remaining satang.
     */
    public static function labour(array $days): array
    {
        $rules = new WorkRules;
        $satang = [];
        foreach (Employee::with('wages')->findMany(array_keys($days)) as $employee) {
            foreach ($days[$employee->id] as $date => $day) {
                $parts = self::amounts($employee, $date, $day, $rules->rates);
                foreach (self::satangByKind($parts) as $kind => $pay) {
                    $left = $day[$kind];
                    if (! $left) {
                        continue;
                    }
                    foreach ($day['jobs'] as $job => $total) {
                        $ot = $day['jobOvertime'][$job] ?? 0;
                        $minutes = in_array($kind, ['overtime', 'holiday_overtime']) ? $ot : $total - $ot;
                        if (! $minutes) {
                            continue;
                        }
                        $share = intdiv($pay * $minutes, $left);
                        $satang[$job] = ($satang[$job] ?? 0) + $share;
                        $pay -= $share;
                        $left -= $minutes;
                    }
                }
            }
        }

        return array_map(fn ($s) => $s / 100, $satang);
    }

    /**
     * What to show for each of these jobs: [id => ['labour', 'material', 'other', 'profit', 'note']]. A job nobody clocked in on keeps the labour typed before.
     * 'material' is null until one is entered; 'profit' is then only what is left before material and must not be called profit.
     */
    public static function profits(iterable $orders): array
    {
        $orders = collect($orders);
        // A different job (or no job) can use up the first approved OT minutes of the same day.
        // Select employee/date pairs first, then bring back every segment on each of those days once.
        $clock = WorkSegment::whereIn('work_order_id', $orders->pluck('id'));
        $clocked = (clone $clock)->distinct()->pluck('work_order_id')->flip();
        $labour = [];
        if ($clocked->isNotEmpty()) {
            $pairs = $clock->select('employee_id', 'work_date')->distinct();
            $onDays = fn ($model) => $model::joinSub($pairs, 'worked', function ($join) use ($model) {
                $table = (new $model)->getTable();
                $join->on("$table.employee_id", '=', 'worked.employee_id')->on("$table.work_date", '=', 'worked.work_date');
            })->select((new $model)->getTable().'.*')->get();
            $labour = self::labour(self::calculateDays($onDays(WorkSegment::class), $onDays(DailyWorkSummary::class)));
        }

        $spent = WorkOrderExpense::active()->whereIn('work_order_id', $orders->pluck('id'))->selectRaw('work_order_id, kind, sum(amount) as total')
            ->groupBy('work_order_id', 'kind')->get()->groupBy('work_order_id')->map(fn ($rows) => $rows->pluck('total', 'kind')->map(fn ($t) => round((float) $t, 2)));

        return $orders->mapWithKeys(function (WorkOrder $order) use ($clocked, $labour, $spent) {
            $typed = ! isset($clocked[$order->id]);
            $amount = $typed ? (float) $order->labor_cost : ($labour[$order->id] ?? 0.0);

            [$material, $other] = [$spent[$order->id]['material'] ?? null, $spent[$order->id]['other'] ?? 0.0];

            return [$order->id => ['labour' => $amount, 'material' => $material, 'other' => $other, 'profit' => $order->profitAmount($amount, $material + $other), 'note' => ! $typed ? null : ($amount > 0 ? 'กรอกเอง' : 'ยังไม่มีการลงเวลา')]];
        })->all();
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

    /** draft -> confirmed -> paid. Returns false when the period had already got there, so pressing twice does nothing. */
    public static function advance(PayrollPeriod $period, string $to, ?string $reviewed = null): bool
    {
        return DB::transaction(function () use ($period, $to, $reviewed) {
            $period = PayrollPeriod::lockForUpdate()->findOrFail($period->id);
            if ($period->status === $to || $period->status === 'paid') {
                return false;
            }
            if ($to === 'paid' && $period->status !== 'confirmed') {
                self::refuse('period', 'ต้องยืนยันงวดก่อนจึงจะบันทึกว่าจ่ายแล้วได้');
            }
            if ($to === 'confirmed') {
                if ($period->end_date->isFuture()) {
                    self::refuse('period', 'งวดนี้ยังไม่ถึงวันสุดท้าย จึงยังยืนยันไม่ได้');
                }
                $pending = self::pending($period);
                if ($pending['open']) {
                    self::refuse('period', 'ยังไม่ได้ลงเวลาออก: '.implode(' · ', array_map(fn ($o) => "{$o['name']} ({$o['date']})", $pending['open'])));
                }
                if ($pending['key'] && $pending['key'] !== $reviewed) {
                    self::refuse('reviewed', $reviewed ? 'รายการค้างเปลี่ยนไปหลังเปิดหน้านี้ กรุณาตรวจใหม่แล้วติ๊กอีกครั้ง' : 'มีรายการค้าง กรุณาตรวจแล้วติ๊ก "ตรวจแล้ว ยืนยันต่อ" ก่อนยืนยันงวด');
                }
                self::calculate($period);
            }
            $old = $period->only('status', 'paid_at');
            $period->update(['status' => $to] + ($to === 'paid' ? ['paid_at' => now()] : []));
            AuditTrail::log($to, 'payroll', $period, $old, $period->only('status', 'paid_at') + ['net_total' => $period->items()->sum('net_amount')], $to === 'paid' ? 'บันทึกจ่ายค่าแรง' : 'ยืนยันงวด');

            return true;
        });
    }

    /**
     * What is left to look at before a draft is confirmed. 'open' stops it. The rest needs a tick,
     * and 'key' names exactly this list, so a tick given for an older list does not count.
     */
    public static function pending(PayrollPeriod $period): array
    {
        [$from, $to] = [$period->start_date->toDateString(), $period->end_date->toDateString()];
        $names = Employee::pluck('name', 'id');
        $list = ['open' => [], 'overtime' => [], 'advances' => [], 'last_day' => $period->end_date->isToday()];
        foreach (self::days($from, $to) as $id => $days) {
            ksort($days);
            foreach ($days as $date => $day) {
                $row = ['name' => $names[$id] ?? '-', 'day' => $date, 'date' => Carbon::parse($date)->format('d/m/Y'), 'minutes' => $day['waiting']];
                if ($day['open']) {
                    $list['open'][] = $row;
                }
                if ($day['waiting']) {
                    $list['overtime'][] = $row;
                }
            }
        }
        foreach (AdvancePayment::where('status', 'pending')->whereDate('request_date', '>=', $from)->whereDate('request_date', '<=', $to)->orderBy('request_date')->orderBy('id')->get() as $a) {
            $list['advances'][] = ['id' => $a->id, 'name' => $names[$a->employee_id] ?? '-', 'date' => $a->request_date->format('d/m/Y'), 'amount' => $a->amount];
        }
        $waiting = [$list['overtime'], $list['advances'], $list['last_day']];

        return $list + ['key' => array_filter($waiting) ? sha1(json_encode($waiting)) : null];
    }

    /** The period that a correction made now would be paid with. Only looks; adjust() creates it when needed. */
    public static function nextOpen(PayrollPeriod $source): PayrollPeriod
    {
        $period = $source;
        do {
            $day = $period->end_date->copy()->addDay();
            $period = PayrollPeriod::whereDate('start_date', '<=', $day)->whereDate('end_date', '>=', $day)->first() ?? new PayrollPeriod(self::half($day));
        } while ($period->status !== 'draft');

        return $period;
    }

    /** The half month that holds a day. */
    private static function half(Carbon $day): array
    {
        [$from, $to] = $day->day <= 15 ? [1, 15] : [16, $day->daysInMonth];

        return ['name' => "รอบจ่าย $from-$to ".$day->format('m/Y'), 'start_date' => $day->copy()->day($from)->toDateString(), 'end_date' => $day->copy()->day($to)->toDateString(), 'status' => 'draft'];
    }

    /** Stops a change dated inside a period whose figures are locked. With $to null, every later day counts too. Call it in a transaction, before other locks. */
    public static function assertOpen(string $from, ?string $to, string $field = 'work_date'): void
    {
        $locked = PayrollPeriod::whereDate('end_date', '>=', $from)->when($to, fn ($q) => $q->whereDate('start_date', '<=', $to))
            ->lockForUpdate()->get()->where('status', '!=', 'draft')->sortBy('end_date')->last();
        if ($locked) {
            self::refuse($field, "งวด {$locked->start_date->format('d/m/Y')}–{$locked->end_date->format('d/m/Y')} ยืนยันแล้ว แก้ย้อนหลังไม่ได้ ให้ใช้รายการปรับยอดในงวดถัดไป");
        }
    }

    private static function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    /** Corrects a locked period in the next open one. The same request key is saved only once. */
    public static function adjust(PayrollPeriod $source, array $data): PayrollAdjustment
    {
        return DB::transaction(function () use ($source, $data) {
            $source = PayrollPeriod::lockForUpdate()->findOrFail($source->id);
            if ($source->status === 'draft') {
                self::refuse('period', 'งวดนี้ยังเป็นร่าง แก้เวลาทำงานได้เลย ไม่ต้องใช้รายการปรับยอด');
            }
            if ($done = PayrollAdjustment::where('request_key', $data['request_key'])->first()) {
                return $done;
            }
            $target = self::nextOpen($source);
            $target->exists ? $target = PayrollPeriod::lockForUpdate()->findOrFail($target->id) : $target->save();
            if ($target->status !== 'draft' || $target->start_date->toDateString() !== $data['target_start']) {
                self::refuse('target_start', 'งวดที่จะรวมยอดเปลี่ยนไปแล้ว กรุณาดูชื่องวดใหม่แล้วบันทึกอีกครั้ง');
            }
            $adjustment = PayrollAdjustment::create(Arr::except($data, 'target_start') + ['payroll_period_id' => $target->id, 'source_period_id' => $source->id, 'created_by' => auth()->id()]);
            AuditTrail::log('create', 'payroll_adjustments', $adjustment, [], $adjustment->toArray(), 'ปรับยอดค่าแรง');

            return $adjustment;
        });
    }

    /** Makes sure that both halves of a month exist. */
    public static function ensurePeriods(Carbon $month): void
    {
        foreach ([1, 16] as $day) {
            $half = self::half($month->copy()->day($day));
            if (! PayrollPeriod::whereDate('start_date', $half['start_date'])->exists()) {
                PayrollPeriod::create($half);
            }
        }
    }

    private static function calculate(PayrollPeriod $period): void
    {
        [$from, $to] = [$period->start_date->toDateString(), $period->end_date->toDateString()];
        $days = self::days($from, $to);
        $within = fn ($model, $column) => $model::whereDate($column, '>=', $from)->whereDate($column, '<=', $to);
        $late = $within(AttendanceRecord::class, 'work_date')->where('is_late', true)->get()->countBy('employee_id');
        $warnings = $within(StaffWarning::class, 'warning_date')->get()->countBy('employee_id');
        $advances = $within(AdvancePayment::class, 'request_date')->whereIn('status', ['approved', 'paid'])->get()->groupBy('employee_id')->map->sum('amount');
        $adjustments = PayrollAdjustment::where('payroll_period_id', $period->id)->get()->groupBy('employee_id')->map->sum('amount');
        // Leaving does not cancel pay: anyone with hours, an advance or a correction stays in.
        $employees = Employee::with('wages')->activeOr([...array_keys($days), ...$advances->keys(), ...$adjustments->keys()])->get();
        PayrollItem::where('payroll_period_id', $period->id)->whereNotIn('employee_id', $employees->modelKeys())->delete();
        foreach ($employees as $employee) {
            $t = self::totals($employee, $days[$employee->id] ?? []);
            $advance = (float) ($advances[$employee->id] ?? 0);
            $adjustment = (float) ($adjustments[$employee->id] ?? 0);
            PayrollItem::updateOrCreate(['payroll_period_id' => $period->id, 'employee_id' => $employee->id], [
                'daily_wage' => $employee->wageOn($to), 'work_units' => round($t['total'] / self::DAY, 2),
                'regular_minutes' => $t['regular'], 'overtime_minutes' => $t['overtime'], 'holiday_minutes' => $t['holiday'], 'holiday_overtime_minutes' => $t['holiday_overtime'],
                'gross_amount' => $t['gross'], 'bonus_amount' => 0, 'deduction_amount' => 0, 'adjustment_amount' => $adjustment, 'advance_amount' => $advance, 'net_amount' => round($t['gross'] + $adjustment - $advance, 2),
                'late_count' => $late[$employee->id] ?? 0, 'warning_count' => $warnings[$employee->id] ?? 0,
            ]);
        }
    }

    /** Hours worked, for the reports. */
    public static function hoursByEmployee($from, $to): array
    {
        return self::hoursOf(self::days($from, $to));
    }

    /** The same hours, for a page that already has the days. */
    public static function hoursOf(array $days): array
    {
        return array_map(fn ($d) => round(array_sum(array_column($d, 'total')) / 60, 2), $days);
    }

    public static function hours(int $minutes): string
    {
        return number_format($minutes / 60, 2);
    }
}
