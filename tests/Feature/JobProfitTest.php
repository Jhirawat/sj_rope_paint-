<?php

namespace Tests\Feature;

use App\Models\{CompanyHoliday, DailyWorkSummary, Employee, User, WorkOrder, WorkSegment};
use App\Support\Payroll;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JobProfitTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-12-02';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 12:00');
        $this->admin = User::create(['name' => 'แอดมินตัวอย่าง', 'email' => 'admin@example.test', 'password' => 'not-a-real-password', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->admin);
    }

    private function worker(float $wage = 500, string $name = 'ช่างตัวอย่าง'): Employee
    {
        return Employee::create(['name' => $name, 'nickname' => $name, 'daily_wage' => $wage, 'is_active' => true]);
    }

    private function job(string $no, array $more = []): WorkOrder
    {
        $job = WorkOrder::create($more + ['work_order_no' => $no, 'customer_name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000', 'income_amount' => 10000, 'status' => 'working']);
        $job->expenses()->createMany([['kind' => 'material', 'detail' => 'สี', 'amount' => 2000, 'spent_on' => self::DAY], ['kind' => 'other', 'detail' => 'ค่าเดินทาง', 'amount' => 500, 'spent_on' => self::DAY]]);

        return $job;
    }

    /** An admin clocks the worker in on a job, or on no job, and out again. */
    private function clock(Employee $worker, ?WorkOrder $job, string $in, string $out, string $date = self::DAY): void
    {
        $this->post('/admin/attendance/check-in', ['employee_id' => $worker->id, 'work_order_id' => $job?->id, 'work_date' => $date, 'check_in_time' => $in, 'morning_location_type' => 'site'])->assertSessionHasNoErrors();
        $record = $worker->attendanceRecords()->whereDate('work_date', $date)->sole();
        $this->post("/admin/attendance/{$record->id}/check-out", ['check_out_time' => $out])->assertSessionHasNoErrors();
    }

    private function approveOvertime(Employee $worker): void
    {
        $this->post('/admin/attendance/summary', ['employee_id' => $worker->id, 'work_date' => self::DAY, 'day_status' => 'full_day', 'approve_overtime' => '1'])->assertSessionHasNoErrors();
    }

    /** The job's own page and its line in the owner's report show the same labour and profit. */
    private function assertJob(WorkOrder $job, string $labour, string $profit): void
    {
        $this->get("/admin/work-orders/{$job->id}")->assertOk()->assertSeeInOrder(['กำไรประมาณ', '10,000.00', $labour, '2,000.00', '500.00', $profit]);
        $this->get('/admin/owner-reports?month=2026-12')->assertOk()->assertSeeInOrder([$job->work_order_no, '10,000.00', $labour, '2,000.00', '500.00', $profit]);
    }

    public function test_two_jobs_in_one_day_share_that_days_pay_by_minutes(): void
    {
        $worker = $this->worker();
        [$a, $b] = [$this->job('SJW-A'), $this->job('SJW-B')];
        $this->clock($worker, $a, '07:30', '10:30'); // 180 of 480 minutes
        $this->clock($worker, $b, '10:30', '16:30'); // 300 after the lunch hour
        $this->assertJob($a, '187.50', '7,312.50');
        $this->assertJob($b, '312.50', '7,187.50');
    }

    public function test_the_shares_of_a_day_always_add_up_to_its_pay(): void
    {
        $jobs = [$this->job('SJW-A'), $this->job('SJW-B'), null];
        foreach ([333.33, 360, 361.01, 487.77, 500, 550.55, 0.01] as $i => $wage) {
            $worker = $this->worker($wage, "ช่าง $i");
            $this->clock($worker, $jobs[0], '07:30', '09:20'); // Rounding makes these spells overlap.
            $this->clock($worker, $jobs[1], '09:21', '11:05');
            $this->clock($worker, $jobs[2], '11:06', '13:50');
            $this->clock($worker, $jobs[0], '13:51', '18:10');
            $this->approveOvertime($worker);
            $days = Payroll::days(self::DAY, self::DAY, $worker->id);
            $day = $days[$worker->id][self::DAY];
            $this->assertSame($day['total'], array_sum($day['jobs']));
            $satang = fn (float $baht) => (int) round($baht * 100);
            $this->assertSame($satang(Payroll::totals($worker, [self::DAY => $day])['gross']), array_sum(array_map($satang, Payroll::labour($days))), "wage $wage");
        }
    }

    public function test_overtime_counts_only_after_approval(): void
    {
        $worker = $this->worker();
        [$a, $b] = [$this->job('SJW-A'), $this->job('SJW-B')];
        $this->clock($worker, $a, '07:30', '16:30');
        $this->clock($worker, $b, '16:30', '18:30');
        $this->assertJob($a, '500.00', '7,000.00');
        $this->assertJob($b, '0.00', '7,500.00');
        $this->approveOvertime($worker);
        $this->assertJob($a, '500.00', '7,000.00');
        $this->assertJob($b, '187.50', '7,312.50');
    }

    public function test_holiday_pay_and_approved_ot_follow_their_own_jobs_to_the_satang(): void
    {
        CompanyHoliday::create(['holiday_date' => self::DAY, 'title_th' => 'หยุด', 'type' => 'company_holiday', 'is_active' => true]);
        $worker = $this->worker(333.33);
        [$a, $b] = [$this->job('SJW-A'), $this->job('SJW-B')];
        $this->clock($worker, $a, '07:30', '16:30');
        $this->clock($worker, $b, '16:30', '17:00');
        $this->clock($worker, null, '17:00', '17:30');
        DailyWorkSummary::create(['employee_id' => $worker->id, 'work_date' => self::DAY, 'day_status' => 'full_day', 'overtime_minutes' => 45]);
        $days = Payroll::days(self::DAY, self::DAY, $worker->id);
        $wages = Payroll::labour($days);
        $this->assertEquals([$a->id => 666.66, $b->id => 62.50, 0 => 31.25], $wages);
        $this->assertSame(15, $days[$worker->id][self::DAY]['waiting']);
        $this->assertSame((int) round(Payroll::totals($worker, $days[$worker->id])['gross'] * 100),
            array_sum(array_map(fn ($pay) => (int) round($pay * 100), $wages)));
    }

    public function test_a_holiday_uses_the_holiday_rate(): void
    {
        CompanyHoliday::create(['holiday_date' => self::DAY, 'title_th' => 'วันหยุด', 'type' => 'public_holiday', 'is_active' => true]);
        $worker = $this->worker();
        [$a, $b] = [$this->job('SJW-A'), $this->job('SJW-B')];
        $this->clock($worker, $a, '07:30', '10:30');
        $this->clock($worker, $b, '10:30', '16:30');
        $this->assertJob($a, '375.00', '7,125.00');
        $this->assertJob($b, '625.00', '6,875.00');
    }

    public function test_time_with_no_job_is_shown_on_its_own(): void
    {
        $worker = $this->worker();
        $job = $this->job('SJW-A');
        $this->clock($worker, $job, '07:30', '12:00');
        $this->clock($worker, null, '13:00', '16:30');
        $this->clock($worker, null, '07:30', '16:30', '2026-11-30'); // Another month.
        $this->assertJob($job, '281.25', '7,218.75');
        $this->get('/admin/owner-reports?month=2026-12')->assertSeeInOrder(['ไม่ระบุงาน', '218.75']);
        $this->get('/admin/owner-reports?month=2026-11')->assertSeeInOrder(['ไม่ระบุงาน', '500.00']);
    }

    public function test_an_old_job_without_clock_times_keeps_the_typed_labour_and_says_so(): void
    {
        $worker = $this->worker();
        [$old, $new] = [$this->job('SJW-OLD', ['labor_cost' => 1200]), $this->job('SJW-NEW', ['labor_cost' => 999])];
        DailyWorkSummary::create(['employee_id' => $worker->id, 'work_order_id' => $old->id, 'work_date' => '2026-12-01', 'work_unit' => 1, 'day_status' => 'full_day']);
        $this->clock($worker, $new, '07:30', '16:30');
        $this->assertJob($old, '1,200.00', '6,300.00');
        $this->assertJob($new, '500.00', '7,000.00');
        $this->get("/admin/work-orders/{$old->id}")->assertSee('กรอกเอง');
        $this->get("/admin/work-orders/{$new->id}")->assertDontSee('กรอกเอง');
        $this->get('/admin/owner-reports?month=2026-12')->assertSeeInOrder(['SJW-OLD', '1,200.00', 'กรอกเอง']);
    }

    public function test_workers_and_the_printed_job_never_show_labour_or_profit(): void
    {
        $user = User::create(['name' => 'ช่าง', 'email' => 'staff@example.test', 'password' => 'not-a-real-password', 'role' => 'staff', 'is_active' => true]);
        $worker = $this->worker();
        $worker->update(['user_id' => $user->id]);
        $job = $this->job('SJW-A', ['team_members' => 'ช่างตัวอย่าง']);
        $this->clock($worker, $job, '07:30', '10:30');
        $this->assertJob($job, '187.50', '7,312.50');
        $this->get("/admin/work-orders/{$job->id}/print")->assertOk()->assertDontSee('กำไร')->assertDontSee('7,312.50');
        $this->actingAs($user->fresh());
        $this->get('/staff/work-orders')->assertOk()->assertSee('SJW-A')->assertDontSee('กำไร')->assertDontSee('7,312.50');
        foreach (["/admin/work-orders/{$job->id}", '/admin/owner-reports'] as $page) {
            $this->assertNotSame(200, $this->get($page)->getStatusCode());
        }
    }

    public function test_profit_loads_only_the_relevant_employee_dates_but_all_competing_segments_on_them(): void
    {
        $person = $this->worker();
        $other = $this->worker(450, 'ช่างคนอื่น');
        [$a, $b, $c] = [$this->job('AA'), $this->job('BB'), $this->job('CC')];
        $this->clock($person, $a, '07:30', '10:00', '2026-12-01');
        $this->clock($person, $c, '10:00', '12:00', '2026-12-01');
        $this->clock($other, $c, '08:00', '16:00', '2026-12-01');
        $this->clock($person, $c, '08:00', '16:00', '2026-12-02');
        $this->clock($person, null, '16:30', '17:15', '2026-12-03');
        $this->clock($person, $a, '17:15', '18:15', '2026-12-03');
        $this->clock($person, $b, '18:15', '19:00', '2026-12-03');
        DailyWorkSummary::create(['employee_id'=>$person->id, 'work_date'=>'2026-12-03', 'day_status'=>'full_day', 'overtime_minutes'=>120]);
        $all = Payroll::labour(Payroll::days('2026-12-01', '2026-12-03'));
        $loaded = [];
        WorkSegment::retrieved(function ($row) use (&$loaded) {
            $loaded[] = $row->employee_id.'|'.$row->work_date->toDateString();
        });
        $profits = Payroll::profits([$a,$b]);
        $this->assertEquals($all[$a->id], $profits[$a->id]['labour']);
        $this->assertEquals($all[$b->id], $profits[$b->id]['labour']);
        $this->assertSame([$person->id.'|2026-12-01'=>2, $person->id.'|2026-12-03'=>3], array_count_values($loaded));
    }

    public function test_the_report_asks_the_database_no_more_when_there_is_more_work(): void
    {
        $queries = function () {
            \DB::enableQueryLog();
            \DB::flushQueryLog();
            $this->get('/admin/owner-reports?month=2026-12')->assertOk()->assertSee('ไม่ระบุงาน');

            return count(\DB::getQueryLog());
        };
        $this->clock($this->worker(), $this->job('SJW-1'), '07:30', '16:30');
        $few = $queries();
        foreach (range(2, 6) as $i) {
            $this->clock($this->worker(500, "ช่าง $i"), $this->job("SJW-$i"), '07:30', '16:30', "2026-12-0$i");
        }
        $this->assertSame($few, $queries());
    }
}
