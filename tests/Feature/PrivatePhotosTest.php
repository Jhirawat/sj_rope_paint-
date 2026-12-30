<?php

namespace Tests\Feature;

use App\Models\{AttendanceRecord, DailyWorkSummary, Employee, Project, ProjectImage, Quotation, QuotationImage, Service, User, WorkOrder, WorkOrderImage};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PrivatePhotosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
    }

    private function user(string $role, string $name): User
    {
        return User::create(['name' => $name, 'email' => "$name@example.test", 'password' => 'not-a-real-password', 'role' => $role, 'is_active' => true]);
    }

    private function worker(string $name): Employee
    {
        return Employee::create(['user_id' => $this->user('staff', $name)->id, 'name' => $name, 'nickname' => $name, 'daily_wage' => 400, 'is_active' => true]);
    }

    private function workOrder(array $more = []): WorkOrder
    {
        return WorkOrder::create($more + ['work_order_no' => 'SJW-TEST-0001', 'customer_name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000', 'status' => 'working']);
    }

    private function photo(string $name = 'photo.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 20, 20);
    }

    private function assertPrivate(?string $path): void
    {
        $this->assertNotEmpty($path);
        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_a_workers_clock_photos_open_for_that_worker_and_admins_only(): void
    {
        $worker = $this->worker('one');
        $other = $this->worker('two');
        $this->actingAs($worker->user)->post('/staff/check-in', ['work_order_id'=>'other', 'photo' => $this->photo()])->assertSessionHasNoErrors();
        $record = AttendanceRecord::sole();
        // MySQL keeps only the date of this column.
        AttendanceRecord::query()->update(['work_date' => today()->toDateString()]);
        $this->post('/staff/check-out', ['photo' => $this->photo()])->assertSessionHasNoErrors();
        $record->refresh();
        $this->assertPrivate($record->check_in_photo);
        $this->assertPrivate($record->check_out_photo);

        $url = route('photos.show', $record->check_in_photo);
        $this->assertStringContainsString('no-store', $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->headers->get('Cache-Control'));
        $this->actingAs($other->user)->get($url)->assertForbidden();
        $this->actingAs($this->user('admin', 'admin'))->get($url)->assertOk();
        $this->get('/admin/attendance')->assertOk()->assertSee($url)->assertDontSee('/storage/staff');
        $this->get('/admin')->assertOk()->assertDontSee('/storage/staff');
        $this->app['auth']->logout();
        $this->get($url)->assertRedirect(route('login'));
    }

    public function test_photos_an_admin_adds_for_a_worker_are_private(): void
    {
        $worker = $this->worker('one');
        $this->actingAs($this->user('admin', 'admin'));
        $this->post('/admin/attendance/check-in', ['employee_id' => $worker->id, 'work_date' => today()->toDateString(), 'morning_location_type' => 'site', 'check_in_photo' => $this->photo()])->assertSessionHasNoErrors();
        $this->post('/admin/attendance/'.AttendanceRecord::sole()->id.'/check-out', ['check_out_photo' => $this->photo()])->assertSessionHasNoErrors();
        $this->post('/admin/attendance/summary', ['employee_id' => $worker->id, 'work_date' => today()->toDateString(), 'work_unit' => 0.5, 'day_status' => 'weather_stop', 'weather_stop_photo' => $this->photo()])->assertSessionHasNoErrors();
        $this->put("/admin/staff/{$worker->id}", ['name' => 'one', 'employee_type' => 'helper', 'daily_wage' => 400, 'profile_photo' => $this->photo()])->assertSessionHasNoErrors();
        foreach ([AttendanceRecord::sole()->check_in_photo, AttendanceRecord::sole()->check_out_photo, DailyWorkSummary::sole()->weather_stop_photo, $worker->fresh()->profile_photo] as $path) {
            $this->assertPrivate($path);
            $this->get(route('photos.show', $path))->assertOk();
        }
        foreach (['/admin/staff', "/admin/staff/{$worker->id}/edit"] as $page) {
            $this->get($page)->assertOk()->assertSee(route('photos.show', $worker->fresh()->profile_photo));
        }
    }

    public function test_a_customers_photos_open_for_admins_only(): void
    {
        $service = Service::create(['title_th' => 'ทาสีอาคาร', 'title_en' => 'Painting', 'slug' => 'painting', 'is_active' => true]);
        $this->post('/quote', [
            'name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000', 'service_id' => $service->id, 'building_type' => 'Condo', 'floors' => 8,
            'province' => 'เพชรบุรี', 'district' => 'ชะอำ', 'subdistrict' => 'ชะอำ', 'postcode' => '76120', 'address' => '1 ถนนตัวอย่าง', 'images' => [$this->photo()],
        ])->assertSessionHasNoErrors();
        $path = QuotationImage::sole()->image_path;
        $this->assertPrivate($path);
        $url = route('photos.show', $path);
        $this->get($url)->assertRedirect(route('login'));
        $this->get("/storage/$path")->assertForbidden();
        $this->actingAs($this->worker('one')->user)->get($url)->assertForbidden();
        $this->actingAs($this->user('admin', 'admin'))->get($url)->assertOk();
        $this->get('/admin/quotations/'.Quotation::sole()->id)->assertOk()->assertSee($url);
    }

    public function test_work_order_photos_and_signatures_are_private(): void
    {
        $order = $this->workOrder();
        $this->actingAs($this->user('admin', 'admin'));
        $this->patch("/admin/work-orders/{$order->id}", ['customer_name' => 'ลูกค้าตัวอย่าง', 'phone' => '0800000000', 'status' => 'working', 'images' => [$this->photo()], 'foreman_signature' => $this->photo('s.png')])->assertSessionHasNoErrors();
        $this->post("/admin/work-orders/{$order->id}/sign", ['role' => 'customer', 'signature_data' => 'data:image/png;base64,'.base64_encode($this->photo('c.png')->getContent())])->assertSessionHasNoErrors();
        $order->refresh();
        foreach ([$order->images->sole()->image_path, $order->foreman_signature_path, $order->customer_signature_path] as $path) {
            $this->assertPrivate($path);
            $this->get(route('photos.show', $path))->assertOk();
            $this->get("/admin/work-orders/{$order->id}")->assertOk()->assertSee(route('photos.show', $path));
        }
        foreach (['edit', 'print'] as $page) {
            $this->get("/admin/work-orders/{$order->id}/$page")->assertOk()->assertSee(route('photos.show', $order->images->sole()->image_path));
        }
    }

    public function test_a_portfolio_made_from_a_job_gets_its_own_public_copy(): void
    {
        $order = $this->workOrder();
        $order->images()->create(['image_path' => $this->photo()->store('work-orders', 'local'), 'type' => 'after', 'sort_order' => 0]);
        $order->images()->create(['image_path' => 'work-orders/lost.jpg', 'type' => 'after', 'sort_order' => 1]);
        $this->actingAs($this->user('admin', 'admin'))->post("/admin/work-orders/{$order->id}/create-project")->assertSessionHasNoErrors();
        $copy = ProjectImage::sole()->image_path;
        $this->assertStringStartsWith('projects/', $copy);
        Storage::disk('public')->assertExists($copy);
        $this->assertPrivate($order->images()->first()->image_path);
    }

    public function test_only_photo_folders_can_be_opened(): void
    {
        Storage::disk('local')->put('notes.txt', 'x');
        Storage::disk('local')->put('backups/all.json', 'x');
        $this->actingAs($this->user('super_admin', 'owner'));
        foreach (['notes.txt', 'backups/all.json', 'employees/../notes.txt', 'employees/%2e%2e/notes.txt', 'employees/missing.jpg'] as $path) {
            $this->get("/photos/$path")->assertNotFound();
        }
    }

    public function test_photos_uploaded_before_are_moved_once(): void
    {
        $public = Storage::disk('public');
        $public->put('attendance/checkin/old.jpg', 'a');
        $public->put('quotations/old.jpg', 'q');
        $public->put('work-orders/old.jpg', 'w');
        $public->put('projects/shown.jpg', 'p');
        $public->put('site/logo.png', 's');
        $project = Project::create(['title_th' => 'ผลงานตัวอย่าง', 'slug' => 'sample', 'status' => 'completed', 'is_active' => true]);
        $image = $project->images()->create(['image_path' => 'work-orders/old.jpg', 'image_type' => 'after', 'sort_order' => 1]);

        $this->artisan('photos:make-private')->assertSuccessful();
        $this->artisan('photos:make-private')->assertSuccessful();

        foreach (['attendance/checkin/old.jpg', 'quotations/old.jpg', 'work-orders/old.jpg'] as $path) {
            $this->assertPrivate($path);
        }
        $public->assertExists(['projects/shown.jpg', 'site/logo.png', $image->fresh()->image_path]);
        $this->assertStringStartsWith('projects/', $image->fresh()->image_path);
        $this->assertSame('w', $public->get($image->fresh()->image_path));
    }
}
