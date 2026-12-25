<?php

namespace Tests\Feature;

use App\Models\{AuditLog, Quotation, QuoteDocument, SiteSetting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuoteAdminTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'admin'): User
    {
        return User::create(['name' => 'ผู้ใช้ตัวอย่าง', 'email' => uniqid().'@example.test', 'password' => 'not-a-real-password', 'role' => $role, 'is_active' => true]);
    }

    private function draft(): QuoteDocument
    {
        $request = Quotation::create(['quotation_no' => 'SJQ-'.uniqid(), 'name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000', 'status' => 'new']);
        $this->post("/admin/quotations/{$request->id}/quote")->assertRedirect("/admin/quotes/".QuoteDocument::latest('id')->value('id'));

        return $request->quotes()->sole();
    }

    private function input(array $change = []): array
    {
        return $change + [
            'action' => 'save', 'customer_name' => 'ลูกค้าตัวอย่าง', 'discount_type' => 'baht', 'discount_value' => '100', 'deposit_percent' => '50',
            'valid_until' => now()->addDays(10)->toDateString(), 'lines' => [5 => ['name' => 'ทาสีผนัง', 'unit' => 'sqm', 'quantity' => '10', 'price' => '120.50']],
        ];
    }

    public function test_an_admin_writes_and_sends_a_quotation(): void
    {
        $this->actingAs($this->user());
        $quote = $this->draft();
        $this->get("/admin/quotes/{$quote->id}")->assertOk()->assertSee('QT-')->assertSee('value="70"', false);
        $this->put("/admin/quotes/{$quote->id}", $this->input(['total' => '1']))->assertSessionHasNoErrors();
        $this->assertSame([110500, 55250, 'draft'], [$quote->fresh()->total, $quote->fresh()->deposit, $quote->fresh()->status]);
        $this->get("/admin/quotes/{$quote->id}")->assertSee('120.5');

        $this->put("/admin/quotes/{$quote->id}", $this->input(['action' => 'send']))->assertSessionHasNoErrors()->assertSessionHas('quote_token');
        $this->assertSame('sent', $quote->fresh()->status);
        $this->put("/admin/quotes/{$quote->id}", $this->input(['discount_value' => '0']))->assertSessionHasErrors('quote');
        $this->assertSame(110500, $quote->fresh()->total);

        $this->post("/admin/quotes/{$quote->id}/revise")->assertRedirect('/admin/quotes/'.($quote->id + 1));
        $this->get('/admin/quotes/'.($quote->id + 1))->assertOk()->assertSee('ฉบับที่ 2');
        $this->get('/admin/quotations')->assertOk()->assertSee($quote->number);
        $this->get("/admin/quotations/{$quote->quotation_id}")->assertOk()->assertSee($quote->number);
        $this->assertSame(1, AuditLog::where(['module' => 'quote', 'action' => 'send'])->count());
    }

    public function test_the_link_is_shown_once_and_can_be_replaced_or_ended(): void
    {
        $this->actingAs($this->user());
        $quote = $this->draft();
        $page = $this->followingRedirects()->put("/admin/quotes/{$quote->id}", $this->input(['action' => 'send']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#/q/[A-Za-z0-9]{64}#', $page);
        $this->assertDoesNotMatchRegularExpression('#/q/[A-Za-z0-9]{64}#', $this->get("/admin/quotes/{$quote->id}")->getContent());

        $old = $quote->fresh()->token_hash;
        $this->post("/admin/quotes/{$quote->id}/link")->assertRedirect("/admin/quotes/{$quote->id}");
        $this->assertNotSame($old, $quote->fresh()->token_hash);
        $this->delete("/admin/quotes/{$quote->id}/link")->assertRedirect("/admin/quotes/{$quote->id}");
        $this->assertNull($quote->fresh()->token_hash);
    }

    public function test_wrong_lines_are_refused_and_what_was_typed_is_kept(): void
    {
        $this->actingAs($this->user());
        $quote = $this->draft();
        foreach ([['price' => '-1'], ['price' => '1.005'], ['price' => '1e5'], ['quantity' => '0'], ['unit' => 'kg'], ['name' => '']] as $wrong) {
            $this->put("/admin/quotes/{$quote->id}", $this->input(['lines' => [5 => $wrong + ['name' => 'งานที่พิมพ์ไว้', 'unit' => 'm', 'quantity' => '1', 'price' => '1']]]))
                ->assertSessionHasErrors('lines.5.'.array_key_first($wrong));
        }
        foreach ([['lines' => []], ['deposit_percent' => '101'], ['valid_until' => now()->subDay()->toDateString()], ['discount_value' => '-5'], ['discount_type' => 'percent', 'discount_value' => '100.01']] as $wrong) {
            $this->put("/admin/quotes/{$quote->id}", $this->input($wrong))->assertSessionHasErrors(array_key_last($wrong));
        }
        $this->from("/admin/quotes/{$quote->id}")->followingRedirects()
            ->put("/admin/quotes/{$quote->id}", $this->input(['lines' => [5 => ['name' => 'งานที่พิมพ์ไว้', 'unit' => 'm', 'quantity' => '', 'price' => '1']]]))
            ->assertSee('งานที่พิมพ์ไว้')->assertSee('กรอกจำนวนมากกว่า 0');
        $this->assertSame(0, $quote->fresh()->total);
    }

    public function test_only_admins_reach_quotations(): void
    {
        $this->actingAs($this->user());
        $quote = $this->draft();
        $this->actingAs($this->user('staff'));
        $this->get("/admin/quotes/{$quote->id}")->assertForbidden();
        $this->put("/admin/quotes/{$quote->id}", $this->input())->assertForbidden();
        auth()->logout();
        $this->get("/admin/quotes/{$quote->id}")->assertRedirect('/login');
    }

    public function test_the_settings_hold_the_defaults_and_vat_needs_a_tax_number(): void
    {
        $this->actingAs($this->user('super_admin'));
        $settings = ['quote_valid_days' => '45', 'quote_deposit_percent' => '60', 'vat_registered' => '1', 'vat_rate' => '7', 'tax_id' => ''];
        $this->patch('/admin/settings', $settings)->assertSessionHasErrors('tax_id');
        $this->patch('/admin/settings', ['quote_deposit_percent' => '101'] + $settings)->assertSessionHasErrors('quote_deposit_percent');
        $this->assertNull(SiteSetting::get('vat_registered'));
        $this->get('/admin/quotes/'.$this->draft()->id)->assertDontSee('VAT');

        $this->patch('/admin/settings', ['tax_id' => '0000000000000'] + $settings)->assertSessionHasNoErrors();
        $quote = $this->draft();
        $this->assertSame([60, 700, now()->addDays(45)->toDateString()], [$quote->deposit_percent, $quote->vat_rate, $quote->valid_until->toDateString()]);
        $this->get("/admin/quotes/{$quote->id}")->assertSee('คิด VAT 7%');
        $this->assertSame(1, AuditLog::where('module', 'quote_settings')->count());
        $this->get('/admin/settings')->assertOk()->assertSee('name="quote_valid_days"', false);
    }

    public function test_old_terms_do_not_contradict_the_last_day(): void
    {
        SiteSetting::put('quotation_terms', 'ใบเสนอราคามีอายุ 15 วัน\nราคารวมค่าแรง');
        $this->actingAs($this->user());
        $this->assertSame('ราคารวมค่าแรง', $this->draft()->terms);
    }
}
