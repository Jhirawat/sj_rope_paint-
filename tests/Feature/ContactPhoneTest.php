<?php

namespace Tests\Feature;

use App\Models\{SiteSetting, User, WorkOrder};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The repository is public: contact numbers and names live in the settings, never in the code. */
class ContactPhoneTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = ['/', '/contact'];

    private function printed(): string
    {
        $this->actingAs(User::firstOrCreate(['email' => 'admin@example.test'], ['name' => 'แอดมินตัวอย่าง', 'password' => 'not-a-real-password', 'role' => 'admin', 'is_active' => true]));
        $order = WorkOrder::firstOrCreate(['work_order_no' => 'SJW-20260101-0001'], ['customer_name' => 'ลูกค้าตัวอย่าง', 'phone' => '-', 'status' => 'waiting_start']);

        return $this->get("/admin/work-orders/{$order->id}/print")->assertOk()->getContent();
    }

    public function test_no_file_holds_a_phone_number(): void
    {
        $found = [];
        foreach (['app', 'config', 'database', 'docs', 'lang', 'public', 'resources', 'routes', 'tests', '.'] as $folder) {
            if (! is_dir(base_path($folder))) continue;
            $files = $folder === '.' ? new \DirectoryIterator(base_path()) : new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($folder), \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (! $file->isFile() || ! preg_match('/\.(php|md|js|css|html|json|txt|example)$/', $file->getFilename())) continue;
                foreach (file($file->getPathname()) as $i => $line) {
                    // 080-000-0xxx is the made-up range for tests.
                    if (preg_match('/(?<![\d.\-])0[689]\d[- ]?\d{3}[- ]?\d{4}(?![\d.])/', preg_replace('/(?<!\d)080-?000-?0\d{3}(?!\d)/', '', $line))) $found[] = $file->getPathname().':'.($i + 1);
                }
            }
        }
        $this->assertSame([], $found);
    }

    public function test_without_a_number_nothing_offers_a_call(): void
    {
        foreach ([[], [['person' => 'ฝ่ายตัวอย่าง', 'number' => ' ']], [['number' => '-']]] as $rows) {
            SiteSetting::put('contact_phones', json_encode($rows));
            foreach (self::PAGES as $page) {
                $this->get($page)->assertOk()->assertDontSee('tel:', false)->assertDontSee('โทรเลย')->assertDontSee('fa-phone"', false);
            }
            $this->get('/q/'.str_repeat('a', 64))->assertNotFound()->assertDontSee('tel:', false);
        }
        $this->assertDoesNotMatchRegularExpression('/0\d{2}-\d{3}-\d{4}/', $this->printed());
    }

    public function test_saved_numbers_are_shown_everywhere(): void
    {
        SiteSetting::put('contact_phones', json_encode([['person' => 'ฝ่ายขายตัวอย่าง', 'person_en' => 'Example Sales', 'number' => '080-000-0001'], ['person' => 'ไม่มีเบอร์'], ['label' => 'ประสานงานตัวอย่าง', 'number' => '080-000-0002']]));
        foreach (self::PAGES as $page) {
            $this->get($page)->assertSee('tel:0800000001', false)->assertSee('ฝ่ายขายตัวอย่าง')->assertSee('080-000-0002')->assertSee('ประสานงานตัวอย่าง')->assertDontSee('ไม่มีเบอร์');
        }
        $this->get('/q/'.str_repeat('a', 64))->assertSee('tel:0800000001', false);
        $printed = $this->printed();
        $this->assertStringContainsString('080-000-0001', $printed);
        $this->assertStringContainsString('080-000-0002', $printed);
    }

    public function test_the_older_single_number_still_works(): void
    {
        SiteSetting::put('phone', '080-000-0003');
        foreach (self::PAGES as $page) $this->get($page)->assertSee('tel:0800000003', false);
        $this->assertStringContainsString('080-000-0003', $this->printed());
    }

    public function test_sample_data_sets_no_number_and_keeps_a_saved_one(): void
    {
        SiteSetting::put('contact_phones', $saved = json_encode([['person' => 'ฝ่ายขายตัวอย่าง', 'number' => '080-000-0001']]));
        $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->run();
        $this->assertSame($saved, SiteSetting::get('contact_phones'));
        $this->assertNull(SiteSetting::get('phone'));
        $this->assertDoesNotMatchRegularExpression('/\d{3}-\d{3}-\d{4}/', SiteSetting::get('quotation_company_info'));
    }
}
