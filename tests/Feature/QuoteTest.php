<?php

namespace Tests\Feature;

use App\Models\{Quotation, QuoteDocument, SiteSetting};
use App\Support\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class QuoteTest extends TestCase
{
    use RefreshDatabase;

    private function request(): Quotation
    {
        return Quotation::create(['quotation_no' => 'SJQ-'.uniqid(), 'name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000', 'location' => 'อาคารตัวอย่าง', 'address' => '99 ถนนตัวอย่าง', 'status' => 'new']);
    }

    private function input(array $change = []): array
    {
        return $change + [
            'customer_name' => 'ลูกค้าตัวอย่าง', 'site' => 'อาคารตัวอย่าง', 'job' => 'ทาสีภายนอก', 'terms' => 'เงื่อนไขตัวอย่าง',
            'discount_type' => 'baht', 'discount_value' => '3600', 'deposit_percent' => '70', 'valid_until' => now()->addDays(30)->toDateString(),
            'lines' => [
                ['name' => 'ทาสีผนัง', 'unit' => 'sqm', 'quantity' => '850', 'price' => '120'],
                ['name' => 'ยาแนว', 'unit' => 'm', 'quantity' => '140', 'price' => '90'],
                ['name' => 'อุดรอยร้าว', 'unit' => 'point', 'quantity' => '24', 'price' => '250'],
                ['name' => 'ติดตั้งอุปกรณ์', 'unit' => 'lump', 'quantity' => '9', 'price' => '8000'],
            ],
        ];
    }

    private function draft(array $change = []): QuoteDocument
    {
        return Quote::save(Quote::draft($this->request()), $this->input($change));
    }

    private function refused(callable $do): void
    {
        try {
            $do();
        } catch (ValidationException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('This should have been refused.');
    }

    public function test_a_new_quotation_starts_with_thirty_days_and_a_seventy_percent_deposit(): void
    {
        $this->travelTo('2026-12-25 10:00');
        $draft = Quote::draft($request = $this->request());

        $this->assertSame(['QT-2612-0001', 1, 'draft', 70], [$draft->number, $draft->revision, $draft->status, $draft->deposit_percent]);
        $this->assertSame('2027-01-24', $draft->valid_until->toDateString());
        $this->assertSame(0, $draft->vat_rate);
        $this->assertTrue($draft->is(Quote::draft($request)), 'Pressing twice opens the same draft.');
    }

    public function test_the_server_adds_up_in_whole_satang(): void
    {
        $doc = $this->draft(['total' => '1', 'subtotal' => 1]);

        $this->assertSame([12860000, 360000, 0, 12500000, 8750000], [$doc->subtotal, $doc->discount, $doc->vat, $doc->total, $doc->deposit]);
        $this->assertSame(100, $doc->lines[3]->quantity, 'A lump sum is always one.');
    }

    public function test_half_a_satang_is_rounded_up_and_percent_discounts_are_exact(): void
    {
        $doc = $this->draft(['discount_type' => 'percent', 'discount_value' => '12.5', 'deposit_percent' => '33', 'lines' => [
            ['name' => 'ก', 'unit' => 'm', 'quantity' => '0.35', 'price' => '0.10'], // 3.5 satang
            ['name' => 'ข', 'unit' => 'm', 'quantity' => '3', 'price' => '1.15'],    // 1.15 has no exact float
        ]]);

        $this->assertSame([4, 345], $doc->lines->pluck('amount')->all());
        $this->assertSame([349, 44, 305, 101], [$doc->subtotal, $doc->discount, $doc->total, $doc->deposit]);
    }

    public function test_vat_is_only_added_for_a_registered_business(): void
    {
        $this->assertSame(0, $this->draft(['vat' => '1'])->vat);

        SiteSetting::put('vat_registered', '1');
        SiteSetting::put('tax_id', '0000000000000');
        $doc = $this->draft(['vat' => '1']);
        $this->assertSame([700, 875000, 13375000, 9362500], [$doc->vat_rate, $doc->vat, $doc->total, $doc->deposit]);
        $this->assertSame(0, $this->draft(['vat' => '0'])->vat);
    }

    public function test_a_discount_cannot_be_more_than_the_price(): void
    {
        $this->refused(fn () => $this->draft(['discount_value' => '128600']));
        $this->refused(fn () => $this->draft(['discount_type' => 'percent', 'discount_value' => '101']));
        $this->refused(fn () => $this->draft(['lines' => [['name' => 'ก', 'unit' => 'm', 'quantity' => '99999', 'price' => '9999999']]]));
    }

    public function test_a_sent_quotation_is_locked_and_a_change_is_a_new_revision(): void
    {
        $first = $this->draft();
        $token = Quote::send($first);
        $this->refused(fn () => Quote::save($first, $this->input(['discount_value' => '0'])));
        $this->assertSame(12500000, $first->fresh()->total);

        $second = Quote::revise($first->fresh());
        $this->assertSame([$first->number, 2, 'draft', 12500000], [$second->number, $second->revision, $second->status, $second->total]);
        $this->assertCount(4, $second->lines);
        $this->assertTrue($second->is(Quote::revise($first->fresh())), 'Pressing twice opens the same draft.');
        $this->assertTrue($first->is(Quote::open($token)), 'The customer still sees the sent one.');

        Quote::save($second, $this->input(['discount_value' => '0']));
        $this->assertNull(Quote::send($second), 'The same link goes on working.');
        $this->assertTrue($second->is(Quote::open($token)));
        $this->assertSame('superseded', $first->fresh()->status);
        $this->assertSame(12500000, $first->fresh()->total);
    }

    public function test_an_empty_or_expired_quotation_cannot_be_sent(): void
    {
        $this->refused(fn () => Quote::send(Quote::draft($this->request())));
        $draft = $this->draft(['valid_until' => now()->toDateString()]);
        $this->travel(1)->days();
        $this->refused(fn () => Quote::send($draft));
    }

    public function test_only_a_hash_of_the_link_is_kept_and_it_can_be_ended(): void
    {
        $doc = $this->draft();
        $token = Quote::send($doc);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{64}$/', $token);
        $this->assertStringNotContainsString($token, json_encode($doc->fresh()->getAttributes()));

        $new = Quote::newLink($doc);
        $this->assertNull(Quote::open($token), 'A new link ends the old one.');
        $this->assertTrue($doc->is(Quote::open($new)));
        Quote::endLink($doc);
        $this->assertNull(Quote::open($new));
    }
}
