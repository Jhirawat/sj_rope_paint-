<?php

namespace Tests\Feature;

use App\Models\{AttendanceRecord, CompanyHoliday, DailyWorkSummary, Employee, PayrollItem, PayrollPeriod, StaffWarning, User};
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

    private function owner(): User
    {
        return User::firstOrCreate(['email' => 'owner@example.test'], ['name' => 'เจ้าของตัวอย่าง', 'password' => 'not-a-real-password', 'role' => 'super_admin', 'is_active' => true]);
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
        $this->post('/staff/check-in', ['work_order_id'=>'other', 'photo' => \Illuminate\Http\UploadedFile::fake()->image('p.jpg', 10, 10)])->assertSessionHasNoErrors();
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

    /** Approves overtime for a day through the admin form. */
    private function approveOvertime(Employee $worker, string $date, bool $yes = true): void
    {
        $this->actingAs($this->admin())->post('/admin/attendance/summary', ['employee_id' => $worker->id, 'work_date' => $date, 'day_status' => 'full_day', 'approve_overtime' => $yes ? '1' : '0'])->assertSessionHasNoErrors();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('days')]
    public function test_pay_follows_the_time_really_worked(string $in, string $out, float $pay): void
    {
        $worker = $this->worker();
        $this->clock($worker, '2026-12-02', $in, $out);
        $this->assertEquals($pay, $this->line($this->period(), $worker)->gross_amount);
    }

    public static function days(): array
    {
        return [
            'full day' => ['07:30', '16:30', 500],
            'ten minutes late rounds to the start' => ['07:40', '16:30', 500],
            'twenty minutes late loses one quarter' => ['07:50', '16:30', 484.38], // 7.75 h x 62.50, rounded up to the satang
            'time before the start is not counted' => ['06:00', '16:30', 500],
            'time after the end waits for approval' => ['07:30', '18:30', 500],
            'leaving at 11:20 counts to 11:30' => ['07:30', '11:20', 250],
            'afternoon only keeps every hour' => ['13:00', '16:30', 218.75],
            'nothing in the lunch hour' => ['12:05', '12:50', 0],
        ];
    }

    public function test_a_day_can_have_several_spells_of_work(): void
    {
        $worker = $this->worker();
        $this->clock($worker, '2026-12-02', '07:30', '09:30');
        $this->clock($worker, '2026-12-02', '14:00', '16:30');
        $this->assertEquals(281.25, $this->line($this->period(), $worker)->gross_amount); // 4.5 h
        $record = AttendanceRecord::sole();
        $this->assertSame(['07:30', '16:30'], [$record->check_in_at->format('H:i'), $record->check_out_at->format('H:i')]);
        $this->assertFalse($record->is_late);
    }

    public function test_overtime_counts_only_after_an_admin_approves_it(): void
    {
        $worker = $this->worker();
        $this->clock($worker, '2026-12-02', '07:30', '18:30');
        $period = $this->period();
        $this->assertEquals(500, $this->line($period, $worker)->gross_amount);
        $this->approveOvertime($worker, '2026-12-02');
        $this->assertEquals(687.5, $this->line($period, $worker)->gross_amount); // + 2 h x 62.50 x 1.5
        $this->clock($worker, '2026-12-02', '19:00', '20:00');
        $this->assertEquals(687.5, $this->line($period, $worker)->gross_amount, 'Time added later needs its own approval.');
        $this->approveOvertime($worker, '2026-12-02', false);
        $this->assertEquals(500, $this->line($period, $worker)->gross_amount);
    }

    public function test_holidays_and_their_overtime_have_their_own_rates(): void
    {
        $worker = $this->worker();
        CompanyHoliday::create(['holiday_date' => '2026-12-05', 'title_th' => 'วันหยุด', 'type' => 'public_holiday', 'is_active' => true]);
        CompanyHoliday::create(['holiday_date' => '2026-12-06', 'title_th' => 'นัดหมาย', 'type' => 'work_event', 'is_active' => true]);
        $this->clock($worker, '2026-12-05', '07:30', '17:30');
        $this->clock($worker, '2026-12-06', '07:30', '16:30');
        $this->approveOvertime($worker, '2026-12-05');
        $this->assertEquals(1687.5, $this->line($this->period(), $worker)->gross_amount); // 1000 + 187.50 + 500
    }

    public function test_the_owner_sets_the_hours_and_rates_and_is_warned_below_the_minimum(): void
    {
        $worker = $this->worker();
        $this->actingAs($this->owner());
        $rules = ['work_start' => '08:00', 'work_end' => '17:00', 'break_start' => '12:00', 'break_minutes' => 60, 'ot_rate' => 2, 'holiday_rate' => 2, 'holiday_ot_rate' => 3];
        $this->patch('/admin/settings', $rules)->assertSessionHasNoErrors()->assertSessionMissing('warning');
        $this->clock($worker, '2026-12-02', '08:00', '18:00');
        $this->approveOvertime($worker, '2026-12-02');
        $this->assertFalse(AttendanceRecord::sole()->is_late);
        $this->assertEquals(625, $this->line($this->period(), $worker)->gross_amount);

        $this->actingAs($this->owner());
        $this->patch('/admin/settings', ['ot_rate' => 1.25] + $rules)->assertSessionHasNoErrors()->assertSessionHas('warning');
        $this->patch('/admin/settings', ['work_end' => '07:00'] + $rules)->assertSessionHasErrors('work_end');
        $this->patch('/admin/settings', ['ot_rate' => 'x'] + $rules)->assertSessionHasErrors('ot_rate');
    }

    public function test_days_kept_the_old_way_pay_the_same_as_before(): void
    {
        $worker = $this->worker();
        $this->oldDay($worker, '2026-12-01', 1);
        $this->oldDay($worker, '2026-12-02', 0.75);
        CompanyHoliday::create(['holiday_date' => '2026-12-02', 'title_th' => 'วันหยุด', 'type' => 'public_holiday', 'is_active' => true]);
        $this->assertEquals(875, $this->line($this->period(), $worker)->gross_amount);
    }

    public function test_an_old_paid_period_still_opens_with_the_same_amount(): void
    {
        $worker = $this->worker();
        $this->oldDay($worker, '2026-12-01');
        $period = $this->period('paid');
        PayrollItem::create(['payroll_period_id' => $period->id, 'employee_id' => $worker->id, 'daily_wage' => 500, 'work_units' => 4, 'gross_amount' => 2000, 'deduction_amount' => 1000, 'net_amount' => 1000]);
        $this->assertEquals([2000, 1000, 1000], [$this->line($period, $worker)->gross_amount, $this->line($period, $worker)->deduction_amount, $this->line($period, $worker)->net_amount]);
        $this->get("/admin/payroll/{$period->id}")->assertSee('4.00 แรง');
        $this->actingAs($worker->user)->get('/staff/payroll')->assertOk()->assertSee('4.00 แรง');
        $this->assertStringContainsString('4.00 แรง', $this->actingAs($this->admin())->get("/admin/payroll/{$period->id}/export")->streamedContent());
    }

    public function test_every_page_shows_the_same_hours_and_pay(): void
    {
        $worker = $this->worker();
        $this->clock($worker, '2026-12-02', '07:50', '18:30');
        $this->approveOvertime($worker, '2026-12-02');
        $this->clock($worker, '2026-12-03', '07:30', '16:30');
        $this->travelTo('2026-12-03 17:00');
        $period = $this->period();
        // 15.75 h + 2 h of overtime = 17.75 h; 984.38 + 187.50 = 1,171.88
        $this->actingAs($this->admin())->get("/admin/payroll/{$period->id}")->assertSee('17.75')->assertSee('1,171.88');
        $csv = $this->get("/admin/payroll/{$period->id}/export")->streamedContent();
        $this->assertStringContainsString('17.75', $csv);
        $this->assertStringContainsString('1171.88', $csv);
        $this->get('/admin/owner-reports?month=2026-12')->assertSee('17.75');
        $this->get('/admin')->assertSee('17.75');
        $this->get('/admin/attendance?date=2026-12-02')->assertSee('9.75');
        $this->actingAs($worker->user);
        $this->get('/staff')->assertSee('17.75')->assertSee('1,171.88');
        $this->get('/staff/payroll')->assertSee('17.75')->assertSee('1,171.88');
    }

    public function test_on_a_phone_each_figure_of_a_worker_carries_its_own_label(): void
    {
        $worker = $this->worker();
        $this->clock($worker, '2026-12-02', '07:30', '16:30');
        $page = $this->actingAs($this->admin())->get("/admin/payroll/{$this->period()->id}")->assertOk()->getContent();
        preg_match('/<tbody>(.*?)<\/tbody>/s', $page, $body);
        // The heading row is hidden on a phone, so every heading must come back beside its figure.
        preg_match_all('/<th>(.*?)<\/th>/', $page, $headings);
        preg_match_all('/data-label="([^"]+)"/', $body[1], $labels);
        $this->assertSame(array_slice($headings[1], 0, 9), $labels[1]);
        $this->assertMatchesRegularExpression('/data-label="สุทธิ"[^>]*><strong>500\.00</', $body[1]);
    }

    private function setWage(Employee $worker, float $wage, ?string $from = null)
    {
        return $this->actingAs($this->admin())->put("/admin/staff/{$worker->id}", ['name' => $worker->name, 'employee_type' => 'daily_technician', 'daily_wage' => $wage, 'wage_from' => $from, 'is_active' => 1]);
    }

    public function test_a_raise_counts_from_its_first_day_and_leaves_earlier_days_alone(): void
    {
        $worker = $this->worker();
        foreach (['2026-12-02', '2026-12-03', '2026-12-10', '2026-12-11'] as $date) {
            $this->clock($worker, $date, '07:30', '16:30');
        }
        $this->travelTo('2026-12-12 09:00');
        $this->setWage($worker, 600, '2026-12-10')->assertSessionHasNoErrors();
        $this->assertEquals(2200, $this->line($this->period(), $worker)->gross_amount);

        $this->travelTo('2026-12-20 09:00');
        $this->setWage($worker, 700)->assertSessionHasNoErrors(); // no date means from today
        $this->assertEquals(2200, $this->line(PayrollPeriod::sole(), $worker)->gross_amount);
    }

    public function test_a_raise_set_for_later_waits_for_its_day(): void
    {
        $worker = $this->worker();
        $this->travelTo('2026-12-12 09:00');
        $this->setWage($worker, 600, '2027-01-01')->assertSessionHasNoErrors();
        $this->assertEquals(500, $worker->fresh()->daily_wage);
        $this->travelTo('2027-01-01 09:00');
        $this->assertEquals(600, $worker->fresh()->daily_wage);
        $this->actingAs($this->admin())->get("/admin/staff/{$worker->id}/edit")->assertOk()->assertSee('600');
    }

    public function test_saving_a_worker_without_a_new_wage_adds_nothing_to_the_history(): void
    {
        $worker = $this->worker();
        $this->travelTo('2026-12-12 09:00');
        $this->setWage($worker, 500)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('employee_wages', 1);
        $this->setWage($worker, 600, 'x')->assertSessionHasErrors('wage_from');
        $this->assertDatabaseCount('employee_wages', 1);
    }

    /** Opens the pay page, ticks the box if there is one and confirms, as an admin does. */
    private function confirmReviewed(PayrollPeriod $period)
    {
        $page = $this->actingAs($this->admin())->get("/admin/payroll/{$period->id}")->assertOk()->getContent();
        preg_match('/name="pending_key" value="([^"]+)"/', $page, $key);

        return $this->post("/admin/payroll/{$period->id}/confirm", $key ? ['reviewed' => 1, 'pending_key' => $key[1]] : []);
    }

    public function test_overtime_and_advances_that_wait_are_listed_and_need_a_tick(): void
    {
        $worker = $this->worker('ช่างค้างโอที');
        $other = $this->worker('ช่างค้างเบิก');
        $this->clock($worker, '2026-12-02', '07:30', '18:30');
        \App\Models\AdvancePayment::create(['employee_id' => $other->id, 'amount' => 300, 'request_date' => '2026-12-05', 'status' => 'pending']);
        \App\Models\AdvancePayment::create(['employee_id' => $other->id, 'amount' => 999, 'request_date' => '2026-12-20', 'status' => 'pending']);
        $period = $this->period();
        $this->travelTo('2026-12-16 09:00');
        $this->actingAs($this->admin())->get("/admin/payroll/{$period->id}")
            ->assertSeeInOrder(['OT ที่ยังไม่อนุมัติ', 'ช่างค้างโอที', '02/12/2026', '2.00', 'เงินเบิกที่ยังรออนุมัติ', 'ช่างค้างเบิก', '05/12/2026', '300.00', 'ตรวจแล้ว ยืนยันต่อ'])
            ->assertDontSee('999.00')->assertDontSee('วันสุดท้ายของงวด');

        $this->post("/admin/payroll/{$period->id}/confirm")->assertSessionHasErrors('reviewed');
        $this->post("/admin/payroll/{$period->id}/confirm", ['reviewed' => 1])->assertSessionHasErrors('reviewed');
        $this->assertSame('draft', $period->fresh()->status);
        $this->confirmReviewed($period)->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $period->fresh()->status);
    }

    public function test_something_new_after_the_page_was_opened_must_be_looked_at_too(): void
    {
        $worker = $this->worker();
        $this->clock($worker, '2026-12-02', '07:30', '18:30');
        $period = $this->period();
        $this->travelTo('2026-12-16 09:00');
        preg_match('/name="pending_key" value="([^"]+)"/', $this->actingAs($this->admin())->get("/admin/payroll/{$period->id}")->getContent(), $key);
        \App\Models\AdvancePayment::create(['employee_id' => $worker->id, 'amount' => 300, 'request_date' => '2026-12-05', 'status' => 'pending']);
        $this->post("/admin/payroll/{$period->id}/confirm", ['reviewed' => 1, 'pending_key' => $key[1]])->assertSessionHasErrors('reviewed');
        $this->assertSame('draft', $period->fresh()->status);
    }

    public function test_confirming_on_the_last_day_warns_and_needs_a_tick(): void
    {
        $period = $this->period();
        $this->travelTo('2026-12-15 17:00');
        $this->actingAs($this->admin())->get("/admin/payroll/{$period->id}")->assertSee('วันสุดท้ายของงวด')->assertSee('ตรวจแล้ว ยืนยันต่อ');
        $this->post("/admin/payroll/{$period->id}/confirm")->assertSessionHasErrors('reviewed');
        $this->assertSame('draft', $period->fresh()->status);
        $this->confirmReviewed($period)->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $period->fresh()->status);
    }

    public function test_nothing_waiting_means_no_tick(): void
    {
        $worker = $this->worker();
        $this->clock($worker, '2026-12-02', '07:30', '18:30');
        $this->approveOvertime($worker, '2026-12-02');
        $period = $this->period();
        $this->travelTo('2026-12-16 09:00');
        $this->actingAs($this->admin())->get("/admin/payroll/{$period->id}")->assertDontSee('ตรวจแล้ว ยืนยันต่อ');
        $this->post("/admin/payroll/{$period->id}/confirm")->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $period->fresh()->status);
    }

    public function test_a_worker_still_clocked_in_is_shown_before_anyone_presses_confirm(): void
    {
        $worker = $this->worker('ช่างลืมออก');
        $this->clock($worker, '2026-12-02', '07:30', '12:00');
        $this->travelTo('2026-12-02 13:00');
        $this->actingAs($worker->user)->post('/staff/check-in', ['work_order_id'=>'other', 'photo' => \Illuminate\Http\UploadedFile::fake()->image('p.jpg', 10, 10)]);
        $period = $this->period();
        $this->travelTo('2026-12-16 09:00');
        $this->actingAs($this->admin())->get("/admin/payroll/{$period->id}")->assertSeeInOrder(['ยังไม่ได้ลงเวลาออก', 'ช่างลืมออก', '02/12/2026']);
        $this->confirmReviewed($period)->assertSessionHasErrors('period');
    }

    public function test_the_correction_form_says_which_period_will_pay_it(): void
    {
        $worker = $this->worker();
        $period = $this->confirmed($worker);
        $this->get("/admin/payroll/{$period->id}")->assertSee('รอบจ่าย 16-31 12/2026')->assertSee('บันทึกรายการปรับยอด')->assertSee('name="target_start" value="2026-12-16"', false);
        $this->assertSame(1, PayrollPeriod::count(), 'Looking at the page creates nothing.');

        // Someone confirms the next period while this page is open: the promise on it no longer holds.
        PayrollPeriod::create(['name' => 'งวดถัดไป', 'start_date' => '2026-12-16', 'end_date' => '2026-12-31', 'status' => 'confirmed']);
        $form = ['employee_id' => $worker->id, 'direction' => 'add', 'amount' => 50, 'reason' => 'ทดสอบ', 'request_key' => 'a1b2c3d4-0000-4000-8000-000000000005', 'target_start' => '2026-12-16'];
        $this->post("/admin/payroll/{$period->id}/adjustments", $form)->assertSessionHasErrors('target_start');
        $this->assertDatabaseCount('payroll_adjustments', 0);
        $this->get("/admin/payroll/{$period->id}")->assertSee('รอบจ่าย 1-15 01/2027')->assertSee('name="target_start" value="2027-01-01"', false);
        $this->post("/admin/payroll/{$period->id}/adjustments", ['target_start' => '2027-01-01'] + $form)->assertSessionHasNoErrors();
    }

    public function test_a_draft_period_has_no_correction_form(): void
    {
        $this->actingAs($this->admin())->get("/admin/payroll/{$this->period()->id}")->assertDontSee('บันทึกรายการปรับยอด');
    }

    public function test_the_settings_page_shows_the_work_rules_and_saves_them(): void
    {
        $page = $this->actingAs($this->owner())->get('/admin/settings')->assertOk()->getContent();
        foreach (['work_start' => '07:30', 'work_end' => '16:30', 'break_start' => '12:00', 'break_minutes' => '60', 'ot_rate' => '1.5', 'holiday_rate' => '2', 'holiday_ot_rate' => '3'] as $name => $value) {
            $this->assertMatchesRegularExpression('/name="'.$name.'"[^>]*value="'.$value.'"/', $page);
        }
        $this->patch('/admin/settings', ['ot_rate' => '2'])->assertSessionHasNoErrors();
        $this->assertMatchesRegularExpression('/name="ot_rate"[^>]*value="2"/', $this->get('/admin/settings')->getContent());
        // A wrong value comes back with its message beside the field and what was typed.
        $this->from('/admin/settings')->followingRedirects()->patch('/admin/settings', ['work_end' => '06:00', 'work_start' => '07:30'])
            ->assertSee('id="work_end_error"', false)->assertSee('value="06:00"', false);
    }

    public function test_saving_other_settings_is_not_logged_as_a_change_of_rules(): void
    {
        $rules = ['work_start' => '07:30', 'work_end' => '16:30', 'break_start' => '12:00', 'break_minutes' => '60', 'ot_rate' => '1.5', 'holiday_rate' => '2', 'holiday_ot_rate' => '3'];
        $this->actingAs($this->owner())->patch('/admin/settings', ['company_name' => 'ตัวอย่าง'] + $rules);
        $this->assertSame(0, \App\Models\AuditLog::where('module', 'work_rules')->count());
        $this->patch('/admin/settings', ['ot_rate' => '2'] + $rules);
        $this->assertSame(1, \App\Models\AuditLog::where('module', 'work_rules')->count());
    }

    /** One worked day in a period that an admin confirms on 16 December. */
    private function confirmed(Employee $worker): PayrollPeriod
    {
        $this->clock($worker, '2026-12-02', '07:30', '16:30');
        $period = $this->period();
        $this->travelTo('2026-12-16 09:00');
        $this->confirmReviewed($period)->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $period->fresh()->status);

        return $period;
    }

    public function test_a_period_goes_draft_confirmed_paid_and_never_skips(): void
    {
        $worker = $this->worker();
        $this->clock($worker, '2026-12-02', '07:30', '16:30');
        $period = $this->period();
        $this->travelTo('2026-12-16 09:00');
        $this->actingAs($this->admin())->post("/admin/payroll/{$period->id}/paid")->assertSessionHasErrors();
        $this->assertSame('draft', $period->fresh()->status);

        $this->post("/admin/payroll/{$period->id}/confirm");
        $this->post("/admin/payroll/{$period->id}/confirm")->assertSessionHasNoErrors();
        $this->post("/admin/payroll/{$period->id}/paid")->assertSessionHasNoErrors();
        $this->travelTo('2026-12-17 09:00');
        $this->post("/admin/payroll/{$period->id}/paid")->assertSessionHasNoErrors();
        $this->post("/admin/payroll/{$period->id}/confirm");
        $this->assertSame(['paid', '2026-12-16'], [$period->fresh()->status, $period->fresh()->paid_at->toDateString()]);
        $this->assertSame(2, \App\Models\AuditLog::where('module', 'payroll')->count(), 'Pressing again leaves no second trace.');
    }

    public function test_a_period_cannot_be_confirmed_early_or_with_a_worker_still_clocked_in(): void
    {
        $worker = $this->worker();
        $period = $this->period();
        $this->clock($worker, '2026-12-02', '07:30', '12:00');
        $this->actingAs($this->admin())->post("/admin/payroll/{$period->id}/confirm")->assertSessionHasErrors();
        $this->travelTo('2026-12-02 13:00');
        $this->actingAs($worker->user)->post('/staff/check-in', ['work_order_id'=>'other', 'photo' => \Illuminate\Http\UploadedFile::fake()->image('p.jpg', 10, 10)]);
        $this->travelTo('2026-12-16 09:00');
        $this->actingAs($this->admin())->post("/admin/payroll/{$period->id}/confirm")->assertSessionHasErrors();
        $this->assertSame('draft', $period->fresh()->status);
    }

    public function test_nothing_changes_the_figures_of_a_confirmed_period(): void
    {
        $worker = $this->worker();
        $advance = \App\Models\AdvancePayment::create(['employee_id' => $worker->id, 'amount' => 100, 'request_date' => '2026-12-05', 'status' => 'pending']);
        $period = $this->confirmed($worker);

        $this->setWage($worker, 900, '2026-12-01')->assertSessionHasErrors();
        $day = ['employee_id' => $worker->id, 'day_status' => 'full_day', 'morning_location_type' => 'site', 'work_date' => '2026-12-03'];
        $this->post('/admin/attendance/summary', $day + ['times' => [['start' => '07:30', 'end' => '16:30']]])->assertSessionHasErrors();
        $this->post('/admin/attendance/check-in', $day + ['check_in_time' => '07:30'])->assertSessionHasErrors();
        $this->post("/admin/advances/{$advance->id}/approve")->assertSessionHasErrors();
        $this->post('/admin/advances', ['employee_id' => $worker->id, 'amount' => 200, 'request_date' => '2026-12-05'])->assertSessionHasErrors();
        $this->post('/admin/staff-calendar/holidays', ['holiday_date' => '2026-12-02', 'title_th' => 'วันหยุด', 'type' => 'public_holiday'])->assertSessionHasErrors();
        $this->actingAs($this->owner())->patch('/admin/settings', ['work_start' => '10:00'])->assertSessionHasNoErrors();

        $line = $this->line($period, $worker);
        $this->assertEquals([500, 500, 500], [$line->daily_wage, $line->gross_amount, $line->net_amount]);
        $this->assertSame('pending', $advance->fresh()->status);
        $this->assertSame(1, \App\Models\WorkSegment::count());
    }

    public function test_a_correction_goes_into_the_next_open_period_once(): void
    {
        $worker = $this->worker();
        $period = $this->confirmed($worker);
        $form = ['employee_id' => $worker->id, 'direction' => 'add', 'target_start' => '2026-12-16', 'amount' => 62.5, 'reason' => 'ลืมนับ 1 ชั่วโมง', 'request_key' => 'a1b2c3d4-0000-4000-8000-000000000001'];
        $this->post("/admin/payroll/{$period->id}/adjustments", $form)->assertSessionHasNoErrors();
        $this->post("/admin/payroll/{$period->id}/adjustments", $form)->assertSessionHasNoErrors();
        $next = PayrollPeriod::whereDate('start_date', '2026-12-16')->sole();
        $this->assertEquals([0, 62.5, 62.5], [$this->line($next, $worker)->gross_amount, $this->line($next, $worker)->adjustment_amount, $this->line($next, $worker)->net_amount]);
        $this->assertEquals(500, $this->line($period, $worker)->net_amount);
        $this->assertStringContainsString('62.50', $this->get("/admin/payroll/{$next->id}/export")->streamedContent());
        $this->get("/admin/payroll/{$next->id}")->assertSee('ลืมนับ 1 ชั่วโมง');
        $this->actingAs($worker->user)->get('/staff/payroll')->assertSee('62.50');

        // With that one confirmed too, the next correction moves on to January.
        $this->travelTo('2026-12-31 18:00');
        $this->confirmReviewed($next)->assertSessionHasNoErrors();
        $this->post("/admin/payroll/{$period->id}/adjustments", ['direction' => 'subtract', 'amount' => 20, 'target_start' => '2027-01-01', 'request_key' => 'a1b2c3d4-0000-4000-8000-000000000002'] + $form)->assertSessionHasNoErrors();
        $this->assertEquals(-20, $this->line(PayrollPeriod::whereDate('start_date', '2027-01-01')->sole(), $worker)->net_amount);
    }

    public function test_a_correction_needs_a_confirmed_period_an_amount_and_a_reason(): void
    {
        $worker = $this->worker();
        $form = ['employee_id' => $worker->id, 'direction' => 'add', 'target_start' => '2026-12-16', 'amount' => 50, 'reason' => 'ทดสอบ', 'request_key' => 'a1b2c3d4-0000-4000-8000-000000000003'];
        $draft = $this->period();
        $this->actingAs($this->admin())->post("/admin/payroll/{$draft->id}/adjustments", $form)->assertSessionHasErrors();
        $draft->update(['status' => 'confirmed']);
        $this->post("/admin/payroll/{$draft->id}/adjustments", ['amount' => 0] + $form)->assertSessionHasErrors('amount');
        $this->post("/admin/payroll/{$draft->id}/adjustments", ['reason' => ''] + $form)->assertSessionHasErrors('reason');
        $this->assertDatabaseCount('payroll_adjustments', 0);
    }

    public function test_the_buttons_follow_the_state_of_the_period(): void
    {
        $period = $this->period();
        $this->travelTo('2026-12-16 09:00');
        $page = fn () => $this->actingAs($this->admin())->get("/admin/payroll/{$period->id}");
        $page()->assertSee("payroll/{$period->id}/confirm")->assertDontSee("payroll/{$period->id}/paid")->assertSee('ร่าง');
        $period->update(['status' => 'confirmed']);
        $page()->assertDontSee("payroll/{$period->id}/confirm")->assertSee("payroll/{$period->id}/paid")->assertSee('ยืนยันแล้ว');
        $this->get('/admin/payroll?month=2026-12')->assertSee('ยืนยันแล้ว รอจ่าย');
        $period->update(['status' => 'paid']);
        $page()->assertDontSee("payroll/{$period->id}/confirm")->assertDontSee("payroll/{$period->id}/paid")->assertSee('จ่ายแล้ว');
    }

    public function test_a_worker_who_left_during_the_period_is_still_paid(): void
    {
        $left = $this->worker('ช่างลาออก');
        $closed = $this->worker('ช่างปิดบัญชี');
        $idle = $this->worker('ช่างไม่ได้ทำงาน');
        $this->clock($left, '2026-12-02', '07:30', '16:30');
        $this->clock($closed, '2026-12-02', '07:30', '12:00');
        $period = $this->period();
        $left->update(['is_active' => false, 'employment_status' => 'resigned']);
        $closed->update(['is_active' => false]);
        $idle->update(['is_active' => false]);

        $this->assertEquals(500, $this->line($period, $left)?->net_amount);
        $this->assertEquals(281.25, $this->line($period, $closed)?->net_amount);
        $this->assertNull($this->line($period, $idle));
        $this->get('/admin/owner-reports?month=2026-12')->assertSee('ช่างลาออก')->assertDontSee('ช่างไม่ได้ทำงาน');
        $this->get('/admin')->assertSee('ช่างลาออก');
        $this->get('/admin/attendance?date=2026-12-02')->assertSee('ช่างลาออก');
        $this->assertStringContainsString('ช่างลาออก', $this->get("/admin/payroll/{$period->id}/export")->streamedContent());
    }

    public function test_a_line_without_hours_goes_away_when_the_worker_leaves(): void
    {
        $worker = $this->worker();
        $period = $this->period();
        $this->assertNotNull($this->line($period, $worker));
        $worker->update(['is_active' => false]);
        $this->assertNull($this->line($period, $worker));
    }

    public function test_a_correction_or_an_advance_keeps_a_former_worker_in_the_period(): void
    {
        $worker = $this->worker();
        $period = $this->confirmed($worker);
        $worker->update(['is_active' => false]);
        $this->post("/admin/payroll/{$period->id}/adjustments", ['employee_id' => $worker->id, 'direction' => 'add', 'target_start' => '2026-12-16', 'amount' => 80, 'reason' => 'ทดสอบ', 'request_key' => 'a1b2c3d4-0000-4000-8000-000000000009']);
        $this->assertEquals(80, $this->line(PayrollPeriod::whereDate('start_date', '2026-12-16')->sole(), $worker)?->net_amount);
    }

    public function test_a_worker_with_hours_or_pay_cannot_be_deleted(): void
    {
        $worker = $this->worker();
        $this->clock($worker, '2026-12-02', '07:30', '16:30');
        $this->line($this->period(), $worker);
        AttendanceRecord::query()->delete();
        $this->actingAs($this->admin())->delete("/admin/staff/{$worker->id}")->assertSessionHasErrors();
        $this->assertNotNull($worker->fresh());
    }

    public function test_a_deduction_written_on_an_old_warning_is_not_used(): void
    {
        $worker = $this->worker();
        $this->oldDay($worker, '2026-12-01');
        StaffWarning::create(['employee_id' => $worker->id, 'warning_date' => '2026-12-01', 'warning_type' => 'late_3_times', 'title' => 'เดิม', 'deduction_units' => 1]);
        $this->assertEquals(500, $this->line($this->period(), $worker)->net_amount);
    }

    public function test_a_staff_address_without_edit_opens_the_edit_page(): void
    {
        $worker = $this->worker();
        $this->actingAs($this->admin())->get("/admin/staff/{$worker->id}")->assertRedirect(route('admin.staff.edit', $worker));
        $this->get('/admin/staff/999999')->assertNotFound();
    }
}
