<?php

namespace Tests\Feature;

use App\Models\{Customer, Quotation, QuoteDocument, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A customer who rings: the admin starts the quotation from the list. */
class QuoteByPhoneTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'admin'): User
    {
        return User::create(['name' => 'ผู้ใช้ตัวอย่าง', 'email' => uniqid().'@example.test', 'password' => 'not-a-real-password', 'role' => $role, 'is_active' => true]);
    }

    private function input(array $change = []): array
    {
        return $change + ['form_key' => (string) Str::uuid(), 'name' => 'ลูกค้าโทรมา', 'phone' => '0800000000', 'location' => 'อาคารตัวอย่าง บี', 'details_short' => 'ซ่อมรอยร้าว'];
    }

    public function test_four_fields_lead_straight_to_the_draft(): void
    {
        $this->actingAs($this->user());
        $this->get('/admin/quotations')->assertOk()->assertSee('สร้างใบเสนอราคา')->assertSee('name="form_key"', false);
        $response = $this->post('/admin/quotations', $this->input())->assertSessionHasNoErrors();
        $request = Quotation::sole();
        $quote = QuoteDocument::sole();
        $response->assertRedirect("/admin/quotes/{$quote->id}");
        $this->assertMatchesRegularExpression('/^SJQ-\d{8}-\d{4}$/', $request->quotation_no);
        $this->assertSame(['contacted', 'ลูกค้าโทรมา', '0800000000'], [$request->status, $request->name, $request->phone]);
        $this->assertSame(['draft', 'ลูกค้าโทรมา', 'อาคารตัวอย่าง บี', 'ซ่อมรอยร้าว'], [$quote->status, $quote->customer_name, $quote->site, $quote->job]);
        $this->assertSame($request->customer_id, Customer::sole()->id);
    }

    public function test_pressing_twice_makes_one(): void
    {
        $this->actingAs($this->user());
        $input = $this->input();
        $first = $this->post('/admin/quotations', $input)->headers->get('Location');
        $this->assertSame($first, $this->post('/admin/quotations', $input)->headers->get('Location'));
        $this->assertSame([1, 1, 1], [Quotation::count(), QuoteDocument::count(), Customer::count()]);

        // Going back and typing another customer into the same form is a new quotation, never the first customer's.
        $this->post('/admin/quotations', ['name' => 'ลูกค้าอีกราย', 'phone' => '0800000001'] + $input)->assertSessionHasNoErrors();
        $this->assertSame(['ลูกค้าโทรมา', 'ลูกค้าอีกราย'], QuoteDocument::orderBy('id')->pluck('customer_name')->all());
    }

    public function test_a_known_number_keeps_the_customer_as_it_is(): void
    {
        $this->actingAs($this->user());
        $known = Customer::create(['name' => 'ลูกค้าเดิม', 'phone' => '0800000000', 'line_id' => 'example-line', 'address' => 'ที่อยู่เดิม']);
        $before = $known->fresh()->toArray();
        $this->post('/admin/quotations', $this->input())->assertSessionHas('success', fn ($text) => str_contains($text, 'ลูกค้าเดิม'));
        $this->assertSame($before, Customer::sole()->toArray());
        $this->assertSame([$known->id, 'ลูกค้าโทรมา'], [Quotation::sole()->customer_id, Quotation::sole()->name]);
    }

    public function test_wrong_input_makes_nothing_and_opens_the_form_again(): void
    {
        $this->actingAs($this->user());
        $this->from('/admin/quotations')->post('/admin/quotations', $this->input(['name' => '', 'phone' => 'ไม่มี', 'location' => '', 'details_short' => '']))
            ->assertRedirect('/admin/quotations')->assertSessionHasErrors(['name', 'phone', 'location', 'details_short'], null, 'phoneQuote');
        $this->get('/admin/quotations')->assertSee('กรอกเบอร์โทร');
        $this->post('/admin/quotations', $this->input(['form_key' => '']))->assertSessionHasErrors('form_key', null, 'phoneQuote');
        $this->assertSame([0, 0, 0], [Quotation::count(), QuoteDocument::count(), Customer::count()]);
    }

    public function test_only_admins_can_make_one(): void
    {
        $this->post('/admin/quotations', $this->input())->assertRedirect('/login');
        $this->actingAs($this->user('staff'))->post('/admin/quotations', $this->input())->assertForbidden();
        $this->assertSame(0, Quotation::count());
    }
}
