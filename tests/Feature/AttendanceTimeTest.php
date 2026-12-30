<?php

namespace Tests\Feature;

use App\Models\{AttendanceRecord, AuditLog, Employee, StaffWarning, User, WorkOrder, WorkSegment};
use App\Support\Payroll;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceTimeTest extends TestCase
{
    use RefreshDatabase;

    private Employee $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 15:00');
        $this->worker = Employee::create(['name' => 'ช่างตัวอย่าง', 'nickname' => 'ตัวอย่าง', 'daily_wage' => 500, 'is_active' => true]);
        $this->actingAs(User::create(['name' => 'แอดมินตัวอย่าง', 'email' => 'admin@example.test', 'password' => 'not-a-real-password', 'role' => 'admin', 'is_active' => true]));
    }

    private function checkIn(string $date, ?string $time)
    {
        return $this->post('/admin/attendance/check-in', ['employee_id' => $this->worker->id, 'work_date' => $date, 'check_in_time' => $time, 'morning_location_type' => 'site']);
    }

    private function day(string $date, array $times, array $more = [])
    {
        return $this->post('/admin/attendance/summary', $more + ['employee_id' => $this->worker->id, 'work_date' => $date, 'day_status' => 'full_day', 'times' => $times]);
    }

    private function minutes(string $date): int
    {
        return Payroll::days($date, $date)[$this->worker->id][$date]['total'] ?? 0;
    }

    public function test_admin_can_assign_each_spell_retroactively_and_leave_the_others_alone(): void
    {
        $jobs = collect(['A', 'B'])->map(fn ($n) => WorkOrder::create(['work_order_no'=>"SJ-$n",'customer_name'=>"งาน $n",'phone'=>'0800000000','status'=>'working']));
        $day = '2026-12-05';
        $spells = [['start'=>'08:00','end'=>'09:00'], ['start'=>'09:00','end'=>'10:00'], ['start'=>'10:00','end'=>'11:00']];
        $this->day($day, $spells)->assertSessionHasNoErrors();
        foreach (WorkSegment::orderBy('started_at')->get() as $i=>$segment) {
            $spells[$i]['id'] = $segment->id;
        }
        $spells[0]['work_order_id'] = $jobs[0]->id;
        $spells[1]['work_order_id'] = $jobs[1]->id;
        $this->day($day, $spells)->assertSessionHasNoErrors();
        $orders = fn () => WorkSegment::orderBy('started_at')->pluck('work_order_id')->all();
        $this->assertEquals([$jobs[0]->id, $jobs[1]->id, null], $orders());
        $jobs[1]->update(['status'=>'completed']);
        $this->get('/admin/attendance?date='.$day)->assertOk()->assertSee('times[2][work_order_id]', false)->assertSee('SJ-B');
        unset($spells[1]['work_order_id']);
        $spells[0]['work_order_id'] = '';
        $this->day($day, $spells)->assertSessionHasNoErrors();
        $this->assertEquals([null, $jobs[1]->id, null], $orders());
        $spells[0]['work_order_id'] = $jobs[1]->id;
        $this->day($day, $spells)->assertSessionHasErrors();
        $this->assertEquals([null, $jobs[1]->id, null], $orders());
        $this->assertSame(180, $this->minutes($day));
    }

    public function test_a_past_day_is_kept_with_the_time_the_admin_types(): void
    {
        $this->checkIn('2026-12-05', '07:30')->assertSessionHasNoErrors();
        $record = AttendanceRecord::sole();
        $this->assertSame('2026-12-05 07:30', $record->check_in_at->format('Y-m-d H:i'));
        $this->assertFalse($record->is_late);
        $this->post("/admin/attendance/{$record->id}/check-out", ['check_out_time' => '16:30'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-05 16:30', $record->fresh()->check_out_at->format('Y-m-d H:i'));
        $this->assertSame(480, $this->minutes('2026-12-05'));
    }

    public function test_a_past_day_needs_a_time(): void
    {
        $this->checkIn('2026-12-05', null)->assertSessionHasErrors('check_in_time');
        $this->assertSame(0, AttendanceRecord::count());
        $this->checkIn('2026-12-05', '07:45');
        $this->assertSame(15, AttendanceRecord::sole()->late_minutes);
        $this->post('/admin/attendance/'.AttendanceRecord::sole()->id.'/check-out')->assertSessionHasErrors('check_out_time');
        $this->post('/admin/attendance/'.AttendanceRecord::sole()->id.'/check-out', ['check_out_time' => '07:00'])->assertSessionHasErrors();
        $this->assertNull(AttendanceRecord::sole()->check_out_at);
    }

    public function test_a_time_that_has_not_come_yet_is_refused(): void
    {
        $this->checkIn('2026-12-10', '15:30')->assertSessionHasErrors();
        $this->checkIn('2026-12-11', '07:30')->assertSessionHasErrors();
        $this->assertSame(0, AttendanceRecord::count());
    }

    public function test_an_admin_can_correct_a_day_and_the_change_is_logged(): void
    {
        $this->checkIn('2026-12-05', '09:00');
        $first = WorkSegment::sole();
        $this->day('2026-12-05', [['id' => $first->id, 'start' => '07:30', 'end' => '10:00'], ['start' => '13:00', 'end' => '16:30'], ['start' => '', 'end' => '']])->assertSessionHasNoErrors();
        $this->assertSame(360, $this->minutes('2026-12-05'));
        $record = AttendanceRecord::sole();
        $this->assertSame(['07:30', '16:30', false], [$record->check_in_at->format('H:i'), $record->check_out_at->format('H:i'), $record->is_late]);
        $this->assertStringContainsString('07:30', AuditLog::where('module', 'work_days')->sole()->toJson());

        $this->day('2026-12-05', [['id' => $first->id, 'start' => '07:30', 'end' => '10:00']])->assertSessionHasNoErrors();
        $this->assertSame(150, $this->minutes('2026-12-05'));
    }

    public function test_wrong_times_are_refused_and_nothing_changes(): void
    {
        $this->day('2026-12-05', [['start' => '07:30', 'end' => '16:30']])->assertSessionHasNoErrors();
        foreach ([
            [['start' => '10:00', 'end' => '09:00']],
            [['start' => '07:30', 'end' => '12:00'], ['start' => '11:00', 'end' => '16:30']],
            [['start' => '', 'end' => '16:30']],
            [['start' => '07:30', 'end' => ''], ['start' => '13:00', 'end' => '16:30']],
            [['start' => 'x', 'end' => '16:30']],
        ] as $times) {
            $this->day('2026-12-05', $times)->assertSessionHasErrors();
        }
        $this->day('2026-12-10', [['start' => '07:30', 'end' => '16:30']])->assertSessionHasErrors();
        $this->assertSame(480, $this->minutes('2026-12-05'));
        $this->assertSame(1, WorkSegment::count());
    }

    public function test_a_rainy_morning_is_not_late_and_takes_back_the_warning(): void
    {
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $date) {
            $this->checkIn($date, '08:00');
        }
        $this->assertSame(1, StaffWarning::count());
        $this->day('2026-12-02', [['id' => WorkSegment::whereDate('work_date', '2026-12-02')->sole()->id, 'start' => '13:00', 'end' => '16:30']], ['day_status' => 'weather_stop'])->assertSessionHasNoErrors();
        $this->assertSame(0, StaffWarning::count());
        $this->assertSame(210, $this->minutes('2026-12-02'));
    }
}
