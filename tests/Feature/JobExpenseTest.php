<?php

namespace Tests\Feature;

use App\Models\{Employee, User, WorkOrder, WorkOrderExpense};
use App\Support\Payroll;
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
}
