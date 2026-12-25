<?php

namespace Tests\Feature;

use App\Models\{Employee, Quotation, Service, User, WorkOrder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PagesTest extends TestCase
{
    use RefreshDatabase;

    /** Every page that needs no record in its address. */
    private function pages(string $prefix): array
    {
        return collect(Route::getRoutes()->getRoutesByMethod()['GET'])->keys()
            ->reject(fn ($uri) => str_contains($uri, '{') || str_starts_with($uri, 'storage'))
            ->filter(fn ($uri) => $prefix === '' ? ! preg_match('#^(admin|staff)(/|$)#', $uri) : preg_match("#^{$prefix}(/|$)#", $uri))
            ->values()->all();
    }

    private function user(string $role): User
    {
        return User::create(['name' => $role, 'email' => "$role@example.test", 'password' => 'not-a-real-password', 'role' => $role, 'is_active' => true]);
    }

    public function test_public_pages_open_without_signing_in(): void
    {
        foreach ($this->pages('') as $uri) {
            $this->get($uri)->assertOk();
        }
    }

    public function test_admin_pages_open_for_an_admin_and_nobody_else(): void
    {
        $pages = $this->pages('admin');
        $this->assertNotEmpty($pages);
        foreach ($pages as $uri) {
            $this->get($uri)->assertRedirect(route('login'));
        }
        $this->actingAs($this->user('staff'));
        foreach ($pages as $uri) {
            $this->get($uri)->assertForbidden();
        }
        $this->actingAs($this->user('admin'));
        foreach ($pages as $uri) {
            $this->assertSame(200, $this->get($uri)->status(), $uri);
        }
    }

    public function test_a_customer_can_ask_for_a_quotation_and_follow_it(): void
    {
        $service = Service::create(['title_th' => 'ทาสีอาคาร', 'title_en' => 'Painting', 'slug' => 'painting', 'is_active' => true]);
        $this->followingRedirects()->post('/quote', [
            'name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000', 'service_id' => $service->id, 'building_type' => 'Condo', 'floors' => 8,
            'province' => 'เพชรบุรี', 'district' => 'ชะอำ', 'subdistrict' => 'ชะอำ', 'postcode' => '76120', 'address' => '1 ถนนตัวอย่าง',
        ])->assertOk()->assertSee(Quotation::sole()->quotation_no);
        $this->post('/quote/track', ['quotation_no' => Quotation::sole()->quotation_no, 'phone' => '0800000000'])->assertOk();
        $this->post('/quote/track', ['quotation_no' => Quotation::sole()->quotation_no, 'phone' => '0800000009'])->assertOk()->assertSee('ไม่พบข้อมูลที่ตรงกัน');
    }

    public function test_staff_pages_open_for_a_worker(): void
    {
        $user = $this->user('staff');
        $employee = Employee::forceCreate(['name' => 'ช่างตัวอย่าง', 'nickname' => 'ตัวอย่าง', 'daily_wage' => 600, 'is_active' => true, 'user_id' => $user->id]);
        WorkOrder::create(['work_order_no' => 'SJW-TEST-0001', 'customer_name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000', 'status' => 'pending_survey', 'team_members' => $employee->nickname]);
        $this->actingAs($user);
        foreach ($this->pages('staff') as $uri) {
            $this->assertSame(200, $this->get($uri)->status(), $uri);
        }
        $this->get('staff/work-orders')->assertSee('SJW-TEST-0001');
    }
}
