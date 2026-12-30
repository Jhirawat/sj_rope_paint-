<?php

namespace Tests\Feature;

use App\Models\{AttendanceRecord, AuditLog, DailyWorkSummary, Employee, User, WorkOrder, WorkOrderExpense, WorkSegment};
use App\Support\Payroll;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class JobExpenseTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-22 12:00');
        $this->admin = User::create(['name' => 'แอดมินตัวอย่าง', 'email' => 'admin@example.test', 'password' => 'not-a-real-password', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->admin);
    }

    private function job(string $no = 'SJW-A', array $more = []): WorkOrder
    {
        return WorkOrder::create($more + ['work_order_no' => $no, 'customer_name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000', 'income_amount' => 10000, 'status' => 'working']);
    }

    private function carryOver(): void
    {
        (require database_path('migrations/2026_12_30_000001_work_order_expenses.php'))->up();
    }

    public function test_old_totals_become_entries_once_and_every_profit_stays_the_same(): void
    {
        $before = [];
        foreach ([[2000, 500, 0], [0, 750.25, 1200], [0.01, 0, 300.5], [0, 0, 0], [8500, 1500, 12000]] as $i => [$material, $other, $labour]) {
            $job = $this->job("SJW-$i", ['labor_cost' => $labour, 'status' => $i % 2 ? 'completed' : 'working']);
            DB::table('work_orders')->where('id', $job->id)->update(['material_cost' => $material, 'other_cost' => $other, 'created_at' => '2026-06-01 09:00:00']);
            $before[$job->id] = round(10000 - $material - $other - $labour, 2);
        }
        $this->carryOver();
        $this->carryOver();
        $this->assertSame($before, array_map(fn ($p) => $p['profit'], Payroll::profits(WorkOrder::all())));
        $this->assertDatabaseCount('work_order_expenses', 6);
        $old = WorkOrderExpense::firstWhere('amount', 8500);
        $this->assertSame(['material', 'ยอดเดิมก่อนแยกรายการ', '2026-06-01'], [$old->kind, $old->detail, $old->spent_on->toDateString()]);
        $this->assertEquals(8500, DB::table('work_orders')->where('id', $old->work_order_id)->value('material_cost')); // kept, to go back to

        // Running it again after someone corrected or cancelled an old total brings nothing back.
        $old->update(['amount' => 8000]);
        WorkOrderExpense::firstWhere('amount', 2000)->update(['cancelled_at' => now()]);
        $this->carryOver();
        $this->assertDatabaseCount('work_order_expenses', 6);
        $this->assertEquals(8000, $old->refresh()->amount);
    }

    public function test_without_a_material_cost_neither_page_calls_the_rest_profit(): void
    {
        $job = $this->job();
        $job->expenses()->create(['kind' => 'other', 'detail' => 'ค่าน้ำมันรถ', 'amount' => 500, 'spent_on' => '2026-12-22']);
        $this->get("/admin/work-orders/{$job->id}")->assertOk()->assertSeeInOrder(['ยังไม่ได้ใส่ค่าวัสดุ', 'เหลือก่อนหักค่าวัสดุ', '9,500.00'])->assertDontSee('กำไรประมาณ (บาท)');
        $this->get('/admin/owner-reports')->assertOk()->assertSeeInOrder(['1 ใบงานยังไม่ได้ใส่ค่าวัสดุ', 'SJW-A', 'ยังไม่ได้ใส่ค่าวัสดุ', 'ก่อนหักวัสดุ 9,500.00']);
        // A job that needs no material says so with 0.
        $job->expenses()->create(['kind' => 'material', 'detail' => 'ไม่ใช้วัสดุ', 'amount' => 0, 'spent_on' => '2026-12-22']);
        $this->get("/admin/work-orders/{$job->id}")->assertDontSee('ยังไม่ได้ใส่ค่าวัสดุ')->assertSeeInOrder(['กำไรประมาณ (บาท)', '9,500.00']);
        $this->get('/admin/owner-reports')->assertDontSee('ยังไม่ได้ใส่ค่าวัสดุ')->assertSee('9,500.00');
    }

    private function form(array $more = []): array
    {
        return $more + ['request_key' => 'a1b2c3d4-0000-4000-8000-000000000001', 'kind' => 'material', 'detail' => 'สีทาภายนอก 2 ถัง', 'amount' => '1,450.50', 'spent_on' => '2026-12-21'];
    }

    public function test_an_entry_is_added_once_however_often_the_button_is_pressed(): void
    {
        $job = $this->job();
        $url = "/admin/work-orders/{$job->id}/expenses";
        $this->post($url, $this->form())->assertRedirect("/admin/work-orders/{$job->id}#expenses")->assertSessionHasNoErrors();
        $this->post($url, $this->form())->assertSessionHasNoErrors();
        $entry = $job->expenses()->sole();
        $this->assertSame(['material', 'สีทาภายนอก 2 ถัง', '1450.50', '2026-12-21', $this->admin->id], [$entry->kind, $entry->detail, $entry->amount, $entry->spent_on->toDateString(), $entry->created_by]);
        $this->get("/admin/work-orders/{$job->id}")->assertSeeInOrder(['1,450.50', 'กำไรประมาณ (บาท)', '8,549.50', 'รายการค่าใช้จ่าย', 'สีทาภายนอก 2 ถัง', '21/12/2026']);
        // Back, other words, the same form: that is another purchase, not a lost one.
        $this->post($url, $this->form(['detail' => 'ลูกกลิ้ง', 'amount' => '49.50']))->assertSessionHasNoErrors();
        $this->assertSame(1500.0, Payroll::profits([$job])[$job->id]['material']);
        // The same purchase on another job is that job's own.
        $other = $this->job('SJW-B');
        $this->post("/admin/work-orders/{$other->id}/expenses", $this->form())->assertSessionHasNoErrors();
        $this->assertDatabaseCount('work_order_expenses', 3);
    }

    public function test_a_wrong_entry_is_not_saved_and_keeps_what_was_typed(): void
    {
        $job = $this->job();
        $url = "/admin/work-orders/{$job->id}/expenses";
        foreach ([['amount' => '-500'], ['amount' => ''], ['amount' => 'abc'], ['amount' => '1.234'], ['amount' => '1,45'], ['amount' => '99999999999'], ['kind' => 'other', 'amount' => '0'], ['detail' => ' '], ['detail' => str_repeat('ก', 256)], ['kind' => 'labour'], ['spent_on' => '2026-12-23'], ['spent_on' => 'x'], ['request_key' => '']] as $bad) {
            $this->post($url, $this->form($bad))->assertSessionHasErrors(array_key_last($bad), null, 'expense');
        }
        $this->assertDatabaseCount('work_order_expenses', 0);
        $this->followingRedirects()->post($url, $this->form(['detail' => '', 'amount' => '-500']))
            ->assertSee('กรุณาแก้ 2 ช่อง')->assertSee('กรอกรายละเอียด')->assertSee('ใส่ตัวเลขตั้งแต่ 0 ขึ้นไป')->assertSee('value="-500"', false);
        $this->post($url, $this->form(['detail' => 'ไม่ใช้วัสดุ', 'amount' => '0']))->assertSessionHasNoErrors();
    }

    public function test_an_entry_is_corrected_with_the_old_figures_kept_in_the_log(): void
    {
        $job = $this->job();
        $entry = $job->expenses()->create(['kind' => 'material', 'detail' => 'สี', 'amount' => 100, 'spent_on' => '2026-12-20']);
        $url = "/admin/work-orders/{$job->id}/expenses/{$entry->id}";
        $this->get("$url/edit")->assertOk()->assertSee('value="100.00"', false)->assertSee('ยกเลิกรายการ');
        $this->patch($url, $this->form(['amount' => '-1']))->assertRedirect("$url/edit")->assertSessionHasErrors('amount', null, 'expense');
        $this->patch($url, $this->form(['amount' => '120']))->assertRedirect("/admin/work-orders/{$job->id}#expenses");
        $this->assertSame('120.00', $entry->refresh()->amount);
        $log = AuditLog::where('module', 'work_order_expense')->where('action', 'update')->sole();
        $this->assertSame(['100.00', '120.00', $this->admin->id], [$log->old_values['amount'], $log->new_values['amount'], $log->user_id]);
        // An entry is reached only through its own job.
        $other = $this->job('SJW-B');
        $this->get("/admin/work-orders/{$other->id}/expenses/{$entry->id}/edit")->assertNotFound();
        $this->patch("/admin/work-orders/{$other->id}/expenses/{$entry->id}", $this->form())->assertNotFound();
        $this->post("/admin/work-orders/{$other->id}/expenses/{$entry->id}/cancel", ['confirm' => 1])->assertNotFound();
    }

    public function test_a_cancelled_entry_leaves_the_total_but_stays_on_record(): void
    {
        $job = $this->job();
        [$a, $b] = [2000, 550];
        foreach ([$a, $b] as $amount) {
            $job->expenses()->create(['kind' => 'material', 'detail' => "ของ $amount", 'amount' => $amount, 'spent_on' => '2026-12-20']);
        }
        [$first, $last] = $job->expenses->all();
        $url = "/admin/work-orders/{$job->id}/expenses";
        $this->post("$url/{$first->id}/cancel")->assertRedirect("$url/{$first->id}/edit?cancel=1")->assertSessionHasErrors('confirm', null, 'expense');
        $this->followingRedirects()->post("$url/{$first->id}/cancel")->assertSee('กดยืนยันก่อน')->assertDontSee('ยังไม่ได้บันทึก');
        $this->assertNull($first->refresh()->cancelled_at);
        $this->post("$url/{$first->id}/cancel", ['confirm' => 1])->assertRedirect("/admin/work-orders/{$job->id}#expenses");
        $this->get("/admin/work-orders/{$job->id}")->assertSeeInOrder(['550.00', 'กำไรประมาณ (บาท)', '9,450.00', 'รายการที่ยกเลิก (1)', 'ของ 2000', 'ยกเลิกโดย แอดมินตัวอย่าง', '22/12/2026 12:00']);

        // Someone else pressing later, or an edit from an old page, changes nothing.
        $this->travel(1)->hours();
        $this->actingAs(User::create(['name' => 'เจ้าของตัวอย่าง', 'email' => 'owner@example.test', 'password' => 'not-a-real-password', 'role' => 'super_admin', 'is_active' => true]));
        $this->post("$url/{$first->id}/cancel", ['confirm' => 1]);
        $this->patch("$url/{$first->id}", $this->form())->assertSessionHasErrors('cancelled', null, 'expense');
        $this->get("$url/{$first->id}/edit")->assertRedirect("/admin/work-orders/{$job->id}#expenses");
        $first->refresh();
        $this->assertSame(['2000.00', '12:00', $this->admin->id], [$first->amount, $first->cancelled_at->format('H:i'), $first->cancelled_by]);
        $this->assertSame(1, AuditLog::where('module', 'work_order_expense')->where('action', 'cancel')->count());

        // The last material entry gone brings the label back, on both pages.
        $this->post("$url/{$last->id}/cancel", ['confirm' => 1]);
        $this->get("/admin/work-orders/{$job->id}")->assertSeeInOrder(['ยังไม่ได้ใส่ค่าวัสดุ', '10,000.00'])->assertDontSee('กำไรประมาณ (บาท)');
        $this->get('/admin/owner-reports')->assertSee('1 ใบงานยังไม่ได้ใส่ค่าวัสดุ');
        // The name stays after the account is gone.
        $this->admin->delete();
        $this->get("/admin/work-orders/{$job->id}")->assertSee('ยกเลิกโดย แอดมินตัวอย่าง');
        $this->assertDatabaseCount('work_order_expenses', 2);
    }

    public function test_workers_and_guests_can_neither_open_nor_send_any_of_it(): void
    {
        $staff = User::create(['name' => 'ช่างสมมติ', 'email' => 'staff@example.test', 'password' => 'not-a-real-password', 'role' => 'staff', 'is_active' => true]);
        Employee::create(['name' => 'ช่างสมมติ', 'nickname' => 'เอก', 'user_id' => $staff->id, 'daily_wage' => 500, 'is_active' => true]);
        $job = $this->job('SJW-A', ['team_leader' => 'เอก']);
        $entry = $job->expenses()->create(['kind' => 'material', 'detail' => 'ความลับราคาสี', 'amount' => 7777, 'spent_on' => '2026-12-20']);
        $url = "/admin/work-orders/{$job->id}/expenses";
        $try = fn () => [$this->get("/admin/work-orders/{$job->id}"), $this->get("$url/{$entry->id}/edit"), $this->post($url, $this->form()), $this->patch("$url/{$entry->id}", $this->form()), $this->post("$url/{$entry->id}/cancel", ['confirm' => 1]), $this->get('/admin/owner-reports')];
        $this->actingAs($staff);
        foreach ($try() as $response) {
            $response->assertForbidden();
        }
        foreach (['/staff', '/staff/work-orders'] as $page) {
            $this->get($page)->assertOk()->assertSee('SJW-A')->assertDontSee('ความลับราคาสี')->assertDontSee('7,777')->assertDontSee('ค่าวัสดุ');
        }
        auth()->logout();
        foreach ($try() as $response) {
            $response->assertRedirect('/login');
        }
        $this->assertDatabaseCount('work_order_expenses', 1);
        $this->assertSame(['7777.00', null], [$entry->refresh()->amount, $entry->cancelled_at]);
    }

    private function assertKept(WorkOrder $job, string $reason): void
    {
        $this->delete("/admin/work-orders/{$job->id}")->assertRedirect("/admin/work-orders/{$job->id}/edit")->assertSessionHasErrors('work_order');
        $this->get("/admin/work-orders/{$job->id}/edit")->assertOk()->assertSee("ลบใบงาน {$job->work_order_no} ไม่ได้ เพราะมี{$reason}")->assertSee('ให้เปลี่ยนสถานะเป็น "ยกเลิก" แทน');
        $this->assertModelExists($job);
    }

    public function test_a_job_with_expenses_even_cancelled_ones_cannot_be_deleted(): void
    {
        $job = $this->job();
        $entry = $job->expenses()->create(['kind' => 'material', 'detail' => 'สี', 'amount' => 100, 'spent_on' => '2026-12-20']);
        $this->assertKept($job, 'รายการค่าใช้จ่าย');
        $entry->update(['cancelled_at' => now(), 'cancelled_by_name' => 'แอดมินตัวอย่าง']);
        $this->assertKept($job, 'รายการค่าใช้จ่าย');
        $this->assertModelExists($entry);
    }

    public function test_a_job_with_work_time_cannot_be_deleted(): void
    {
        $worker = Employee::create(['name' => 'ช่างสมมติ', 'nickname' => 'เอก', 'daily_wage' => 500, 'is_active' => true]);
        // Each of these alone is work time; the first two are all that days before clock segments have.
        foreach ([AttendanceRecord::class, DailyWorkSummary::class, WorkSegment::class] as $i => $model) {
            $job = $this->job("SJW-$i");
            $time = $model::create(['employee_id' => $worker->id, 'work_order_id' => $job->id, 'work_date' => '2026-12-21'] + ($model === WorkSegment::class ? ['started_at' => '2026-12-21 08:00'] : []));
            $this->assertKept($job, 'เวลาทำงานของช่าง');
            $this->assertSame($job->id, (int) $time->refresh()->work_order_id);
        }
        $job->expenses()->create(['kind' => 'other', 'detail' => 'ค่าน้ำมันรถ', 'amount' => 100, 'spent_on' => '2026-12-20']);
        $this->assertKept($job, 'รายการค่าใช้จ่ายและเวลาทำงานของช่าง');
    }

    public function test_an_empty_job_can_still_be_deleted(): void
    {
        $other = $this->job('SJW-B');
        $other->expenses()->create(['kind' => 'material', 'detail' => 'สี', 'amount' => 100, 'spent_on' => '2026-12-20']);
        $job = $this->job();
        $this->delete("/admin/work-orders/{$job->id}")->assertRedirect('/admin/work-orders')->assertSessionHasNoErrors()->assertSessionHas('success', 'ลบใบงานแล้ว');
        $this->assertModelMissing($job);
        $this->assertModelExists($other);
    }

    public function test_the_database_itself_refuses_to_lose_expenses_with_a_job(): void
    {
        $job = $this->job();
        $job->expenses()->create(['kind' => 'material', 'detail' => 'สี', 'amount' => 100, 'spent_on' => '2026-12-20']);
        $this->assertThrows(fn () => $job->delete(), QueryException::class);
        $this->assertDatabaseCount('work_order_expenses', 1);
    }
}
