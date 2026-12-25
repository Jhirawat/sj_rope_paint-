<?php

namespace Tests\Feature;

use App\Models\{AdminNotification, AuditLog, Quotation, QuoteDocument};
use App\Support\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuoteLinkTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{QuoteDocument, string} */
    private function sent(): array
    {
        $request = Quotation::create(['quotation_no' => 'SJQ-'.uniqid(), 'name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000', 'status' => 'new']);
        $doc = $this->fill(Quote::draft($request));

        return [$doc, Quote::send($doc)];
    }

    private function fill(QuoteDocument $draft, string $price = '1000'): QuoteDocument
    {
        return Quote::save($draft, ['customer_name' => 'ลูกค้าตัวอย่าง', 'discount_type' => 'baht', 'discount_value' => '0', 'deposit_percent' => '70',
            'valid_until' => now()->addDays(30)->toDateString(), 'lines' => [['name' => 'ทาสีผนัง', 'unit' => 'sqm', 'quantity' => '10', 'price' => $price]]]);
    }

    private function answer(string $token, array $data)
    {
        return $this->post("/q/$token", $data + ['revision' => 1]);
    }

    public function test_the_customer_sees_the_price_the_deposit_and_why(): void
    {
        [$doc, $token] = $this->sent();
        $page = $this->get("/q/$token")->assertOk()
            ->assertSee('10,000.00')->assertSee('7,000.00')->assertSee(Quote::DEPOSIT_REASON)
            ->assertSee('รับราคานี้')->assertSee('ขอแก้ราคา')->assertSee('ไม่รับ')->assertDontSee('VAT');
        $page->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->assertDatabaseCount('visitor_logs', 0);
    }

    public function test_only_a_page_open_in_a_browser_counts_as_seen(): void
    {
        [$doc, $token] = $this->sent();
        $this->withHeader('User-Agent', 'facebookexternalhit/1.1;line-poker/1.0')->get("/q/$token")->assertOk()->assertSee("/q/$token/seen", false);
        $this->assertNull($doc->fresh()->viewed_at, 'A link preview only fetches the page.');

        $this->travelTo('2026-12-26 09:00:00');
        $this->post("/q/$token/seen", ['revision' => 2])->assertNoContent();
        $this->assertNull($doc->fresh()->viewed_at, 'Another revision was on the screen.');
        $this->post("/q/$token/seen", ['revision' => 1])->assertNoContent()->assertHeader('X-Robots-Tag');
        $this->travelTo('2026-12-26 09:05:00');
        $this->post("/q/$token/seen", ['revision' => 1])->assertNoContent();
        $this->assertSame('2026-12-26 09:00:00', $doc->fresh()->viewed_at->toDateTimeString());
        $this->assertSame('sent', $doc->fresh()->status);
    }

    public function test_an_admin_looking_at_the_link_is_not_the_customer(): void
    {
        [$doc, $token] = $this->sent();
        $this->actingAs(\App\Models\User::create(['name' => 'แอดมินตัวอย่าง', 'email' => 'admin@example.test', 'password' => 'not-a-real-password', 'role' => 'admin', 'is_active' => true]));
        $this->get("/q/$token")->assertOk()->assertDontSee("/q/$token/seen", false);
        $this->post("/q/$token/seen", ['revision' => 1])->assertNoContent();
        $this->assertNull($doc->fresh()->viewed_at);
    }

    public function test_the_seen_signal_is_limited_and_never_stops_the_customer(): void
    {
        [$doc, $token] = $this->sent();
        for ($i = 0; $i < 10; $i++) $this->post("/q/$token/seen", ['revision' => 1])->assertNoContent();
        $this->post("/q/$token/seen", ['revision' => 1])->assertTooManyRequests();
        $this->get("/q/$token")->assertOk();
        $this->answer($token, ['answer' => 'accept', 'name' => 'ผู้รับตัวอย่าง']);
        $this->assertSame('accepted', $doc->fresh()->status);

        $this->post('/q/'.str_repeat('a', 64).'/seen', ['revision' => 1])->assertNoContent();
        [$ended, $token] = $this->sent();
        $this->travelTo($ended->valid_until->addDay());
        $this->post("/q/$token/seen", ['revision' => 1])->assertNoContent();
        $this->assertNull($ended->fresh()->viewed_at);
    }

    public function test_accepting_twice_counts_once(): void
    {
        [$doc, $token] = $this->sent();
        $this->answer($token, ['answer' => 'accept', 'name' => ''])->assertSessionHasErrors('name');
        $this->assertSame('sent', $doc->fresh()->status);

        $this->travelTo('2026-12-26 10:15:00');
        $this->answer($token, ['answer' => 'accept', 'name' => 'ผู้รับตัวอย่าง'])->assertRedirect("/q/$token");
        $this->travelTo('2026-12-26 10:20:00');
        $this->answer($token, ['answer' => 'accept', 'name' => 'คนที่สอง'])->assertRedirect("/q/$token")->assertSessionHasNoErrors();
        $this->answer($token, ['answer' => 'decline'])->assertRedirect("/q/$token");

        $doc->refresh();
        $this->assertSame(['accepted', 'ผู้รับตัวอย่าง', '2026-12-26 10:15:00'], [$doc->status, $doc->answer_name, $doc->answered_at->toDateTimeString()]);
        $this->assertSame('accepted', $doc->quotation->status);
        $this->assertSame(1, AdminNotification::where('type', 'quote_accepted')->count());
        $this->assertSame(1, AuditLog::where(['module' => 'quote', 'action' => 'accept'])->count());
        $this->get("/q/$token")->assertOk()->assertSee('รับราคาแล้ว')->assertDontSee('รับราคานี้');
    }

    public function test_the_customer_can_ask_for_a_change_or_say_no(): void
    {
        [$doc, $token] = $this->sent();
        $this->answer($token, ['answer' => 'revise', 'note' => ' '])->assertSessionHasErrors('note');
        $this->answer($token, ['answer' => 'revise', 'note' => 'ขอตัดรายการ <b>'])->assertSessionHasNoErrors();
        $this->assertSame(['revise', 'ขอตัดรายการ <b>'], [$doc->fresh()->status, $doc->fresh()->answer_note]);
        $this->answer($token, ['answer' => 'accept', 'name' => 'ผู้รับตัวอย่าง']);
        $this->assertSame('revise', $doc->fresh()->status);

        [$other, $token] = $this->sent();
        $this->answer($token, ['answer' => 'decline'])->assertSessionHasNoErrors();
        $this->assertSame(['declined', 'rejected'], [$other->fresh()->status, $other->quotation->fresh()->status]);
        $this->get("/q/$token")->assertOk()->assertDontSee('รับราคานี้');
        $this->answer($token, ['answer' => 'pay'])->assertSessionHasErrors('answer');
    }

    public function test_only_the_revision_on_the_screen_can_be_accepted(): void
    {
        [$first, $token] = $this->sent();
        $this->get("/q/$token")->assertSee('10,000.00');
        $second = $this->fill(Quote::revise($first), '900');
        Quote::send($second);

        $this->answer($token, ['answer' => 'accept', 'name' => 'ผู้รับตัวอย่าง', 'revision' => 1])->assertRedirect("/q/$token")->assertSessionHas('notice');
        $this->assertSame(['superseded', 'sent'], [$first->fresh()->status, $second->fresh()->status]);
        $this->get("/q/$token")->assertSee('9,000.00')->assertSee('ฉบับที่ 2');
        $this->answer($token, ['answer' => 'accept', 'name' => 'ผู้รับตัวอย่าง', 'revision' => 2]);
        $this->assertSame('accepted', $second->fresh()->status);
    }

    public function test_an_accepted_price_stays_until_the_new_one_is_accepted(): void
    {
        [$first, $token] = $this->sent();
        $this->answer($token, ['answer' => 'accept', 'name' => 'ผู้รับตัวอย่าง']);
        $second = $this->fill(Quote::revise($first), '900');
        Quote::send($second);
        $this->assertSame('accepted', $first->fresh()->status);
        $this->get("/q/$token")->assertSee('ฉบับที่ 1 ที่รับไว้ยังมีผล');
        $this->answer($token, ['answer' => 'accept', 'name' => 'ผู้รับตัวอย่าง', 'revision' => 2]);
        $this->assertSame(['superseded', 'accepted'], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertSame(1000000, $first->fresh()->total);
    }

    public function test_expired_ended_and_wrong_links_cannot_be_used(): void
    {
        [$doc, $token] = $this->sent();
        $this->travelTo($doc->valid_until->setTime(23, 59));
        $this->get("/q/$token")->assertOk();
        $this->travelTo($doc->valid_until->addDay());
        $this->get("/q/$token")->assertStatus(410)->assertSee('หมดอายุแล้ว')->assertDontSee('10,000.00');
        $this->answer($token, ['answer' => 'accept', 'name' => 'ผู้รับตัวอย่าง']);
        $this->assertSame('sent', $doc->fresh()->status);
        $this->travelBack();

        [$doc, $token] = $this->sent();
        Quote::endLink($doc);
        $this->get("/q/$token")->assertNotFound()->assertSee('ลิงก์นี้ใช้ไม่ได้แล้ว')->assertHeader('X-Robots-Tag');
        $this->answer($token, ['answer' => 'accept', 'name' => 'ผู้รับตัวอย่าง'])->assertNotFound();
        $this->assertSame('sent', $doc->fresh()->status);
        $this->get('/q/'.str_repeat('a', 64))->assertNotFound()->assertSee('ลิงก์นี้ใช้ไม่ได้แล้ว');
    }

    public function test_opening_and_pressing_are_limited(): void
    {
        [, $token] = $this->sent();
        for ($i = 0; $i < 10; $i++) $this->answer($token, ['answer' => 'accept', 'name' => ''])->assertRedirect();
        $this->answer($token, ['answer' => 'accept', 'name' => 'ผู้รับตัวอย่าง'])->assertTooManyRequests();
        for ($i = 0; $i < 30; $i++) $this->get("/q/$token")->assertOk();
        $this->get("/q/$token")->assertTooManyRequests();
    }
}
