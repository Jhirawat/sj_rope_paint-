<?php

namespace Tests\Feature;

use App\Models\{Quotation, Service, User, WorkOrder};
use App\Support\DocumentNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentNumberTest extends TestCase
{
    use RefreshDatabase;

    private function ask(): Quotation
    {
        $service = Service::firstOrCreate(['slug' => 'sample'], ['title_th' => 'งานตัวอย่าง', 'title_en' => 'Sample']);
        $this->post('/quote', [
            'name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000', 'service_id' => $service->id, 'building_type' => 'Condo', 'floors' => 8,
            'province' => 'ตัวอย่าง', 'district' => 'ตัวอย่าง', 'subdistrict' => 'ตัวอย่าง', 'postcode' => '10000', 'address' => '99 ถนนตัวอย่าง',
        ])->assertSessionHasNoErrors()->assertRedirect(route('quote.track.form'));

        return Quotation::latest('id')->first();
    }

    public function test_a_request_made_after_a_deletion_gets_a_new_number(): void
    {
        $first = $this->ask();
        $second = $this->ask();
        $first->delete();
        $third = $this->ask();
        $third->delete();
        $fourth = $this->ask();

        $this->assertCount(4, array_unique([$first->quotation_no, $second->quotation_no, $third->quotation_no, $fourth->quotation_no]));
        $this->assertStringEndsWith('-0004', $fourth->quotation_no);
    }

    public function test_numbering_goes_on_after_the_highest_existing_number(): void
    {
        WorkOrder::create(['work_order_no' => 'SJW-20260101-0041', 'customer_name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000']);

        $this->assertStringEndsWith('-0042', DocumentNumber::workOrder());
        $this->assertStringEndsWith('-0043', DocumentNumber::workOrder());
    }

    public function test_quotation_numbers_start_again_each_month(): void
    {
        $this->travelTo('2026-12-25 10:00');
        $this->assertSame('QT-2612-0001', DocumentNumber::quote());
        $this->assertSame('QT-2612-0002', DocumentNumber::quote());
        $this->travelTo('2027-01-01 10:00');
        $this->assertSame('QT-2701-0001', DocumentNumber::quote());
    }
}
