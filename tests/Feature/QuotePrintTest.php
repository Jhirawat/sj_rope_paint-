<?php

namespace Tests\Feature;

use App\Models\{Quotation, QuoteDocument, SiteSetting, User};
use App\Support\{Quote, ThaiBaht};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuotePrintTest extends TestCase
{
    use RefreshDatabase;

    private function draft(array $change = []): QuoteDocument
    {
        $request = Quotation::create(['quotation_no' => 'SJQ-'.uniqid(), 'name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000', 'status' => 'new']);

        return Quote::save(Quote::draft($request), $change + ['customer_name' => 'ลูกค้าตัวอย่าง', 'discount_type' => 'baht', 'discount_value' => '0', 'deposit_percent' => '70',
            'valid_until' => now()->addDays(30)->toDateString(), 'lines' => [['name' => 'ทาสี <ผนัง>', 'unit' => 'sqm', 'quantity' => '10', 'price' => '1000']]]);
    }

    public function test_amounts_are_written_in_thai_words(): void
    {
        foreach ([12500000 => 'หนึ่งแสนสองหมื่นห้าพันบาทถ้วน', 2112150 => 'สองหมื่นหนึ่งพันหนึ่งร้อยยี่สิบเอ็ดบาทห้าสิบสตางค์', 1000000100 => 'สิบล้านหนึ่งบาทถ้วน', 1101 => 'สิบเอ็ดบาทหนึ่งสตางค์', 50 => 'ศูนย์บาทห้าสิบสตางค์'] as $satang => $words) {
            $this->assertSame($words, ThaiBaht::words($satang));
        }
    }

    public function test_the_company_text_stays_as_it_was_when_sent(): void
    {
        SiteSetting::put('quotation_company_info', 'บริษัทตัวอย่าง\nที่อยู่เดิม');
        $admin = User::create(['name' => 'แอดมินตัวอย่าง', 'email' => 'admin@example.test', 'password' => 'not-a-real-password', 'role' => 'admin', 'is_active' => true]);
        $doc = $this->draft();
        $this->actingAs($admin)->get("/admin/quotes/{$doc->id}/print")->assertOk()->assertSee('ร่าง ยังไม่ใช่ใบเสนอราคา')->assertSee('ที่อยู่เดิม');
        Quote::send($doc);
        SiteSetting::put('quotation_company_info', 'ที่อยู่ใหม่');
        $this->get("/admin/quotes/{$doc->id}/print")->assertOk()->assertSee('ที่อยู่เดิม')->assertDontSee('ที่อยู่ใหม่')->assertDontSee('ร่าง ยังไม่ใช่')
            ->assertSee('หนึ่งหมื่นบาทถ้วน')->assertSee('ทาสี <ผนัง>')->assertSee(Quote::DEPOSIT_REASON)->assertDontSee('VAT');
    }

    public function test_the_customer_prints_through_the_link_only_while_it_works(): void
    {
        $doc = $this->draft();
        $token = Quote::send($doc);
        $this->get("/q/$token")->assertSee("/q/$token/print", false);
        $this->get("/q/$token/print")->assertOk()->assertSee($doc->number)->assertHeader('X-Robots-Tag')->assertHeader('Referrer-Policy', 'no-referrer');
        Quote::answer($token, 1, 'accept', 'ผู้รับตัวอย่าง', null);
        $this->get("/q/$token/print")->assertOk()->assertSee('ผู้รับตัวอย่าง');
        Quote::endLink($doc);
        $this->get("/q/$token/print")->assertNotFound()->assertDontSee($doc->number);
        $this->get("/admin/quotes/{$doc->id}/print")->assertRedirect('/login');
    }
}
