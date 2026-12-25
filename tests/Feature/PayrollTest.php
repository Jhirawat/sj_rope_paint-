<?php

namespace Tests\Feature;

use App\Models\{AttendanceRecord, DailyWorkSummary, Employee, PayrollItem, PayrollPeriod, StaffWarning, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollTest extends TestCase
{
    use RefreshDatabase;

    private ?User $admin = null;

    private function admin(): User
    {
        return $this->admin ??= User::create(['name' => 'แอดมินตัวอย่าง', 'email' => 'admin@example.test', 'password' => 'not-a-real-password', 'role' => 'admin', 'is_active' => true]);
    }

    private function worker(string $name = 'ช่างตัวอย่าง', float $wage = 500): Employee
    {
        $user = User::create(['name' => $name, 'email' => md5($name).'@example.test', 'password' => 'not-a-real-password', 'role' => 'staff', 'is_active' => true]);

        return Employee::create(['user_id' => $user->id, 'name' => $name, 'nickname' => $name, 'daily_wage' => $wage, 'is_active' => true]);
    }

    private function period(string $status = 'draft'): PayrollPeriod
    {
        return PayrollPeriod::create(['name' => 'งวดตัวอย่าง', 'start_date' => '2026-12-01', 'end_date' => '2026-12-15', 'status' => $status]);
    }

    /** The worker clocks in and out on their own phone. */
    private function clock(Employee $worker, string $date, string $in, string $out): void
    {
        $this->actingAs($worker->user);
        $this->travelTo("$date $in");
        $this->post('/staff/check-in', ['photo' => \Illuminate\Http\UploadedFile::fake()->image('p.jpg', 10, 10)])->assertSessionHasNoErrors();
        $this->travelTo("$date $out");
        $this->post('/staff/check-out')->assertSessionHasNoErrors();
    }

    /** A day kept the old way: only a share of a day, no hours. */
    private function oldDay(Employee $worker, string $date, float $unit = 1): void
    {
        DailyWorkSummary::create(['employee_id' => $worker->id, 'work_date' => $date, 'work_unit' => $unit, 'day_status' => 'full_day']);
    }

    /** Opens the pay page as an admin and returns the worker's line. */
    private function line(PayrollPeriod $period, Employee $worker): ?PayrollItem
    {
        $this->actingAs($this->admin())->get("/admin/payroll/{$period->id}")->assertOk();

        return PayrollItem::where('payroll_period_id', $period->id)->where('employee_id', $worker->id)->first();
    }

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Storage::fake('local');
    }

    public function test_being_late_three_times_gives_a_warning_and_takes_no_money(): void
    {
        $worker = $this->worker();
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $date) {
            $this->clock($worker, $date, '07:40', '16:30');
            $this->oldDay($worker, $date);
        }
        $this->clock($worker, '2026-12-04', '07:30', '16:30');
        $this->oldDay($worker, '2026-12-04');

        $line = $this->line($this->period(), $worker);
        $this->assertSame(3, $line->late_count);
        $this->assertSame(1, $line->warning_count);
        $this->assertEquals([0, 2000], [$line->deduction_amount, $line->net_amount]);
        $this->assertEquals(0, StaffWarning::sole()->deduction_units);
    }

    public function test_a_deduction_written_on_an_old_warning_is_not_used(): void
    {
        $worker = $this->worker();
        $this->oldDay($worker, '2026-12-01');
        StaffWarning::create(['employee_id' => $worker->id, 'warning_date' => '2026-12-01', 'warning_type' => 'late_3_times', 'title' => 'เดิม', 'deduction_units' => 1]);
        $this->assertEquals(500, $this->line($this->period(), $worker)->net_amount);
    }
}
