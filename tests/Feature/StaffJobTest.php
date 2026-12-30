<?php

namespace Tests\Feature;

use App\Models\{AttendanceRecord, Employee, PayrollPeriod, User, WorkOrder, WorkSegment, WorkTeam};
use App\Support\Payroll;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StaffJobTest extends TestCase
{
    use RefreshDatabase;

    private Employee $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 08:05');
        Storage::fake('local');
        $staff = User::create(['name'=>'ช่างสมมติ','email'=>'staff@example.test','password'=>'test-only','role'=>'staff','is_active'=>true]);
        $this->worker = Employee::create(['name'=>$staff->name,'nickname'=>'เอก','user_id'=>$staff->id,'daily_wage'=>500,'is_active'=>true]);
        $this->actingAs($staff);
    }

    private function order(string $number, array $data = []): WorkOrder
    {
        return WorkOrder::create($data + ['work_order_no'=>$number,'customer_name'=>"ลูกค้า $number",'job_type'=>"งาน $number",'phone'=>'0800000000','status'=>'working','team_members'=>'เอ, เอก, บี']);
    }

    private function checkIn(array $input)
    {
        return $this->post('/staff/check-in', $input + ['photo'=>UploadedFile::fake()->image('in.jpg', 10, 10)]);
    }

    public function test_only_assigned_open_orders_can_be_seen_and_submitted(): void
    {
        $mine = $this->order('OK', ['team_leader'=>'เอก','team_members'=>null]);
        $this->get('/staff')->assertOk()->assertSee('วันนี้มีงานเดียว เลือกให้แล้ว');
        foreach (['completed','cancelled','working'] as $status) {
            $bad = $this->order('PRIVATE-'.$status, ['status'=>$status,'team_members'=>$status === 'working' ? 'เอกชัย' : 'เอก']);
            $this->checkIn(['work_order_id'=>$bad->id])->assertSessionHasErrors('work_order_id');
        }
        $this->checkIn([])->assertSessionHasErrors('work_order_id');
        $this->get('/staff')->assertDontSee('PRIVATE-')->assertSee('งานอื่น ไม่มีในรายการ');
        // Finished jobs of your own stay on the jobs page; someone else's never show.
        $this->get('/staff/work-orders')->assertSee('PRIVATE-completed')->assertDontSee('PRIVATE-working');
        $this->assertDatabaseCount('work_segments', 0);
        $this->checkIn(['work_order_id'=>$mine->id])->assertSessionHasNoErrors();
        $this->assertEquals($mine->id, WorkSegment::sole()->work_order_id);
    }

    public function test_blank_nickname_sees_only_team_orders_and_other_is_an_explicit_choice(): void
    {
        $this->worker->update(['nickname'=>'']);
        $this->order('PRIVATE');
        $this->get('/staff')->assertDontSee('PRIVATE')->assertSee('ยังไม่มีใบงานของคุณ');
        $team = WorkTeam::create(['name'=>'ทีมสมมติ']);
        $team->members()->attach($this->worker);
        $this->order('TEAM', ['work_team_id'=>$team->id]);
        foreach (['/staff','/staff/work-orders'] as $url) {
            $this->get($url)->assertOk()->assertSee('TEAM')->assertDontSee('PRIVATE');
        }
        $this->checkIn(['work_order_id'=>'other'])->assertSessionHasNoErrors();
        $this->assertNull(WorkSegment::sole()->work_order_id);
    }

    public function test_a_shared_nickname_alone_does_not_identify_the_assigned_worker(): void
    {
        $this->order('PRIVATE', ['team_leader'=>'เอก']);
        Employee::create(['name'=>'ช่างอีกคน','nickname'=>'เอก','daily_wage'=>500,'is_active'=>true]);
        $this->get('/staff')->assertDontSee('PRIVATE');
    }

    public function test_recent_job_first_multiple_choices_no_default_and_one_clock_record(): void
    {
        $a = $this->order('FIRST');
        $b = $this->order('SECOND');
        $this->checkIn(['work_order_id'=>$a->id])->assertSessionHasNoErrors();
        $record = AttendanceRecord::sole();
        $before = $record->getAttributes();
        $old = WorkSegment::sole();
        $this->travelTo('2026-12-10 10:15');
        $input = ['segment_id'=>$old->id,'work_order_id'=>$b->id];
        $this->post('/staff/switch-job', $input)->assertSessionHasNoErrors();
        $this->post('/staff/switch-job', $input);
        $current = WorkSegment::whereNull('ended_at')->sole();
        $this->post('/staff/switch-job', ['segment_id'=>$current->id,'work_order_id'=>$b->id]);
        $this->post('/staff/switch-job', ['segment_id'=>$old->id,'work_order_id'=>'other']);
        $this->assertDatabaseCount('work_segments', 2);
        $this->assertSame($before, $record->refresh()->getAttributes());
        $this->assertEquals($b->id, $current->work_order_id);
        $this->assertTrue($old->refresh()->ended_at->eq($current->started_at));
        $this->assertTrue($current->started_at->eq(now()));
        $this->get('/staff')->assertSee('ย้ายไปงานไหน')->assertSee('08:05')->assertSee('10:15');
        $this->travelTo('2026-12-10 16:30');
        $this->post('/staff/check-out')->assertSessionHasNoErrors();
        $this->get('/staff')->assertSeeInOrder(['วันนี้ทำงานไหน','งาน SECOND','งาน FIRST','งานอื่น ไม่มีในรายการ'])
            ->assertDontSee(' checked="checked"', false)->assertDontSee(' checked>', false);
        $this->assertSame(450, Payroll::days(today(), today())[$this->worker->id][today()->toDateString()]['total']);
    }

    public function test_switching_to_other_and_back_rejects_a_stale_request(): void
    {
        $job = $this->order('ONLY');
        $this->checkIn(['work_order_id'=>$job->id])->assertSessionHasNoErrors();
        $first = WorkSegment::sole();
        $this->travel(10)->minutes();
        $this->post('/staff/switch-job', ['segment_id'=>$first->id,'work_order_id'=>'other'])->assertSessionHasNoErrors();
        $other = WorkSegment::whereNull('ended_at')->sole();
        $this->assertNull($other->work_order_id);
        $this->travel(5)->minutes();
        $this->post('/staff/switch-job', ['segment_id'=>$other->id,'work_order_id'=>$job->id])->assertSessionHasNoErrors();
        $this->post('/staff/switch-job', ['segment_id'=>$first->id,'work_order_id'=>'other'])->assertSessionHasErrors('work_order_id');
        $this->assertDatabaseCount('work_segments', 3);
        $this->assertEquals($job->id, WorkSegment::whereNull('ended_at')->sole()->work_order_id);
    }

    public function test_cannot_move_to_another_workers_job_or_move_in_a_confirmed_period(): void
    {
        $a = $this->order('A');
        $b = $this->order('B');
        $this->checkIn(['work_order_id'=>$a->id])->assertSessionHasNoErrors();
        $id = WorkSegment::sole()->id;
        $this->travel(5)->minutes();
        foreach ([['team_members'=>'คนอื่น'], ['status'=>'completed']] as $data) {
            $bad = $this->order('DENY-'.WorkOrder::count(), $data);
            $this->post('/staff/switch-job', ['segment_id'=>$id,'work_order_id'=>$bad->id])->assertSessionHasErrors('work_order_id');
        }
        PayrollPeriod::create(['name'=>'ปิด','start_date'=>'2026-12-01','end_date'=>'2026-12-15','status'=>'confirmed']);
        $this->post('/staff/switch-job', ['segment_id'=>$id,'work_order_id'=>$b->id])->assertSessionHasErrors('work_date');
        $this->assertNull(WorkSegment::sole()->ended_at);
    }

    public function test_cannot_move_to_a_job_closed_after_the_page_was_opened(): void
    {
        $a = $this->order('A');
        $b = $this->order('B');
        $this->checkIn(['work_order_id'=>$a->id])->assertSessionHasNoErrors();
        $record = AttendanceRecord::sole()->getAttributes();
        $segment = WorkSegment::sole()->getAttributes();
        $this->travel(5)->minutes();
        $this->get('/staff')->assertSee('งาน B');
        foreach (['completed','cancelled'] as $status) {
            $b->update(['status'=>$status]);
            $this->post('/staff/switch-job', ['segment_id'=>$segment['id'],'work_order_id'=>$b->id])->assertSessionHasErrors('work_order_id');
            $this->assertSame($segment, WorkSegment::sole()->getAttributes());
            $this->assertSame($record, AttendanceRecord::sole()->getAttributes());
        }
    }

    public function test_closed_jobs_of_other_workers_never_show_on_staff_pages(): void
    {
        $mine = WorkTeam::create(['name'=>'ทีมของฉัน']);
        $mine->members()->attach($this->worker);
        $other = WorkTeam::create(['name'=>'ทีมอื่น']);
        foreach (['completed','cancelled'] as $status) {
            $this->order("OWN-$status", ['status'=>$status,'team_members'=>null,'work_team_id'=>$mine->id]);
            $this->order("PRIVATE-TEAM-$status", ['status'=>$status,'team_members'=>null,'work_team_id'=>$other->id]);
            $this->order("PRIVATE-LEADER-$status", ['status'=>$status,'team_members'=>null,'team_leader'=>'เอกชัย']);
            $this->order("PRIVATE-MEMBER-$status", ['status'=>$status,'team_members'=>'เอกชัย, บี']);
        }
        $this->get('/staff/work-orders')->assertOk()->assertSee('OWN-completed')->assertSee('OWN-cancelled')->assertDontSee('PRIVATE-');
        $this->get('/staff')->assertOk()->assertDontSee('PRIVATE-');
    }
}
