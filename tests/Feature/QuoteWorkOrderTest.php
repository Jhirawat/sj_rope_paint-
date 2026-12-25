<?php

namespace Tests\Feature;

use App\Models\{Quotation, QuoteDocument, SiteSetting, User, WorkOrder};
use App\Support\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuoteWorkOrderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::create(['name' => 'แอดมินตัวอย่าง', 'email' => 'admin@example.test', 'password' => 'not-a-real-password', 'role' => 'admin', 'is_active' => true]));
    }

    private function request(): Quotation
    {
        return Quotation::create(['quotation_no' => 'SJQ-'.uniqid(), 'name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000', 'address' => '99 ถนนตัวอย่าง', 'status' => 'new']);
    }

    private function fill(QuoteDocument $draft, string $price, string $vat = '0'): QuoteDocument
    {
        return Quote::save($draft, ['customer_name' => 'ลูกค้าตัวอย่าง', 'discount_type' => 'baht', 'discount_value' => '100', 'deposit_percent' => '70', 'vat' => $vat,
            'valid_until' => now()->addDays(30)->toDateString(), 'lines' => [['name' => 'ทาสีผนังตัวอย่าง', 'unit' => 'sqm', 'quantity' => '10', 'price' => $price]]]);
    }

    public function test_only_an_accepted_quotation_becomes_a_work_order_and_only_once(): void
    {
        $doc = $this->fill(Quote::draft($request = $this->request()), '1000');
        $this->post("/admin/quotations/{$request->id}/create-work-order")->assertSessionHasErrors('quote');
        $token = Quote::send($doc);
        $this->post("/admin/quotes/{$doc->id}/work-order")->assertSessionHasErrors('quote');
        $this->assertSame(0, WorkOrder::count());

        Quote::answer($token, 1, 'accept', 'ผู้รับตัวอย่าง', null);
        $this->get("/admin/quotes/{$doc->id}")->assertSee('สร้างใบงาน');
        $this->post("/admin/quotes/{$doc->id}/work-order")->assertRedirect('/admin/work-orders/'.($id = WorkOrder::sole()->id));
        $this->post("/admin/quotes/{$doc->id}/work-order")->assertRedirect("/admin/work-orders/$id");
        $this->post("/admin/quotations/{$request->id}/create-work-order")->assertRedirect("/admin/work-orders/$id");

        $order = WorkOrder::sole();
        $this->assertEquals(9900, $order->income_amount);
        $this->assertSame([$doc->id, $request->id, 'waiting_start'], [$order->quote_document_id, $order->quotation_id, $order->status]);
        $this->assertSame(1, $order->statusLogs()->count());
        foreach (['', '/edit'] as $page) $this->get("/admin/work-orders/$id$page")->assertOk()->assertSee('ทาสีผนังตัวอย่าง')->assertSee('9,900.00');
        $this->get("/admin/work-orders/$id/print")->assertOk()->assertSee('ทาสีผนังตัวอย่าง')->assertDontSee('9,900.00');
        $this->get("/admin/quotations/{$request->id}")->assertOk()->assertSee($order->work_order_no);
    }

    public function test_income_leaves_out_vat(): void
    {
        SiteSetting::put('vat_registered', '1');
        SiteSetting::put('tax_id', '0000000000000');
        $doc = $this->fill(Quote::draft($this->request()), '1000', '1');
        Quote::answer(Quote::send($doc), 1, 'accept', 'ผู้รับตัวอย่าง', null);
        $this->post("/admin/quotes/{$doc->id}/work-order");
        $this->assertSame(1059300, $doc->fresh()->total);
        $this->assertEquals(9900, WorkOrder::sole()->income_amount);
    }

    public function test_a_newer_accepted_revision_updates_the_same_work_order_when_the_admin_says_so(): void
    {
        $doc = $this->fill(Quote::draft($this->request()), '1000');
        $token = Quote::send($doc);
        Quote::answer($token, 1, 'accept', 'ผู้รับตัวอย่าง', null);
        $this->post("/admin/quotes/{$doc->id}/work-order");
        WorkOrder::sole()->update(['admin_note' => 'หมายเหตุเดิม', 'status' => 'working']);
        $new = $this->fill(Quote::revise($doc), '2000');
        Quote::send($new);
        Quote::answer($token, 2, 'accept', 'ผู้รับตัวอย่าง', null);
        $this->assertEquals(9900, WorkOrder::sole()->income_amount);

        $this->post("/admin/quotes/{$doc->id}/work-order")->assertSessionHasErrors('quote');
        $this->get("/admin/quotes/{$new->id}")->assertSee('อัปเดตใบงาน');
        $this->post("/admin/quotes/{$new->id}/work-order")->assertSessionHasNoErrors();
        $order = WorkOrder::sole();
        $this->assertEquals([19900, $new->id, 'หมายเหตุเดิม', 'working'], [$order->income_amount, $order->quote_document_id, $order->admin_note, $order->status]);
    }

    public function test_work_orders_made_the_old_way_still_open_and_can_be_edited(): void
    {
        $request = $this->request();
        $old = WorkOrder::create(['work_order_no' => 'SJW-20260101-0001', 'quotation_id' => $request->id, 'customer_name' => 'ลูกค้าเดิม', 'phone' => '0800000000', 'income_amount' => 500, 'status' => 'pending_survey']);
        foreach (['', '/edit', '/print'] as $page) $this->get("/admin/work-orders/{$old->id}$page")->assertOk()->assertSee('ลูกค้าเดิม');
        $this->patch("/admin/work-orders/{$old->id}", ['customer_name' => 'ลูกค้าแก้แล้ว', 'phone' => '0800000000', 'status' => 'working'])->assertSessionHasNoErrors();
        $this->assertSame(['ลูกค้าแก้แล้ว', 'working'], [$old->fresh()->customer_name, $old->fresh()->status]);
        $this->assertEquals(500, $old->fresh()->income_amount);
        $this->post("/admin/quotations/{$request->id}/create-work-order")->assertRedirect("/admin/work-orders/{$old->id}")->assertSessionHasNoErrors();
        $this->get("/admin/quotations/{$request->id}")->assertOk()->assertSee('SJW-20260101-0001');
    }
}
